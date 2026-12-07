<?php
declare(strict_types=1);

namespace Mcp\Admin;

/** ข้อมูลของผู้ช่วย AI: ผู้ให้บริการ, โมเดล, ห้องสนทนา, ข้อความ (API key เข้ารหัส AES-256-GCM) */
final class AiStore
{
    public function __construct(private \PDO $db, private string $root) {}

    /** สร้างตารางถ้ายังไม่มี (ผู้ใช้ที่ล็อกอินค้างไว้ก่อนอัปเดตจะยังไม่ได้ migrate) */
    public function ensure(): void
    {
        if (!$this->db->query("SHOW TABLES LIKE 'mgr_ai_providers'")->fetchColumn()
            || !$this->db->query("SHOW COLUMNS FROM mgr_ai_models LIKE 'context_window'")->fetchColumn()
            || !$this->db->query("SHOW COLUMNS FROM mgr_ai_chats LIKE 'auto_approve'")->fetchColumn()) {
            Migrator::for($this->db, $this->root)->upgrade('auto');
        }
    }

    // ---------------------------------------------------------------- crypto
    private function key(): string
    {
        $f = $this->root . '/logs/ai-secret.key';
        if (!is_file($f)) {
            if (@file_put_contents($f, bin2hex(random_bytes(32))) === false) throw new \RuntimeException('สร้างไฟล์ logs/ai-secret.key ไม่ได้ — ตรวจสิทธิ์เขียนโฟลเดอร์ logs');
            @chmod($f, 0600);
        }
        return hash('sha256', trim((string)file_get_contents($f)), true);
    }

    public function encrypt(string $plain): string
    {
        if ($plain === '') return '';
        $iv = random_bytes(12);
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, $iv, $tag);
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public function decrypt(?string $enc): string
    {
        if (!$enc || !str_starts_with($enc, 'v1:')) return '';
        $raw = base64_decode(substr($enc, 3), true);
        if ($raw === false || strlen($raw) < 29) return '';
        $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $p === false ? '' : $p;
    }

