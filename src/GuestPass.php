<?php
namespace Mcp;

use Mcp\Admin\ConfigWriter;
use Mcp\Tools\Unifi;

/**
 * แขก WiFi ไม่ต้องล็อกอิน Captive Portal (ใช้เมื่อแยก VLAN ให้ SSID แขกไม่ได้)
 * อ่าน MAC ของเครื่องที่ต่อ SSID ที่กำหนดจาก UniFi → สร้างบัญชี MAC ใน FreeRADIUS แบบมีวันหมดอายุ
 * → pfSense Captive Portal แบบ RADIUS MAC Authentication ปล่อยผ่านเอง (MAC อื่นยังเจอหน้าล็อกอิน)
 *
 * ตั้งได้หลายโปรไฟล์ (โรงแรม, งานอบรม …) เปิด/ปิดแยกกัน · ปิด = ลบ MAC ของโปรไฟล์นั้นออกจาก RADIUS แต่เก็บการตั้งค่าไว้
 * บัญชีที่สร้างอยู่ในกลุ่ม wifi-guest-<โปรไฟล์> จึงไม่แตะบัญชีผู้ใช้อื่น · เรียกทุกนาทีด้วย bin/guest-pass.php
 */
final class GuestPass
{
    /** รูปแบบ MAC ที่ pfSense ส่งเป็นชื่อผู้ใช้ (ต้องตรงกับช่อง MAC Address Format) */
    public const FORMATS = ['colon' => 'Default (00:11:22:33:44:55)', 'singledash' => 'Single Dash (001122-334455)', 'ietf' => 'IETF (00-11-22-33-44-55)',
        'cisco' => 'Cisco (0011.2233.4455)', 'unformatted' => 'Unformatted (001122334455)'];
    public const PROFILE = ['enabled' => false, 'console' => '', 'site' => '', 'ssids' => [], 'hours' => 24];
    public const GROUP = 'wifi-guest-';
    private const MANUAL = 'manual';   // เครื่องที่ปล่อยผ่านด้วยมือ อยู่จนหมดอายุ ไม่ขึ้นกับโปรไฟล์

    private array $o;

    public function __construct(private Config $c)
    {
        $this->o = self::options($c);
    }

    /** @return array{secret: string, mac_format: string, profiles: array<string, array>} */
    public static function options(Config $c): array
    {
        $g = (array)$c->get('GUEST_PASS', []);
        $f = (string)($g['mac_format'] ?? 'colon');
        $o = ['secret' => (string)($g['secret'] ?? ''), 'mac_format' => isset(self::FORMATS[$f]) ? $f : 'colon', 'profiles' => []];
        foreach ((array)($g['profiles'] ?? []) as $n => $p) {
            if (!is_array($p) || !self::validName((string)$n)) continue;
            $p = array_replace(self::PROFILE, array_intersect_key($p, self::PROFILE));
            $p['ssids'] = array_values(array_filter(array_map('strval', (array)$p['ssids']), fn($s) => $s !== ''));
            $p['hours'] = max(1, min(720, (int)$p['hours']));
            $o['profiles'][(string)$n] = $p;
        }
        return $o;
    }

