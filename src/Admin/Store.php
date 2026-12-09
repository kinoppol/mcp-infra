<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\Config;

/** ชั้นข้อมูลของระบบจัดการ (ผู้ใช้, รายการ MCP Server, ประวัติการรัน) */
final class Store
{
    public function __construct(public readonly \PDO $db) {}

    public static function configured(Config $c): bool
    {
        return (string)$c->get('MGR_DB_USER', '') !== '' && (string)$c->get('MGR_DB_NAME', '') !== '';
    }

    public static function connect(Config $c, bool $withDb = true): \PDO
    {
        if (!self::configured($c)) throw new \RuntimeException('ยังไม่ได้ตั้งค่าฐานข้อมูลของระบบจัดการ (MGR_DB_*)');
        return self::pdo((string)$c->get('MGR_DB_HOST', '127.0.0.1'), (int)$c->get('MGR_DB_PORT', 3306),
            $withDb ? (string)$c->get('MGR_DB_NAME') : null, (string)$c->get('MGR_DB_USER'), (string)$c->get('MGR_DB_PASS', ''));
    }

    public static function pdo(string $host, int $port, ?string $name, string $user, string $pass): \PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;%scharset=utf8mb4', $host, $port, $name !== null ? "dbname=$name;" : '');
        return new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_TIMEOUT => 5]);
    }

    /** รันไฟล์ SQL ทั้งไฟล์ (คงไว้สำหรับไฟล์อื่น — โครงสร้างของระบบจัดการใช้ Migrator) */
    public static function migrate(\PDO $db, string $file): void
    {
        $sql = (string)file_get_contents($file);
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $db->exec($stmt);
    }

    // ---------- users ----------
    public function user(string $name): ?array
    {
        $s = $this->db->prepare('SELECT * FROM mgr_users WHERE username = ?');
        $s->execute([$name]);
        return $s->fetch() ?: null;
    }

    public function userCount(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM mgr_users')->fetchColumn();
    }

    public function createUser(string $name, string $password, string $role = 'admin', string $display = ''): int
    {
        $this->ensureUsers();
        $s = $this->db->prepare('INSERT INTO mgr_users (username, password_hash, role, display_name) VALUES (?, ?, ?, ?)');
        $s->execute([$name, password_hash($password, PASSWORD_DEFAULT), $role, $display]);
        return (int)$this->db->lastInsertId();
    }

    public function userById(int $id): ?array
    {
        $s = $this->db->prepare('SELECT * FROM mgr_users WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** เพิ่มคอลัมน์ role/disabled และตาราง mgr_tokens ถ้ายังไม่มี (ฐานข้อมูลก่อนมีผู้ใช้หลายคน) */
    public function ensureUsers(): void
    {
        static $done = false;
        if ($done) return;
        if (!$this->db->query("SHOW COLUMNS FROM mgr_users LIKE 'role'")->fetchColumn()
            || !$this->db->query("SHOW TABLES LIKE 'mgr_tokens'")->fetchColumn()
            || !$this->db->query("SHOW TABLES LIKE 'mgr_user_devices'")->fetchColumn()
            || !$this->db->query("SHOW COLUMNS FROM mgr_users LIKE 'sso_id'")->fetchColumn()) {
            Migrator::for($this->db, dirname(__DIR__, 2))->upgrade('auto');
        }
        $done = true;
    }

    /** @return list<array<string,mixed>> ผู้ใช้ทั้งหมด + จำนวน token ที่ยังใช้ได้ */
    public function users(): array
    {
        $this->ensureUsers();
        return $this->db->query('SELECT u.*, (SELECT COUNT(*) FROM mgr_tokens t WHERE t.user_id = u.id AND (t.expires_at IS NULL OR t.expires_at > NOW())) AS tokens
            FROM mgr_users u ORDER BY u.username')->fetchAll();
    }

    public function updateUser(int $id, array $f): void
    {
        $allowed = array_intersect_key($f, array_flip(['role', 'display_name', 'disabled', 'device_scope']));
        if (!$allowed) return;
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($allowed)));
        $this->db->prepare("UPDATE mgr_users SET $set WHERE id = ?")->execute([...array_values($allowed), $id]);
    }

    /** จำนวน admin ที่ยังเปิดใช้งาน (กันลบ/ลดสิทธิ์ admin คนสุดท้าย) */
    public function activeAdmins(): int
    {
        $this->ensureUsers();
        return (int)$this->db->query("SELECT COUNT(*) FROM mgr_users WHERE role = 'admin' AND disabled = 0")->fetchColumn();
    }

    // ---------- SSO (RVC-ONE) ----------
    public function userBySso(string $ssoId): ?array
    {
        $this->ensureUsers();
        $s = $this->db->prepare('SELECT * FROM mgr_users WHERE sso_id = ?');
        $s->execute([$ssoId]);
        return $s->fetch() ?: null;
    }

    /**
     * สร้างบัญชีจาก SSO ครั้งแรก — บทบาท guest (ดูสถานะ + ผัง) จนกว่า admin จะมอบหมาย
     * รหัสผ่านสุ่มที่ไม่มีใครรู้ → ล็อกอินด้วยรหัสผ่านไม่ได้ ต้องผ่าน SSO เท่านั้น
     */
    public function createSsoUser(string $ssoId, string $display, string $preferred = ''): int
    {
        $this->ensureUsers();
        $base = preg_replace('/[^a-z0-9._-]+/', '', strtolower($preferred)) ?: 'rvc-' . preg_replace('/[^A-Za-z0-9]+/', '', $ssoId);
        $base = substr($base, 0, 56);
        $name = $base;
        for ($i = 2; $this->user($name); $i++) $name = $base . '-' . $i;
        $s = $this->db->prepare("INSERT INTO mgr_users (username, password_hash, role, display_name, sso_id) VALUES (?, ?, 'guest', ?, ?)");
        $s->execute([$name, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), mb_substr($display, 0, 120), $ssoId]);
        return (int)$this->db->lastInsertId();
    }

    /** ลบผู้ใช้พร้อม token, OAuth token และห้องสนทนา AI ของเขา */
    public function deleteUser(int $id): void
    {
        $this->revokeSessions($id, true);
        foreach (['DELETE m FROM mgr_ai_messages m JOIN mgr_ai_chats c ON c.id = m.chat_id WHERE c.user_id = ?', 'DELETE FROM mgr_ai_chats WHERE user_id = ?'] as $q) {
            try { $this->db->prepare($q)->execute([$id]); } catch (\PDOException) { /* ยังไม่มีตาราง AI */ }
        }
        $this->db->prepare('DELETE FROM mgr_user_devices WHERE user_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM mgr_users WHERE id = ?')->execute([$id]);
    }

    // ---------- อุปกรณ์ที่มอบหมาย ----------
    /** @return array<string, list<string>> ชนิด => รายชื่อเครื่องที่มอบหมายไว้ */
    public function assigned(int $userId): array
    {
        $this->ensureUsers();
        $s = $this->db->prepare('SELECT dtype, name FROM mgr_user_devices WHERE user_id = ? ORDER BY dtype, name');
        $s->execute([$userId]);
        $out = [];
        foreach ($s->fetchAll() as $r) $out[$r['dtype']][] = $r['name'];
        return $out;
    }

    /** @param array<string, list<string>> $devices */
    public function setAssigned(int $userId, array $devices): void
    {
        $this->db->beginTransaction();
        $this->db->prepare('DELETE FROM mgr_user_devices WHERE user_id = ?')->execute([$userId]);
        $ins = $this->db->prepare('INSERT INTO mgr_user_devices (user_id, dtype, name) VALUES (?, ?, ?)');
        foreach ($devices as $t => $names) foreach (array_unique($names) as $n) $ins->execute([$userId, $t, $n]);
        $this->db->commit();
    }

    /** @return array<int, array<string, list<string>>> user_id => ชนิด => รายชื่อ (ทุกคน — ใช้ในหน้า ผู้ใช้งาน) */
    public function allAssigned(): array
    {
        $this->ensureUsers();
        $out = [];
        foreach ($this->db->query('SELECT user_id, dtype, name FROM mgr_user_devices ORDER BY dtype, name')->fetchAll() as $r) $out[(int)$r['user_id']][$r['dtype']][] = $r['name'];
        return $out;
    }

    /** ขอบเขตเครื่องของผู้ใช้สำหรับ principal: null = ทุกเครื่อง (admin หรือ device_scope=all) */
    public function deviceScope(array $u): ?array
    {
        if (($u['role'] ?? 'admin') === 'admin' || ($u['device_scope'] ?? 'all') !== 'assigned') return null;
        $a = $this->assigned((int)$u['id']);
        unset($a[self::MCP_DTYPE]);   // MCP Server แยกจากขอบเขตอุปกรณ์ (ดู mcpAllowed)
        return $a;
    }

    /** dtype ใน mgr_user_devices สำหรับ MCP Server ที่ผู้ใช้เชื่อมต่อได้ (ชื่อตาม mgr_servers.name) */
    public const MCP_DTYPE = 'mcp';

    /**
     * MCP Server ที่ผู้ใช้เชื่อมต่อได้: null = ทุกตัว (admin) · list ชื่อ = เฉพาะที่ admin มอบหมาย (ผู้ปฏิบัติงาน)
     * ไม่ขึ้นกับ device_scope — ค่าตั้งต้นคือไม่มีสิทธิ์ เพราะ config ของ MCP Server อาจมี secret (header/env) ที่ต้องเปิดเผยเพื่อเชื่อมต่อ
     */
    public function mcpAllowed(array $u): ?array
    {
        if (($u['role'] ?? '') === 'admin') return null;
        if (($u['role'] ?? '') !== 'operator') return [];
        return $this->assigned((int)$u['id'])[self::MCP_DTYPE] ?? [];
    }

    /** เปลี่ยนชื่อ/ลบเครื่องที่ถูกมอบหมายไว้ ($new = null → ลบการมอบหมาย) */
    public function renameAssigned(string $dtype, string $old, ?string $new): void
    {
        $this->ensureUsers();
        if ($new === null) {
            $this->db->prepare('DELETE FROM mgr_user_devices WHERE dtype = ? AND name = ?')->execute([$dtype, $old]);
            return;
        }
        $this->db->prepare('UPDATE IGNORE mgr_user_devices SET name = ? WHERE dtype = ? AND name = ?')->execute([$new, $dtype, $old]);
        $this->db->prepare('DELETE FROM mgr_user_devices WHERE dtype = ? AND name = ?')->execute([$dtype, $old]);   // แถวที่ชนกับชื่อใหม่ (UPDATE IGNORE ข้ามไว้)
    }

    /** ยกเลิก OAuth token (Claude เว็บ/มือถือ) ของผู้ใช้ · $tokens=true ลบ token ส่วนตัวด้วย */
    public function revokeSessions(int $userId, bool $tokens = false): void
    {
        try { $this->db->prepare('DELETE FROM mgr_oauth_tokens WHERE user_id = ?')->execute([$userId]); } catch (\PDOException) {}
        if ($tokens) $this->db->prepare('DELETE FROM mgr_tokens WHERE user_id = ?')->execute([$userId]);
    }

    // ---------- token ส่วนตัว (MCP client) ----------
    /** @return list<array<string,mixed>> */
    public function tokens(int $userId): array
    {
        $this->ensureUsers();
        $s = $this->db->prepare('SELECT id, name, hint, created_at, expires_at, last_used_at, last_ip, (expires_at IS NOT NULL AND expires_at <= NOW()) AS expired
            FROM mgr_tokens WHERE user_id = ? ORDER BY id DESC');
        $s->execute([$userId]);
        return $s->fetchAll();
    }

    public function createToken(int $userId, string $name, string $token, ?int $days): int
    {
        $this->ensureUsers();
        $s = $this->db->prepare('INSERT INTO mgr_tokens (user_id, name, token_hash, hint, expires_at) VALUES (?, ?, ?, ?, '
            . ($days ? 'NOW() + INTERVAL ' . (int)$days . ' DAY' : 'NULL') . ')');
        $s->execute([$userId, $name, hash('sha256', $token), substr($token, -4)]);
        return (int)$this->db->lastInsertId();
    }

    public function deleteToken(int $id, int $userId): bool
    {
        $s = $this->db->prepare('DELETE FROM mgr_tokens WHERE id = ? AND user_id = ?');
        $s->execute([$id, $userId]);
        return $s->rowCount() > 0;
    }

    /** ตรวจ token ส่วนตัว → principal (เจ้าของต้องยังเปิดใช้งาน และ token ยังไม่หมดอายุ) */
    public function tokenUser(string $token): ?array
    {
        $this->ensureUsers();
        $s = $this->db->prepare('SELECT t.id AS tid, t.last_used_at, u.id, u.username, u.role, u.device_scope FROM mgr_tokens t JOIN mgr_users u ON u.id = t.user_id
            WHERE t.token_hash = ? AND u.disabled = 0 AND (t.expires_at IS NULL OR t.expires_at > NOW())');
        $s->execute([hash('sha256', $token)]);
        $r = $s->fetch();
        if (!$r) return null;
        if ($r['last_used_at'] === null || strtotime((string)$r['last_used_at']) < time() - 300) {   // บันทึกการใช้ล่าสุดไม่เกินทุก 5 นาที
            $this->db->prepare('UPDATE mgr_tokens SET last_used_at = NOW(), last_ip = ? WHERE id = ?')->execute([$_SERVER['REMOTE_ADDR'] ?? '', $r['tid']]);
        }
        return ['id' => (int)$r['id'], 'username' => $r['username'], 'role' => $r['role'], 'via' => 'token', 'devices' => $this->deviceScope($r)];
    }

    public function setPassword(int $id, string $password): void
    {
        $this->db->prepare('UPDATE mgr_users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
    }

    /** เพิ่มคอลัมน์ 2FA ถ้ายังไม่มี (ฐานข้อมูลเดิมก่อนมีฟีเจอร์นี้) */
    public function ensure2fa(string $root): void
    {
        if (!$this->db->query("SHOW COLUMNS FROM mgr_users LIKE 'totp_secret'")->fetchColumn()) Migrator::for($this->db, $root)->upgrade('auto');
    }

    /** $secretEnc = null คือปิด 2FA · $recovery = รายการ hash ของรหัสสำรอง */
    public function set2fa(int $id, ?string $secretEnc, array $recovery = []): void
    {
        $this->db->prepare('UPDATE mgr_users SET totp_secret = ?, totp_last_step = NULL, totp_recovery = ? WHERE id = ?')
            ->execute([$secretEnc, $secretEnc === null ? null : json_encode(array_values($recovery)), $id]);
    }

    public function set2faStep(int $id, int $step): void
    {
        $this->db->prepare('UPDATE mgr_users SET totp_last_step = ? WHERE id = ?')->execute([$step, $id]);
    }

    public function set2faRecovery(int $id, array $recovery): void
    {
        $this->db->prepare('UPDATE mgr_users SET totp_recovery = ? WHERE id = ?')->execute([json_encode(array_values($recovery)), $id]);
    }

    public function touchLogin(int $id): void
    {
        $this->db->prepare('UPDATE mgr_users SET last_login_at = NOW() WHERE id = ?')->execute([$id]);
    }

    // ---------- servers ----------
    /** @return list<array<string,mixed>> */
    public function servers(): array
    {
        return array_map([$this, 'hydrate'], $this->db->query('SELECT * FROM mgr_servers ORDER BY name')->fetchAll());
    }

    public function server(int $id): ?array
    {
        $s = $this->db->prepare('SELECT * FROM mgr_servers WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        return $r ? $this->hydrate($r) : null;
    }

    public function serverByName(string $name): ?array
    {
        $s = $this->db->prepare('SELECT * FROM mgr_servers WHERE name = ?');
        $s->execute([$name]);
        $r = $s->fetch();
        return $r ? $this->hydrate($r) : null;
    }

    public function saveServer(array $d, ?int $id): int
    {
        $p = [
            'name' => $d['name'], 'description' => $d['description'], 'transport' => $d['transport'],
            'command' => $d['command'], 'args' => json_encode($d['args'], JSON_UNESCAPED_UNICODE),
            'env' => json_encode((object)$d['env'], JSON_UNESCAPED_UNICODE), 'url' => $d['url'],
            'headers' => json_encode((object)$d['headers'], JSON_UNESCAPED_UNICODE),
            'verify_ssl' => (int)$d['verify_ssl'], 'enabled' => (int)$d['enabled'],
        ];
        if ($id === null) {
            $this->db->prepare('INSERT INTO mgr_servers (name,description,transport,command,args,env,url,headers,verify_ssl,enabled)
                VALUES (:name,:description,:transport,:command,:args,:env,:url,:headers,:verify_ssl,:enabled)')->execute($p);
            return (int)$this->db->lastInsertId();
        }
        $p['id'] = $id;
        $this->db->prepare('UPDATE mgr_servers SET name=:name,description=:description,transport=:transport,command=:command,args=:args,
            env=:env,url=:url,headers=:headers,verify_ssl=:verify_ssl,enabled=:enabled WHERE id=:id')->execute($p);
        return $id;
    }

    public function deleteServer(int $id): void
    {
        $this->db->prepare('DELETE FROM mgr_servers WHERE id = ?')->execute([$id]);
    }

    public function setEnabled(int $id, bool $on): void
    {
        $this->db->prepare('UPDATE mgr_servers SET enabled = ? WHERE id = ?')->execute([(int)$on, $id]);
    }

    public function saveTest(int $id, bool $ok, string $msg, int $tools): void
    {
        $this->db->prepare('UPDATE mgr_servers SET last_status=?, last_message=?, last_tools=?, last_checked_at=NOW() WHERE id=?')
            ->execute([$ok ? 'online' : 'error', mb_substr($msg, 0, 500), $tools, $id]);
    }

    // ---------- log ----------
    public function log(string $user, string $action, string $detail = '', ?int $code = null, string $output = ''): void
    {
        $this->db->prepare('INSERT INTO mgr_run_log (username, action, detail, exit_code, output, client_ip) VALUES (?,?,?,?,?,?)')
            ->execute([$user, $action, mb_substr($detail, 0, 255), $code, mb_substr($output, 0, 20000), $_SERVER['REMOTE_ADDR'] ?? '']);
    }

    /** @return list<array<string,mixed>> */
    public function recentLog(int $n = 100): array
    {
        return $this->db->query('SELECT * FROM mgr_run_log ORDER BY id DESC LIMIT ' . max(1, $n))->fetchAll();
    }

    /**
     * สถิติรายวันสำหรับแผนภูมิในแดชบอร์ด: วันที่ (Y-m-d, ครบทุกวัน) => [tool, other, ai]
     * tool = เรียก tool (MCP/ผู้ช่วย AI), other = งานอื่นในหน้าจัดการ, ai = คำถามที่ผู้ใช้ส่งถึงผู้ช่วย AI
     */
    public function dailyActivity(int $days = 14): array
    {
        $days = max(1, min(90, $days));
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) $out[date('Y-m-d', strtotime("-$i day"))] = ['tool' => 0, 'other' => 0, 'ai' => 0];
        $since = array_key_first($out) . ' 00:00:00';
        $s = $this->db->prepare("SELECT DATE(created_at) d, SUM(action IN ('mcp_tool_run','ai_tool_run')) t, SUM(action NOT IN ('mcp_tool_run','ai_tool_run')) o
            FROM mgr_run_log WHERE created_at >= ? GROUP BY d");
        $s->execute([$since]);
        foreach ($s->fetchAll() as $r) if (isset($out[$r['d']])) { $out[$r['d']]['tool'] = (int)$r['t']; $out[$r['d']]['other'] = (int)$r['o']; }
        $s = $this->db->prepare("SELECT DATE(created_at) d, COUNT(*) n FROM mgr_ai_messages WHERE role = 'user' AND created_at >= ? GROUP BY d");
        $s->execute([$since]);
        foreach ($s->fetchAll() as $r) if (isset($out[$r['d']])) $out[$r['d']]['ai'] = (int)$r['n'];
        return $out;
    }

    /** ยอดรวมการใช้ผู้ช่วย AI: จำนวนแชต, token เข้า/ออก */
    public function aiTotals(): array
    {
        $r = $this->db->query('SELECT COUNT(*) c, COALESCE(SUM(tokens_in),0) i, COALESCE(SUM(tokens_out),0) o FROM mgr_ai_chats')->fetch();
        return ['chats' => (int)$r['c'], 'in' => (int)$r['i'], 'out' => (int)$r['o']];
    }

    private function hydrate(array $r): array
    {
        $r['id'] = (int)$r['id'];
        $r['args'] = json_decode((string)($r['args'] ?? '[]'), true) ?: [];
        $r['env'] = json_decode((string)($r['env'] ?? '{}'), true) ?: [];
        $r['headers'] = json_decode((string)($r['headers'] ?? '{}'), true) ?: [];
        $r['enabled'] = (bool)$r['enabled'];
        $r['verify_ssl'] = (bool)$r['verify_ssl'];
        return $r;
    }
}
