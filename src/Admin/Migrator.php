<?php
declare(strict_types=1);

namespace Mcp\Admin;

/**
 * Migration ฐานข้อมูลแบบมีเวอร์ชัน — ไฟล์ sql/migrations/NNNN_ชื่อ.sql รันตามลำดับเลข
 *
 * - บันทึกที่รันแล้วในตาราง mgr_migrations (เวอร์ชัน, checksum, เวลา, ผู้สั่ง)
 * - ทุกไฟล์ต้องรันซ้ำได้ (CREATE TABLE IF NOT EXISTS / ADD COLUMN IF NOT EXISTS) เพราะ MariaDB
 *   commit DDL ทันที ย้อนกลับด้วย transaction ไม่ได้ — ถ้าล้มกลางไฟล์ แก้แล้วรันใหม่ได้
 * - ฐานข้อมูลที่กู้คืนจาก backup เก่า: migration ที่ยังไม่มีในตารางจะถูกรันเติมให้ครบ
 */
final class Migrator
{
    public const TABLE = 'mgr_migrations';

    public function __construct(private \PDO $db, private string $dir) {}

    public static function for(\PDO $db, string $root): self
    {
        return new self($db, $root . '/sql/migrations');
    }

    /** @return array<string, array{version:string,name:string,file:string,checksum:string,sql:string}> */
    public function files(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.sql') ?: [] as $f) {
            if (!preg_match('/^(\d{4})_([a-z0-9_]+)\.sql$/', basename($f), $m)) continue;
            $sql = (string)file_get_contents($f);
            $out[$m[1]] = ['version' => $m[1], 'name' => $m[2], 'file' => basename($f), 'checksum' => hash('sha256', str_replace("\r\n", "\n", $sql)), 'sql' => $sql];
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    public function hasTable(): bool
    {
        return (bool)$this->db->query("SHOW TABLES LIKE '" . self::TABLE . "'")->fetchColumn();
    }

    private function ensureTable(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
            version VARCHAR(16) NOT NULL,
            name VARCHAR(120) NOT NULL,
            checksum CHAR(64) NOT NULL,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            applied_by VARCHAR(64) NOT NULL DEFAULT \'\',
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (version)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /** @return array<string, array<string,mixed>> */
    public function applied(): array
    {
        if (!$this->hasTable()) return [];
        $out = [];
        foreach ($this->db->query('SELECT * FROM ' . self::TABLE . ' ORDER BY version') as $r) $out[$r['version']] = $r;
        return $out;
    }

    /**
     * สถานะรายไฟล์: applied | pending | changed (ไฟล์ถูกแก้หลังรัน) | orphan (มีในฐานข้อมูลแต่ไม่มีไฟล์)
     * @return list<array<string,mixed>>
     */
    public function status(): array
    {
        $files = $this->files(); $done = $this->applied(); $out = [];
        foreach ($files as $v => $f) {
            $a = $done[$v] ?? null;
            $out[] = ['version' => $v, 'name' => $f['name'], 'file' => $f['file'],
                'state' => !$a ? 'pending' : ($a['checksum'] !== $f['checksum'] ? 'changed' : 'applied'),
                'applied_at' => $a['applied_at'] ?? null, 'applied_by' => $a['applied_by'] ?? '', 'duration_ms' => (int)($a['duration_ms'] ?? 0)];
        }
        foreach ($done as $v => $a) if (!isset($files[$v])) {
            $out[] = ['version' => $v, 'name' => $a['name'], 'file' => '', 'state' => 'orphan', 'applied_at' => $a['applied_at'], 'applied_by' => $a['applied_by'], 'duration_ms' => (int)$a['duration_ms']];
        }
        usort($out, fn($a, $b) => strcmp($a['version'], $b['version']));
        return $out;
    }

    /** @return list<string> เวอร์ชันที่ยังไม่ได้รัน */
    public function pending(): array
    {
        return array_values(array_diff(array_keys($this->files()), array_keys($this->applied())));
    }

    /**
     * รัน migration ที่ค้างตามลำดับ หยุดที่ไฟล์แรกที่ผิดพลาด · $repair = รันทุกไฟล์ซ้ำ (ซ่อมตาราง/คอลัมน์ที่หายไป)
     * @return array{ok:bool, ran:list<array{version:string,name:string,ms:int}>, error:string}
     */
    public function migrate(string $by, bool $repair = false): array
    {
        $ran = [];
        if (!(int)$this->db->query("SELECT GET_LOCK('mcp_mgr_migrate', 15)")->fetchColumn()) {
            return ['ok' => false, 'ran' => [], 'error' => 'มีการรัน migration อื่นอยู่ — ลองใหม่อีกครั้ง'];
        }
        try {
            $this->ensureTable();
            $done = $this->applied();
            foreach ($this->files() as $v => $f) {
                if (isset($done[$v]) && !$repair) continue;
                $t0 = hrtime(true);
                try {
                    foreach (self::statements($f['sql']) as $stmt) $this->db->exec($stmt);
                } catch (\PDOException $e) {
                    return ['ok' => false, 'ran' => $ran, 'error' => "{$f['file']}: " . $e->getMessage()];
                }
                $ms = (int)((hrtime(true) - $t0) / 1e6);
                if (isset($done[$v])) { $ran[] = ['version' => $v, 'name' => $f['name'], 'ms' => $ms]; continue; }   // repair: รันซ้ำ ไม่บันทึกใหม่
                $this->db->prepare('INSERT INTO ' . self::TABLE . ' (version, name, checksum, applied_by, duration_ms) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$v, $f['name'], $f['checksum'], mb_substr($by, 0, 64), $ms]);
                $ran[] = ['version' => $v, 'name' => $f['name'], 'ms' => $ms];
            }
            return ['ok' => true, 'ran' => $ran, 'error' => ''];
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('mcp_mgr_migrate')");
        }
    }

    /** รันเฉพาะเมื่อมีไฟล์ใหม่ (เช็กเร็ว: นับแถวเทียบจำนวนไฟล์) — ใช้ตอนล็อกอิน / ติดตั้ง */
    public function upgrade(string $by): array
    {
        static $checked = false;
        if ($checked) return ['ok' => true, 'ran' => [], 'error' => ''];
        $checked = true;
        if ($this->hasTable() && !$this->pending()) return ['ok' => true, 'ran' => [], 'error' => ''];
        $r = $this->migrate($by);
        if (!$r['ok']) error_log('[admin] migrate: ' . $r['error']);
        return $r;
    }

    /** บันทึกสถานะ checksum ใหม่ของไฟล์ที่ถูกแก้หลังรัน (ยืนยันว่าโครงสร้างตรงแล้ว) */
    public function accept(string $version): bool
    {
        $f = $this->files()[$version] ?? null;
        if (!$f || !$this->hasTable()) return false;
        $s = $this->db->prepare('UPDATE ' . self::TABLE . ' SET checksum = ?, name = ? WHERE version = ?');
        $s->execute([$f['checksum'], $f['name'], $version]);
        return $s->rowCount() > 0;
    }

    /**
     * เทียบโครงสร้างจริงกับที่ migration กำหนด (ตาราง + คอลัมน์)
     * @return array{missing_tables:list<string>, missing_columns:list<string>, extra_tables:list<string>, expected:int}
     */
    public function schemaCheck(): array
    {
        $want = [];
        foreach ($this->files() as $f) {
            $sql = self::stripComments($f['sql']);
            if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\((.*?)\)\s*ENGINE/is', $sql, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $m) {
                    $want[$m[1]] ??= [];
                    foreach (preg_split('/,\s*\n/', $m[2]) as $line) {
                        if (preg_match('/^\s*`?(\w+)`?\s+\w/', $line, $c) && !preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FULLTEXT|FOREIGN)$/i', $c[1])) $want[$m[1]][$c[1]] = true;
                    }
                }
            }
            if (preg_match_all('/ALTER\s+TABLE\s+`?(\w+)`?\s+ADD\s+COLUMN\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $sql, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $m) $want[$m[1]][$m[2]] = true;
            }
        }
        $have = [];
        foreach ($this->db->query('SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as $r) $have[$r['t']][$r['c']] = true;
        $mt = []; $mc = [];
        foreach ($want as $t => $cols) {
            if (!isset($have[$t])) { $mt[] = $t; continue; }
            foreach (array_keys($cols) as $c) if (!isset($have[$t][$c])) $mc[] = "$t.$c";
        }
        $extra = array_values(array_filter(array_keys($have), fn($t) => str_starts_with($t, 'mgr_') && $t !== self::TABLE && !isset($want[$t])));
        return ['missing_tables' => $mt, 'missing_columns' => $mc, 'extra_tables' => $extra, 'expected' => count($want)];
    }

    /** ข้อมูลฐานข้อมูล: เวอร์ชันเซิร์ฟเวอร์, ชื่อ, ขนาด, ตาราง */
    public function info(): array
    {
        $tables = [];
        foreach ($this->db->query('SELECT TABLE_NAME n, ENGINE e, TABLE_COLLATION co, DATA_LENGTH + INDEX_LENGTH sz, CREATE_TIME ct
            FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME') as $t) {
            $t['rows'] = (int)$this->db->query('SELECT COUNT(*) FROM `' . str_replace('`', '', $t['n']) . '`')->fetchColumn();
            $tables[] = $t;
        }
        return ['server' => (string)$this->db->query('SELECT VERSION()')->fetchColumn(), 'name' => (string)$this->db->query('SELECT DATABASE()')->fetchColumn(),
            'size' => array_sum(array_column($tables, 'sz')), 'tables' => $tables,
            'created' => $tables ? min(array_filter(array_column($tables, 'ct')) ?: ['']) : ''];
    }

    /**
     * สำรองฐานข้อมูลเป็น SQL (โครงสร้าง + ข้อมูล) ส่งออกทีละส่วนผ่าน $write — นำกลับด้วย mysql < ไฟล์ หรือ phpMyAdmin
     * มีข้อมูลสำคัญ (hash รหัสผ่าน, API key ที่เข้ารหัส) — ต้องเก็บเหมือนไฟล์ config.php
     */
    public function dump(callable $write): void
    {
        $write("-- MCP Manager database backup\n-- database: " . $this->db->query('SELECT DATABASE()')->fetchColumn()
            . "\n-- created: " . date('Y-m-d H:i:s') . "\n-- server: " . $this->db->query('SELECT VERSION()')->fetchColumn()
            . "\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
        foreach ($this->db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_NUM) as [$t]) {
            $q = '`' . str_replace('`', '``', $t) . '`';
            $create = $this->db->query("SHOW CREATE TABLE $q")->fetch(\PDO::FETCH_NUM)[1];
            $write("DROP TABLE IF EXISTS $q;\n$create;\n\n");
            $st = $this->db->query("SELECT * FROM $q", \PDO::FETCH_NUM);
            $buf = []; $len = 0;
            while ($row = $st->fetch()) {
                $vals = array_map(fn($v) => $v === null ? 'NULL' : $this->db->quote((string)$v), $row);
                $buf[] = '(' . implode(',', $vals) . ')'; $len += strlen(end($buf));
                if ($len > 512000) { $write("INSERT INTO $q VALUES\n" . implode(",\n", $buf) . ";\n"); $buf = []; $len = 0; }
            }
            if ($buf) $write("INSERT INTO $q VALUES\n" . implode(",\n", $buf) . ";\n");
            $write("\n");
        }
        $write("SET FOREIGN_KEY_CHECKS=1;\n");
    }

    public static function stripComments(string $sql): string
    {
        return preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    }

    /** @return list<string> */
    public static function statements(string $sql): array
    {
        return array_values(array_filter(array_map('trim', explode(';', self::stripComments($sql)))));
    }
}