    public static function validName(string $n): bool
    {
        return $n !== self::MANUAL && (bool)preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $n);
    }

    private function active(): array
    {
        return array_filter($this->o['profiles'], fn($p) => $p['enabled']);
    }

    /** งานตามเวลามีอะไรต้องทำไหม (ปิดหมดแล้วและลบ MAC ครบแล้ว = ไม่มี) */
    public function hasWork(): bool
    {
        return $this->active() || ($this->o['profiles'] && empty($this->state()['clean']));
    }

    public function enabled(): bool
    {
        return (bool)$this->active();
    }

    // ---------------------------------------------------------------- MAC
    public static function hex(string $mac): string
    {
        $h = strtolower((string)preg_replace('/[^0-9A-Fa-f]/', '', $mac));
        if (strlen($h) !== 12 || $h === '000000000000' || $h === 'ffffffffffff') throw new \InvalidArgumentException("MAC ไม่ถูกต้อง: $mac");
        return $h;
    }

    public static function format(string $mac, string $fmt): string
    {
        $h = self::hex($mac);
        return match ($fmt) {
            'unformatted' => $h,
            'singledash' => substr($h, 0, 6) . '-' . substr($h, 6),
            'ietf' => implode('-', str_split($h, 2)),
            'cisco' => implode('.', str_split($h, 4)),
            default => implode(':', str_split($h, 2)),
        };
    }

    // ---------------------------------------------------------------- RADIUS
    private function q(string $sql, array $p = []): array
    {
        $s = Db::pdo($this->c)->prepare($sql); $s->execute($p);
        return $s->fetchAll();
    }

    private function x(string $sql, array $p = []): int
    {
        $s = Db::pdo($this->c)->prepare($sql); $s->execute($p);
        return $s->rowCount();
    }

    /** บัญชี MAC ที่ระบบนี้สร้าง: username ตัวเล็ก => [username, mac (hex), profile, pass, exp (unix, 0 = ไม่มี)] */
    private function passes(): array
    {
        $out = [];
        foreach ($this->q('SELECT username AS u, groupname AS g FROM radusergroup WHERE groupname LIKE ?', [self::GROUP . '%']) as $r) {
            $u = (string)$r['u'];
            // ต้องเป็นชื่อแบบ MAC เท่านั้น — บัญชีคนที่ถูกใส่กลุ่มนี้เองจะไม่ถูกแตะ
            if (!preg_match('/^[0-9A-Fa-f]{2}([:-]?[0-9A-Fa-f]{2}){5}$|^[0-9A-Fa-f]{4}(\.[0-9A-Fa-f]{4}){2}$/', $u)) continue;
            $out[strtolower($u)] = ['username' => $u, 'mac' => self::hex($u), 'profile' => substr((string)$r['g'], strlen(self::GROUP)), 'pass' => '', 'exp' => 0];
        }
        // แยกคำสั่งแทน JOIN: บางระบบ radcheck กับ radusergroup ใช้ collation ต่างกัน
        foreach (array_chunk(array_column($out, 'username'), 500) as $us)
            foreach ($this->q("SELECT username AS u, attribute AS a, value AS v FROM radcheck WHERE attribute IN ('Cleartext-Password','Expiration') AND username IN (" . implode(',', array_fill(0, count($us), '?')) . ')', $us) as $r) {
                $k = strtolower((string)$r['u']);
                if (!isset($out[$k])) continue;
                if (strcasecmp((string)$r['a'], 'Expiration') === 0) $out[$k]['exp'] = (int)strtotime((string)$r['v']); else $out[$k]['pass'] = (string)$r['v'];
            }
        return $out;
    }

    private function put(string $user, string $profile, int $exp): void
    {
        $this->drop($user);
        $this->x("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Cleartext-Password', ':=', ?)", [$user, $this->o['secret']]);
        $this->x("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Expiration', ':=', ?)", [$user, date('d M Y H:i:s', $exp)]);
        $this->x('INSERT INTO radusergroup (username, groupname, priority) VALUES (?, ?, 1)', [$user, self::GROUP . $profile]);
    }

    private function drop(string $user): void
    {
        $this->x("DELETE FROM radcheck WHERE username=? AND attribute IN ('Cleartext-Password','Expiration')", [$user]);
        $this->x('DELETE FROM radusergroup WHERE username=? AND groupname LIKE ?', [$user, self::GROUP . '%']);
    }

    private function tx(callable $fn): void
    {
        $pdo = Db::pdo($this->c); $pdo->beginTransaction();
        try { $fn(); $pdo->commit(); } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    /** มีบัญชีชื่อนี้อยู่แล้วไหม (เรียกเฉพาะชื่อที่ไม่อยู่ใน passes = ไม่ได้สร้างจากระบบนี้) */
    private function foreign(string $user): bool
    {
        // แถวที่ใช้ MAC secret ของเราเป็นรหัส = ของเราเอง (เช่น ระบบอื่นล้าง radusergroup ไป) → สร้างใหม่ได้
        if ($this->o['secret'] !== '' && $this->q("SELECT 1 FROM radcheck WHERE username=? AND attribute='Cleartext-Password' AND value=? LIMIT 1", [$user, $this->o['secret']])) return false;
        return $this->q('SELECT 1 FROM radcheck WHERE username=? LIMIT 1', [$user]) || $this->q('SELECT 1 FROM radusergroup WHERE username=? LIMIT 1', [$user]);
    }

    // ---------------------------------------------------------------- UniFi
    /** เครื่องที่ต่อ SSID ของโปรไฟล์อยู่ตอนนี้ (ไม่ยอมรับ SSID ที่ไม่มีรหัส เพราะจะกลายเป็นปล่อยทุกคนผ่าน) */
    private function clients(array $p): array
    {
        if (!$p['ssids'] || $p['site'] === '') throw new \RuntimeException('ยังไม่ได้กำหนด site หรือ SSID');
        $r = (new Unifi($this->c))->ssidClients($p['console'], $p['site'], $p['ssids']);
        if ($r['open']) throw new \RuntimeException('SSID ที่ไม่มีรหัสผ่านใช้ไม่ได้ เพราะทุกคนจะผ่าน Captive Portal โดยไม่ล็อกอิน: ' . implode(', ', $r['open']));
        if (count($r['missing']) === count($p['ssids'])) throw new \RuntimeException('ไม่พบ SSID ใน UniFi: ' . implode(', ', $r['missing']));
        return $r;
    }

    private function needSecret(): void
    {
        if (strlen($this->o['secret']) < 12) throw new \RuntimeException('ยังไม่มี MAC secret — บันทึกโปรไฟล์ที่หน้า เครือข่าย › แขก WiFi (admin) เพื่อสร้าง');
    }

    // ---------------------------------------------------------------- งานหลัก
    /** ซิงก์หนึ่งรอบทุกโปรไฟล์ที่เปิด + ลบที่หมดอายุและของโปรไฟล์ที่ปิด ($apply=false = แผนเท่านั้น) */
    public function sync(bool $apply): array
    {
        $on = $this->active();
        if ($on) $this->needSecret();
        $now = time(); $have = $this->passes();
        $add = $ext = $del = $skip = $todo = $live = $err = $warn = []; $n = 0;
        foreach ($on as $name => $p) {
            try { $cl = $this->clients($p); } catch (\Throwable $e) { $err[$name] = $e->getMessage(); continue; }   // อ่านไม่ได้ = ไม่แตะของเดิม
            if ($cl['missing']) $warn[] = "$name: ไม่พบ SSID " . implode(', ', $cl['missing']);
            $ttl = $p['hours'] * 3600; $step = min(3600, intdiv($ttl, 4));
            foreach ($cl['clients'] as $x) {
                try { $user = self::format($x['mac'], $this->o['mac_format']); } catch (\InvalidArgumentException) { continue; }
                $k = strtolower($user);
                if (isset($live[$k])) continue;
                $live[$k] = true; $n++;
                $label = ['profile' => $name, 'mac' => $x['mac'], 'name' => $x['name'], 'ssid' => $x['ssid']];
                $h = $have[$k] ?? null;
                if (!$h) {
                    if ($this->foreign($user)) { $skip[] = $label + ['reason' => 'มีบัญชี RADIUS ชื่อนี้อยู่แล้ว']; continue; }
                    $add[] = $label; $todo[] = fn() => $this->put($user, $name, $now + $ttl);
                } elseif ($h['pass'] !== $this->o['secret'] || ($h['profile'] !== self::MANUAL && !isset($on[$h['profile']])) || $now + $ttl - $h['exp'] > $step) {
                    $ext[] = $label; $exp = max($h['exp'], $now + $ttl); $g = $h['profile'] === self::MANUAL ? self::MANUAL : $name;
                    $todo[] = fn() => $this->put($user, $g, $exp);
                }
            }
        }
        foreach ($have as $k => $p) {
            $off = $p['profile'] !== self::MANUAL && !isset($on[$p['profile']]);
            if (isset($live[$k]) || (!$off && $p['exp'] > $now)) continue;
            $del[] = ['mac' => $p['username'], 'profile' => $p['profile'], 'reason' => $off ? 'โปรไฟล์ปิดอยู่' : 'หมดอายุ']; $todo[] = fn() => $this->drop($p['username']);
        }
        if ($apply && $todo) $this->tx(function () use ($todo) { foreach ($todo as $f) $f(); });
        return ['profiles' => array_keys($on), 'connected' => $n, 'added' => $add, 'renewed' => $ext, 'removed' => $del] + array_filter(['skipped' => $skip, 'errors' => $err, 'warnings' => $warn]);
    }

    /** ซิงก์จริง + จดผลไว้ให้หน้าเว็บ/tool ดู */
    public function run(): array
    {
        $prev = $this->state();
        try { $r = $this->sync(true); $msg = implode(' · ', array_map(fn($k, $v) => "$k: $v", array_keys($r['errors'] ?? []), $r['errors'] ?? [])); }
        catch (\Throwable $e) { $r = []; $msg = $e->getMessage(); }
        $ok = $msg === '';
        $s = ['time' => time(), 'ok' => $ok, 'error' => $msg, 'connected' => $r['connected'] ?? null, 'warning' => implode(' · ', $r['warnings'] ?? []), 'clean' => $ok && !$this->active(),
            'recent' => array_slice(array_merge(array_map(fn($x) => ['time' => time()] + $x, $r['added'] ?? []), (array)($prev['recent'] ?? [])), 0, 30)];
        @file_put_contents($this->file(), json_encode($s, JSON_UNESCAPED_UNICODE), LOCK_EX);
        return ['ok' => $ok] + ($ok ? [] : ['error' => $msg]) + $r;
    }

    private function file(): string { return $this->c->root . '/logs/guest-pass.json'; }

    public function state(): array
    {
        return (array)json_decode((string)@file_get_contents($this->file()), true);
    }

    /** เปิด/ปิดโปรไฟล์ที่ตั้งไว้แล้ว — ปิด = ลบ MAC ของโปรไฟล์ออกจาก RADIUS ทันที */
    public function setEnabled(string $name, bool $on, bool $apply): array
    {
        $p = $this->o['profiles'][$name] ?? throw new \InvalidArgumentException("ไม่พบโปรไฟล์ $name — มี: " . (implode(', ', array_keys($this->o['profiles'])) ?: '(ยังไม่มี สร้างที่หน้า เครือข่าย › แขก WiFi)'));
        $o = ['profile' => $name, 'site' => $p['site'], 'ssids' => $p['ssids'], 'enabled' => ($p['enabled'] ? 'เปิด' : 'ปิด') . ' → ' . ($on ? 'เปิด' : 'ปิด')];
        $o['note'] = $on ? 'เครื่องที่ต่อ SSID เหล่านี้จะไม่ต้องล็อกอิน Captive Portal' : 'ลบ MAC ของโปรไฟล์นี้ออกจาก RADIUS และเก็บการตั้งค่าไว้ · session ที่เปิดอยู่บน pfSense ยังใช้ได้จนหมดเวลา';
        if ($on) { $this->needSecret(); $o['connected_now'] = count($this->clients($p)['clients']); }   // ตรวจ SSID ก่อนเปิด
        if (!$apply) return $o;
        $g = (array)(ConfigWriter::merged($this->c->root, [])['GUEST_PASS'] ?? []);
        $g['profiles'][$name]['enabled'] = $on;
        if (!ConfigWriter::save($this->c->root, ['GUEST_PASS' => $g])) throw new \RuntimeException('เขียน config.php ไม่ได้');
        $this->o['profiles'][$name]['enabled'] = $on;
        $r = $this->run();
        return $o + ['sync' => $r];
    }

    public function status(): array
    {
        $o = $this->o; $s = $this->state(); $now = time(); $todo = []; $live = []; $prof = [];
        foreach ($o['profiles'] as $name => $p) {
            $row = ['profile' => $name, 'enabled' => $p['enabled'], 'console' => $p['console'], 'site' => $p['site'], 'ssids' => $p['ssids'], 'hours' => $p['hours']];
            if ($p['enabled']) try { $l = $this->clients($p)['clients']; $row['connected'] = count($l); foreach ($l as $x) $live[self::hex($x['mac'])] = $x + ['profile' => $name]; }
                catch (\Throwable $e) { $row['error'] = $e->getMessage(); }
            $prof[] = $row;
        }
        $age = isset($s['time']) ? $now - (int)$s['time'] : null;
        $out = ['enabled' => $this->enabled(), 'profiles' => $prof, 'mac_format' => self::FORMATS[$o['mac_format']], 'mac_secret' => $o['secret'] !== '' ? 'ตั้งแล้ว' : 'ยังไม่ได้ตั้ง',
            'last_run' => $age === null ? 'ยังไม่เคยรัน' : ['time' => date('Y-m-d H:i:s', (int)$s['time']), 'ok' => $s['ok'] ?? false, 'connected' => $s['connected'] ?? null] + array_filter(['error' => $s['error'] ?? '', 'warning' => $s['warning'] ?? ''])];
        if (!$prof) $todo[] = 'สร้างโปรไฟล์ที่หน้า เครือข่าย › แขก WiFi (admin)';
        elseif (!$this->enabled()) $todo[] = 'ทุกโปรไฟล์ปิดอยู่ — เปิดด้วย radius_guest_pass_set หรือหน้า เครือข่าย › แขก WiFi';
        elseif ($age === null || $age > 180) $todo[] = 'งานทุกนาทียังไม่ทำงาน — ตั้ง cron ตามหน้า เครือข่าย › แขก WiFi';
        try {
            $rows = []; $seen = 0;
            foreach ($this->passes() as $p) {
                $a = [];
                try { $a = $this->q('SELECT reply, authdate FROM radpostauth WHERE username=? ORDER BY id DESC LIMIT 1', [$p['username']])[0] ?? []; } catch (\PDOException) {}
                $seen += $a ? 1 : 0; $x = $live[$p['mac']] ?? null; unset($live[$p['mac']]);
                $rows[] = ['mac' => $p['username'], 'profile' => $p['profile'], 'name' => $x['name'] ?? null, 'connected_ssid' => $x['ssid'] ?? null, 'ip' => $x['ip'] ?? null, 'expires' => $p['exp'] ? date('Y-m-d H:i', $p['exp']) : null,
                    'pfsense_last_check' => $a ? $a['reply'] . ' ' . $a['authdate'] : 'ยังไม่เคยถาม'];
            }
            $out['radius'] = 'ok'; $out['passes'] = $rows;
            if ($rows && !$seen) $todo[] = 'RADIUS ยังไม่เคยได้รับคำถามของ MAC เหล่านี้ — ตรวจว่า pfSense ตั้ง Use RADIUS MAC Authentication แล้ว (หรือ FreeRADIUS ไม่ได้บันทึก radpostauth)';
            if ($live) $out['waiting'] = array_values($live);
        } catch (\Throwable $e) {
            $out['radius'] = 'ใช้ฐานข้อมูลไม่ได้: ' . $e->getMessage(); $todo[] = 'ตรวจค่าฐานข้อมูล RADIUS ที่หน้า เครือข่าย › แขก WiFi';
        }
        return $out + ($todo ? ['todo' => $todo] : []);
    }

    /** ปล่อยผ่านเครื่องหนึ่งด้วยมือ (เช่น TV ในห้องพัก) */
    public function add(string $mac, int $hours, bool $apply): array
    {
        $this->needSecret();
        $user = self::format($mac, $this->o['mac_format']); $have = $this->passes()[strtolower($user)] ?? null;
        if (!$have && $this->foreign($user)) throw new \RuntimeException("มีบัญชี RADIUS ชื่อ $user อยู่แล้วและไม่ได้สร้างจากระบบนี้");
        $exp = time() + 3600 * max(1, min(8760, $hours ?: 24));
        if ($apply) $this->tx(fn() => $this->put($user, self::MANUAL, $exp));
        return ['mac' => $user, 'expires' => ($have ? date('Y-m-d H:i', $have['exp']) . ' → ' : '') . date('Y-m-d H:i', $exp), 'note' => 'มีผลเมื่อเครื่องเปิดหน้าเว็บ/ตรวจ Captive Portal ครั้งถัดไป · ไม่ขึ้นกับการเปิด/ปิดโปรไฟล์'];
    }

    public function remove(string $mac, bool $apply): array
    {
        $h = self::hex($mac); $del = array_filter($this->passes(), fn($p) => $p['mac'] === $h);
        if (!$del) throw new \InvalidArgumentException('ไม่พบ MAC นี้ในรายการที่ปล่อยผ่าน');
        if ($apply) $this->tx(function () use ($del) { foreach ($del as $p) $this->drop($p['username']); });
        return ['removed' => array_values(array_column($del, 'username')), 'note' => 'session ที่เปิดอยู่บน pfSense ยังใช้ได้จนหมดเวลา · ถ้าเครื่องยังต่อ SSID ของโปรไฟล์ที่เปิดอยู่ รอบถัดไปจะเพิ่มกลับ ถ้าจะกันถาวรใช้ unifi_client_block'];
    }

    public function tools(): array
    {
        $mac = ['mac' => ['string', 'MAC ของเครื่อง (รูปแบบใดก็ได้)', true]];
        $w = fn(string $n, string $d, array $p, callable $f) => ['name' => "radius_guest_pass_$n", 'write' => true, 'description' => $d, 'params' => $p, 'preview' => fn($a) => $f($a, false), 'fn' => fn($a) => $f($a, true)];
        return [
            ['name' => 'radius_guest_pass_status', 'write' => false, 'description' => 'แขก WiFi ที่ไม่ต้องล็อกอิน Captive Portal: โปรไฟล์ที่เปิด/ปิด, SSID, งานทุกนาทีทำงานไหม, MAC ที่ปล่อยผ่านและวันหมดอายุ, pfSense มาถามครั้งล่าสุดเมื่อไร, สิ่งที่ยังต้องตั้ง — ใช้เมื่อแขกต่อ WiFi แล้วยังเจอหน้าล็อกอิน',
             'fn' => fn() => $this->status()],
            $w('set', 'เปิดหรือปิดโปรไฟล์แขก WiFi (ที่ตั้งไว้แล้ว) — ปิดแล้วลบ MAC ของโปรไฟล์ออกจาก RADIUS ทันทีแต่เก็บการตั้งค่าไว้เปิดใหม่ได้ · ใช้ปิดเมื่อ VLAN ของแขกใช้ได้แล้ว',
                ['profile' => ['string', 'ชื่อโปรไฟล์ (ดูจาก radius_guest_pass_status)', true], 'enabled' => ['boolean', 'true = เปิด, false = ปิด', true]], fn($a, $go) => $this->setEnabled((string)$a['profile'], (bool)$a['enabled'], $go)),
            $w('sync', 'ซิงก์ MAC ของเครื่องที่ต่อ SSID แขกเข้า RADIUS ทันที (ปกติทำเองทุกนาที) — ไม่ส่ง confirm = แสดงว่าจะเพิ่ม/ต่ออายุ/ลบเครื่องไหน', [], fn($a, $go) => $go ? $this->run() : $this->sync(false)),
            $w('add', 'ปล่อยเครื่องหนึ่งผ่าน Captive Portal โดยไม่ต้องล็อกอิน ตาม MAC (เช่น TV หรือเครื่องแขกที่มีปัญหา)', $mac + ['hours' => ['integer', 'กี่ชั่วโมง (ค่าเริ่มต้น 24, สูงสุด 8760)', false]], fn($a, $go) => $this->add((string)$a['mac'], (int)($a['hours'] ?? 0), $go)),
            $w('remove', 'ยกเลิกการปล่อยผ่าน Captive Portal ของ MAC หนึ่ง (เฉพาะรายการที่ระบบแขก WiFi สร้าง)', $mac, fn($a, $go) => $this->remove((string)$a['mac'], $go)),
        ];
    }
}
