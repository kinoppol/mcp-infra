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

    /** รัน sql/manager.sql (CREATE TABLE IF NOT EXISTS — รันซ้ำได้) */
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

    public function createUser(string $name, string $password): int
    {
        $s = $this->db->prepare('INSERT INTO mgr_users (username, password_hash) VALUES (?, ?)');
        $s->execute([$name, password_hash($password, PASSWORD_DEFAULT)]);
        return (int)$this->db->lastInsertId();
    }

    public function setPassword(int $id, string $password): void
    {
        $this->db->prepare('UPDATE mgr_users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
    }

    /** เพิ่มคอลัมน์ 2FA ถ้ายังไม่มี (ฐานข้อมูลเดิมก่อนมีฟีเจอร์นี้) */
    public function ensure2fa(string $root): void
    {
        if (!$this->db->query("SHOW COLUMNS FROM mgr_users LIKE 'totp_secret'")->fetchColumn()) self::migrate($this->db, $root . '/sql/manager.sql');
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