    // ------------------------------------------------------------- providers
    /** $uid = null → เฉพาะส่วนกลาง, มีค่า → ส่วนกลาง + ของผู้ใช้คนนั้น */
    public function providers(?int $uid = null): array
    {
        $s = $this->db->prepare('SELECT p.*, (SELECT COUNT(*) FROM mgr_ai_models m WHERE m.provider_id = p.id) AS model_count,
            (SELECT COUNT(*) FROM mgr_ai_models m WHERE m.provider_id = p.id AND m.enabled = 1) AS model_on
            FROM mgr_ai_providers p WHERE p.owner_id IS NULL OR p.owner_id = ? ORDER BY p.owner_id IS NOT NULL, p.name');
        $s->execute([$uid ?? 0]);
        return array_map([$this, 'hydrate'], $s->fetchAll());
    }

    /** มีชื่อนี้อยู่แล้วในขอบเขตเดียวกัน (ส่วนกลาง หรือของผู้ใช้คนเดียวกัน) */
    public function providerNameTaken(string $name, ?int $owner, int $exceptId = 0): bool
    {
        $s = $this->db->prepare('SELECT COUNT(*) FROM mgr_ai_providers WHERE name = ? AND owner_id <=> ? AND id <> ?');
        $s->execute([$name, $owner, $exceptId]);
        return (int)$s->fetchColumn() > 0;
    }

    public function provider(int $id): ?array
    {
        $s = $this->db->prepare('SELECT * FROM mgr_ai_providers WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        return $r ? $this->hydrate($r) : null;
    }

    private function hydrate(array $r): array
    {
        $r['id'] = (int)$r['id'];
        $r['enabled'] = (bool)$r['enabled'];
        $r['owner_id'] = isset($r['owner_id']) ? (int)$r['owner_id'] : null;
        $key = $this->decrypt($r['api_key'] ?? '');
        $r['has_key'] = $key !== '';
        $r['key_hint'] = $key !== '' ? '••••' . substr($key, -4) : '';
        unset($r['api_key']);
        return $r;
    }

    public function apiKey(int $id): string
    {
        $s = $this->db->prepare('SELECT api_key FROM mgr_ai_providers WHERE id = ?');
        $s->execute([$id]);
        return $this->decrypt((string)$s->fetchColumn());
    }

    /** $key = null → คงค่าเดิม */
    public function saveProvider(array $d, ?string $key, ?int $id, ?int $owner = null): int
    {
        $p = ['name' => $d['name'], 'preset' => $d['preset'], 'kind' => $d['kind'], 'base_url' => $d['base_url'], 'enabled' => (int)$d['enabled']];
        if ($id === null) {
            $p['api_key'] = $this->encrypt((string)$key);
            $p['owner_id'] = $owner;
            $this->db->prepare('INSERT INTO mgr_ai_providers (owner_id,name,preset,kind,base_url,enabled,api_key) VALUES (:owner_id,:name,:preset,:kind,:base_url,:enabled,:api_key)')->execute($p);
            return (int)$this->db->lastInsertId();
        }
        $p['id'] = $id;
        $sql = 'UPDATE mgr_ai_providers SET name=:name,preset=:preset,kind=:kind,base_url=:base_url,enabled=:enabled';
        if ($key !== null) { $sql .= ',api_key=:api_key'; $p['api_key'] = $this->encrypt($key); }
        $this->db->prepare($sql . ' WHERE id=:id')->execute($p);
        return $id;
    }

    public function deleteProvider(int $id): void
    {
        $this->db->prepare('DELETE FROM mgr_ai_models WHERE provider_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM mgr_ai_providers WHERE id = ?')->execute([$id]);
    }

    public function setProviderEnabled(int $id, bool $on): void
    {
        $this->db->prepare('UPDATE mgr_ai_providers SET enabled = ? WHERE id = ?')->execute([(int)$on, $id]);
    }

    public function saveProviderTest(int $id, bool $ok, string $msg): void
    {
        $this->db->prepare('UPDATE mgr_ai_providers SET last_status=?, last_message=?, last_checked_at=NOW() WHERE id=?')
            ->execute([$ok ? 'online' : 'error', mb_substr($msg, 0, 500), $id]);
    }

    // ---------------------------------------------------------------- models
    public function models(int $providerId): array
    {
        $s = $this->db->prepare('SELECT * FROM mgr_ai_models WHERE provider_id = ? ORDER BY enabled DESC, model_id');
        $s->execute([$providerId]);
        return $s->fetchAll();
    }

    /** เพิ่มโมเดลที่ดึงมาใหม่ (ปิดไว้ก่อน) — ไม่แตะสถานะเปิด/ปิดของโมเดลเดิม @return int จำนวนที่เพิ่มใหม่ */
    public function syncModels(int $providerId, array $list): int
    {
        $ins = $this->db->prepare('INSERT IGNORE INTO mgr_ai_models (provider_id, model_id, label, enabled) VALUES (?,?,?,0)');
        $upd = $this->db->prepare('UPDATE mgr_ai_models SET label = ? WHERE provider_id = ? AND model_id = ?');
        $new = 0;
        foreach ($list as $m) {
            $ins->execute([$providerId, mb_substr($m['id'], 0, 200), mb_substr($m['label'], 0, 200)]);
            if ($ins->rowCount()) $new++; else $upd->execute([mb_substr($m['label'], 0, 200), $providerId, $m['id']]);
        }
        return $new;
    }

    public function setModelEnabled(int $providerId, int $modelId, bool $on): void
    {
        $this->db->prepare('UPDATE mgr_ai_models SET enabled = ? WHERE id = ? AND provider_id = ?')->execute([(int)$on, $modelId, $providerId]);
    }

    /** บันทึกการเลือกทั้งชุด: เปิดเฉพาะ id ที่ส่งมา ที่เหลือของผู้ให้บริการนี้ปิด @return int จำนวนที่เปิด */
    public function saveModelSelection(int $providerId, array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
        $this->db->beginTransaction();
        $this->db->prepare('UPDATE mgr_ai_models SET enabled = 0 WHERE provider_id = ?')->execute([$providerId]);
        $n = 0;
        if ($ids) {
            $s = $this->db->prepare('UPDATE mgr_ai_models SET enabled = 1 WHERE provider_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $s->execute(array_merge([$providerId], $ids));
            $n = $s->rowCount();
        }
        $this->db->commit();
        return $n;
    }

    public function addModel(int $providerId, string $modelId): void
    {
        $this->db->prepare('INSERT INTO mgr_ai_models (provider_id, model_id, label, enabled) VALUES (?,?,?,1) ON DUPLICATE KEY UPDATE enabled = 1')
            ->execute([$providerId, $modelId, $modelId]);
    }

    /** โมเดลที่ใช้ได้ในหน้าแชต (ผู้ให้บริการเปิดอยู่ + โมเดลเปิดอยู่) */
    public function activeModels(int $uid): array
    {
        $s = $this->db->prepare('SELECT m.id, m.model_id, m.label, p.id AS provider_id, p.name AS provider, p.owner_id
            FROM mgr_ai_models m JOIN mgr_ai_providers p ON p.id = m.provider_id
            WHERE m.enabled = 1 AND p.enabled = 1 AND (p.owner_id IS NULL OR p.owner_id = ?) ORDER BY p.owner_id IS NOT NULL, p.name, m.model_id');
        $s->execute([$uid]);
        return $s->fetchAll();
    }

    /** โมเดล + ผู้ให้บริการ + key สำหรับเรียก API (null ถ้าถูกปิด) */
    public function modelForChat(int $modelRef, int $uid): ?array
    {
        $s = $this->db->prepare('SELECT m.id, m.model_id, m.context_window, p.id AS provider_id, p.name AS provider, p.kind, p.base_url, p.preset, p.api_key
            FROM mgr_ai_models m JOIN mgr_ai_providers p ON p.id = m.provider_id
            WHERE m.id = ? AND m.enabled = 1 AND p.enabled = 1 AND (p.owner_id IS NULL OR p.owner_id = ?)');
        $s->execute([$modelRef, $uid]);
        $r = $s->fetch();
        if (!$r) return null;
        $r['api_key'] = $this->decrypt($r['api_key']);
        return $r;
    }

    // ----------------------------------------------------------------- chats
    public function chats(int $uid): array
    {
        $s = $this->db->prepare('SELECT id, title, updated_at FROM mgr_ai_chats WHERE user_id = ? ORDER BY updated_at DESC LIMIT 100');
        $s->execute([$uid]);
        return $s->fetchAll();
    }

    public function chat(int $id, int $uid): ?array
    {
        $s = $this->db->prepare('SELECT * FROM mgr_ai_chats WHERE id = ? AND user_id = ?');
        $s->execute([$id, $uid]);
        $r = $s->fetch();
        if (!$r) return null;
        $r['id'] = (int)$r['id'];
        $r['pending'] = $r['pending'] ? json_decode($r['pending'], true) : null;
        $r['auto_approve'] = !empty($r['auto_approve']) ? json_decode($r['auto_approve'], true) : null;
        return $r;
    }

    public function createChat(int $uid, string $title, int $modelRef): int
    {
        $this->db->prepare('INSERT INTO mgr_ai_chats (user_id, title, model_ref) VALUES (?,?,?)')->execute([$uid, mb_substr($title, 0, 200), $modelRef]);
        return (int)$this->db->lastInsertId();
    }

    public function updateChat(int $id, array $f): void
    {
        $sets = []; $v = [];
        foreach ($f as $k => $val) {
            if (!in_array($k, ['model_ref', 'pending', 'title', 'auto_approve'], true)) continue;
            $sets[] = "$k = ?";
            $v[] = in_array($k, ['pending', 'auto_approve'], true) ? ($val === null ? null : json_encode($val, JSON_UNESCAPED_UNICODE)) : $val;
        }
        if (isset($f['tokens'])) { $sets[] = 'tokens_in = tokens_in + ?, tokens_out = tokens_out + ?'; $v[] = (int)$f['tokens'][0]; $v[] = (int)$f['tokens'][1]; }
        $sets[] = 'updated_at = NOW()';
        $v[] = $id;
        $this->db->prepare('UPDATE mgr_ai_chats SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($v);
    }

    public function deleteChat(int $id, int $uid): void
    {
        if (!$this->chat($id, $uid)) return;
        $this->db->prepare('DELETE FROM mgr_ai_messages WHERE chat_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM mgr_ai_chats WHERE id = ?')->execute([$id]);
    }

    public function setModelContext(int $modelId, ?int $tokens): void
    {
        $this->db->prepare('UPDATE mgr_ai_models SET context_window = ? WHERE id = ?')->execute([$tokens ?: null, $modelId]);
    }

    public function messages(int $chatId): array
    {
        $s = $this->db->prepare('SELECT id, role, content FROM mgr_ai_messages WHERE chat_id = ? ORDER BY id');
        $s->execute([$chatId]);
        return array_map(fn($r) => ['id' => (int)$r['id']] + (json_decode($r['content'], true) ?: []) + ['role' => $r['role']], $s->fetchAll());
    }

    public function addMessage(int $chatId, array $m): int
    {
        $this->db->prepare('INSERT INTO mgr_ai_messages (chat_id, role, content) VALUES (?,?,?)')
            ->execute([$chatId, $m['role'], json_encode($m, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
        return (int)$this->db->lastInsertId();
    }
}
