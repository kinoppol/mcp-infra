<?php
declare(strict_types=1);

namespace Mcp;

use Mcp\Admin\Store;

/**
 * ผังติดตั้ง AP: เก็บแปลน + ตำแหน่ง AP และวิเคราะห์ระยะห่าง
 * ใช้ร่วมกันทั้งหน้า admin › ผังติดตั้ง AP และ tool unifi_ap_spacing
 *
 * ระยะคิดจากสเกลของแปลน · แปลนที่อยู่อาคารเดียวกัน (ชื่อ building ตรงกัน) ถือว่าวางซ้อนกันโดยมุมซ้ายบนตรงกัน
 * จึงคิดระยะข้ามชั้นได้ · ต่างอาคารไม่รู้ตำแหน่งสัมพัทธ์ จึงไม่คิดระยะ
 */
final class Floorplan
{
    /** เกณฑ์ตั้งต้น (เมตร) — ค่าประมาณทั่วไปสำหรับในอาคาร ปรับได้จากหน้าเว็บ/พารามิเตอร์ของ tool */
    public const NEAR = 8.0;
    public const FAR = 25.0;
    public const RADIUS = 12.0;
    /** AP ช่องเดียวกันที่ใกล้กว่านี้ถือว่ารบกวนกัน (ข้ามชั้นใช้ครึ่งเดียว เพราะพื้นคอนกรีตกั้น) */
    private const CO = ['2g' => 30.0, '5g' => 20.0];
    public const MAX_IMAGE = 3_000_000;

    public function __construct(private \PDO $db) {}

    public static function open(Config $c): self
    {
        return new self(Store::connect($c));
    }

    /** แปลนของ site (ไม่รวมรูป) เรียงตามอาคาร/ชั้น */
    public function plans(string $console, string $ref): array
    {
        $s = $this->db->prepare('SELECT id, console, site_ref, name, building, floor, floor_height, width_m, img_w, img_h, image_type, UNIX_TIMESTAMP(updated_at) AS ver
            FROM mgr_floorplans WHERE console = ? AND site_ref = ? ORDER BY building, floor, name');
        $s->execute([$console, $ref]);
        return array_map([self::class, 'cast'], $s->fetchAll());
    }

    public function plan(int $id): ?array
    {
        $s = $this->db->prepare('SELECT * FROM mgr_floorplans WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        return $r ? self::cast($r) : null;
    }

    private static function cast(array $r): array
    {
        foreach (['id', 'floor', 'img_w', 'img_h'] as $k) $r[$k] = (int)$r[$k];
        $r['floor_height'] = (float)$r['floor_height'];
        $r['width_m'] = $r['width_m'] === null ? null : (float)$r['width_m'];
        $r['height_m'] = $r['width_m'] === null ? null : round($r['width_m'] * $r['img_h'] / max(1, $r['img_w']), 2);
        return $r;
    }

    /** @return list<array{mac:string,plan_id:int,x:float,y:float}> */
    public function placements(string $console, string $ref): array
    {
        $s = $this->db->prepare('SELECT a.mac, a.plan_id, a.x, a.y FROM mgr_floorplan_aps a JOIN mgr_floorplans p ON p.id = a.plan_id WHERE p.console = ? AND p.site_ref = ?');
        $s->execute([$console, $ref]);
        return array_map(fn($r) => ['mac' => $r['mac'], 'plan_id' => (int)$r['plan_id'], 'x' => (float)$r['x'], 'y' => (float)$r['y']], $s->fetchAll());
    }

    /**
     * เพิ่ม (id = 0) หรือแก้แปลน
     * @param array $f name, building, floor, floor_height, width_m, height_m (เฉพาะพื้นที่เปล่า)
     * @param ?string $image เนื้อไฟล์รูป (null = คงเดิม / พื้นที่เปล่า)
     */
    public function save(int $id, string $console, string $ref, array $f, ?string $image, string $user): int
    {
        $old = $id ? ($this->plan($id) ?? throw new \InvalidArgumentException('ไม่พบแปลนนี้')) : null;
        $name = mb_substr(trim((string)($f['name'] ?? '')), 0, 120);
        if ($name === '') throw new \InvalidArgumentException('ต้องระบุชื่อแปลน');
        $num = function (string $k, float $min, float $max, string $label) use ($f): ?float {
            $v = trim((string)($f[$k] ?? ''));
            if ($v === '') return null;
            if (!is_numeric($v) || (float)$v < $min || (float)$v > $max) throw new \InvalidArgumentException("$label ต้องเป็นตัวเลข $min–$max");
            return (float)$v;
        };
        $w = $num('width_m', 1, 5000, 'ความกว้างจริง (เมตร)');
        $type = $old['image_type'] ?? '';
        $iw = $old['img_w'] ?? 0;
        $ih = $old['img_h'] ?? 0;
        $b64 = $old['image'] ?? null;
        if ($image !== null) {
            if (strlen($image) > self::MAX_IMAGE) throw new \InvalidArgumentException('รูปใหญ่เกิน ' . intdiv(self::MAX_IMAGE, 1_000_000) . ' MB');
            $i = @getimagesizefromstring($image);
            if (!$i || !in_array($i['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) || $i[0] < 1 || $i[1] < 1) throw new \InvalidArgumentException('รองรับเฉพาะรูป JPG, PNG หรือ WebP');
            [$iw, $ih] = $i;
            $type = $i['mime'];
            $b64 = base64_encode($image);
            $max = (int)$this->db->query('SELECT @@max_allowed_packet')->fetchColumn();
            if (strlen($b64) + 10_000 > $max) throw new \InvalidArgumentException('ฐานข้อมูลรับรูปขนาดนี้ไม่ได้ (max_allowed_packet = ' . intdiv($max, 1024) . ' KB) — ย่อรูปหรือเพิ่มค่านี้');
        } elseif ($type === '') {   // พื้นที่เปล่า: สัดส่วนมาจากกว้าง × ยาว
            $h = $num('height_m', 1, 5000, 'ความยาวจริง (เมตร)');
            if ($w === null || $h === null) throw new \InvalidArgumentException('พื้นที่เปล่าต้องระบุความกว้างและความยาวจริง (เมตร) หรือเลือกรูปแปลน');
            $iw = 1000;
            $ih = max(1, (int)round(1000 * $h / $w));
        }
        $row = [$name, mb_substr(trim((string)($f['building'] ?? '')), 0, 120), (int)($num('floor', -10, 200, 'ชั้น') ?? 1),
            $num('floor_height', 2, 20, 'ความสูงต่อชั้น (เมตร)') ?? 3.5, $w, $iw, $ih, $type, $b64, $user];
        if ($id) {
            $this->db->prepare('UPDATE mgr_floorplans SET name=?, building=?, floor=?, floor_height=?, width_m=?, img_w=?, img_h=?, image_type=?, image=?, updated_by=? WHERE id=?')->execute([...$row, $id]);
            return $id;
        }
        $this->db->prepare('INSERT INTO mgr_floorplans (name, building, floor, floor_height, width_m, img_w, img_h, image_type, image, updated_by, console, site_ref) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([...$row, $console, $ref]);
        return (int)$this->db->lastInsertId();
    }

    /** ตั้งสเกล: ความกว้างจริงของทั้งแปลน (หน้าเว็บคำนวณจากระยะจริงของจุดสองจุด) */
    public function setWidth(int $id, float $w, string $user): void
    {
        if (!is_finite($w) || $w < 1 || $w > 5000) throw new \InvalidArgumentException('สเกลที่ได้ไม่สมเหตุสมผล (แปลนกว้าง ' . round($w, 1) . ' เมตร) — ลองวัดใหม่');
        $this->db->prepare('UPDATE mgr_floorplans SET width_m=?, updated_by=? WHERE id=?')->execute([round($w, 2), $user, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->prepare('DELETE FROM mgr_floorplan_aps WHERE plan_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM mgr_floorplans WHERE id = ?')->execute([$id]);
    }

    /** วาง/ย้าย AP (AP หนึ่งตัวอยู่ได้แปลนเดียว) */
    public function place(array $plan, string $mac, float $x, float $y): void
    {
        $this->db->prepare('INSERT INTO mgr_floorplan_aps (console, mac, plan_id, x, y) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE plan_id=VALUES(plan_id), x=VALUES(x), y=VALUES(y)')
            ->execute([$plan['console'], self::mac($mac), $plan['id'], max(0, min(1, $x)), max(0, min(1, $y))]);
    }

    public function unplace(string $console, string $mac): void
    {
        $this->db->prepare('DELETE FROM mgr_floorplan_aps WHERE console = ? AND mac = ?')->execute([$console, self::mac($mac)]);
    }

    private static function mac(string $m): string
    {
        $h = strtolower(preg_replace('/[^0-9A-Fa-f]/', '', $m) ?? '');
        if (strlen($h) !== 12) throw new \InvalidArgumentException('MAC ไม่ถูกต้อง');
        return implode(':', str_split($h, 2));
    }

    /**
     * วิเคราะห์ระยะห่างของ AP ที่วางแล้ว
     * @param array $plans จาก plans()
     * @param array $placed จาก placements()
     * @param array<string,array> $aps MAC → ['name','online','clients','radios' => ['2g' => ['channel','width','block' => [ช่องย่อย]]]]
     * @param array<string,array> $heard MAC → MAC → คลื่น → dBm ที่ได้ยินกันจริง
     * @param array $opt near, far, radius (เมตร, 0 = ค่าตั้งต้น)
     */
    public static function analyze(array $plans, array $placed, array $aps, array $heard, array $opt = []): array
    {
        $near = (float)($opt['near'] ?? 0) ?: self::NEAR;
        $far = (float)($opt['far'] ?? 0) ?: self::FAR;
        $radius = (float)($opt['radius'] ?? 0) ?: self::RADIUS;
        if ($near >= $far) throw new \InvalidArgumentException('ระยะ "ใกล้เกินไป" ต้องน้อยกว่าระยะ "ห่างเกินไป"');
        $byId = array_column($plans, null, 'id');
        $pos = [];
        $noScale = [];
        foreach ($plans as $pl) if ($pl['width_m'] === null) $noScale[] = $pl['name'];
        foreach ($placed as $p) {
            $pl = $byId[$p['plan_id']] ?? null;
            if (!$pl || $pl['width_m'] === null) continue;
            $pos[$p['mac']] = ['plan' => $pl, 'x' => $p['x'] * $pl['width_m'], 'y' => $p['y'] * $pl['height_m'], 'z' => $pl['floor'] * $pl['floor_height']];
        }
        $name = fn(string $m) => (string)($aps[$m]['name'] ?? $m);
        $rows = [];
        $pairs = [];
        foreach ($pos as $m => $p) {
            $rows[$m] = ['ap' => $name($m), 'mac' => $m, 'plan_id' => $p['plan']['id'], 'plan' => $p['plan']['name'], 'online' => $aps[$m]['online'] ?? null,
                'channels' => array_map(fn($r) => $r['channel'], $aps[$m]['radios'] ?? []), 'nearest' => null, 'nearest_m' => null, 'issues' => []];
        }

        $macs = array_keys($pos);
        for ($i = 0, $n = count($macs); $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
            [$a, $b] = [$macs[$i], $macs[$j]];
            [$p, $q] = [$pos[$a], $pos[$b]];
            $samePlan = $p['plan']['id'] === $q['plan']['id'];
            if (!$samePlan) {
                if ($p['plan']['building'] === '' || $p['plan']['building'] !== $q['plan']['building']) continue;
                if ($p['plan']['floor'] === $q['plan']['floor']) continue;   // คนละแปลนในชั้นเดียวกัน (เช่น ปีกซ้าย/ขวา) ไม่รู้ตำแหน่งสัมพัทธ์
            }
            $d = round(sqrt(($p['x'] - $q['x']) ** 2 + ($p['y'] - $q['y']) ** 2 + ($p['z'] - $q['z']) ** 2), 1);
            if ($samePlan) foreach ([[$a, $b], [$b, $a]] as [$s, $t]) if ($rows[$s]['nearest_m'] === null || $d < $rows[$s]['nearest_m']) {
                $rows[$s]['nearest_m'] = $d;
                $rows[$s]['nearest'] = $name($t);
            }

            $sig = [];
            foreach (['2g', '5g'] as $band) {
                $v = array_filter([$heard[$a][$b][$band] ?? null, $heard[$b][$a][$band] ?? null], fn($x) => $x !== null);
                if ($v) $sig[$band] = max($v);
            }
            $issue = [];
            if ($samePlan && $d < $near) $issue['near'] = "ใกล้กันเกินไป ($d ม.)";
            foreach (self::CO as $band => $lim) {
                [$ra, $rb] = [$aps[$a]['radios'][$band] ?? null, $aps[$b]['radios'][$band] ?? null];
                if (!$ra || !$rb || empty($aps[$a]['online']) || empty($aps[$b]['online'])) continue;
                if ($d > ($samePlan ? $lim : $lim / 2)) continue;
                $hit = $band === '2g' ? abs($ra['channel'] - $rb['channel']) < 4 : (bool)array_intersect($ra['block'], $rb['block']);
                if ($hit) $issue["co_$band"] = ($band === '2g' ? '2.4' : '5') . " GHz ช่องทับกัน ({$ra['channel']} กับ {$rb['channel']}) ห่าง $d ม." . ($samePlan ? '' : ' คนละชั้น');
            }
            // แรงกว่าที่เป็นไปได้ในที่โล่ง (ส่ง 20 dBm + เสาอากาศสองฝั่ง 6 dB + เผื่อ 5 dB) = สเกลหรือตำแหน่งบนผังผิด
            foreach ($sig as $band => $v) {
                if ($v > 31 - ($band === '2g' ? 40 : 47) - 20 * log10(max(1, $d))) $issue['check'] = "ได้ยินกันแรงถึง $v dBm ซึ่งแรงเกินระยะ $d ม. — ตรวจสเกลหรือตำแหน่งบนผัง";
            }
            if (!$issue) continue;
            $pairs[] = ['a' => $name($a), 'b' => $name($b), 'a_mac' => $a, 'b_mac' => $b, 'distance_m' => $d, 'same_floor' => $samePlan, 'signal_dbm' => $sig ?: null, 'issues' => $issue];
            foreach ([[$a, $b], [$b, $a]] as [$s, $t]) foreach ($issue as $k => $txt) $rows[$s]['issues'][] = ['type' => $k, 'text' => $name($t) . ': ' . $txt];
        }

        $sum = [];
        foreach ($plans as $pl) {
            $in = array_filter($pos, fn($p) => $p['plan']['id'] === $pl['id']);
            $ds = [];
            foreach (array_keys($in) as $m) {
                $v = $rows[$m]['nearest_m'];
                if ($v === null) continue;
                $ds[] = $v;
                if ($v > $far) $rows[$m]['issues'][] = ['type' => 'far', 'text' => "AP ใกล้สุดห่าง $v ม. — ระหว่างทางอาจมีจุดอับสัญญาณ"];
            }
            $sum[] = ['plan_id' => $pl['id'], 'plan' => $pl['name'], 'building' => $pl['building'], 'floor' => $pl['floor'],
                'size_m' => $pl['width_m'] === null ? null : "{$pl['width_m']} × {$pl['height_m']}",
                'aps' => count(array_filter($placed, fn($p) => $p['plan_id'] === $pl['id'])),
                'nearest_avg_m' => $ds ? round(array_sum($ds) / count($ds), 1) : null, 'nearest_min_m' => $ds ? min($ds) : null, 'nearest_max_m' => $ds ? max($ds) : null,
                'coverage_pct' => $in ? self::coverage($pl, $in, $radius) : null];
        }
        usort($pairs, fn($x, $y) => $x['distance_m'] <=> $y['distance_m']);
        $rows = array_values($rows);
        usort($rows, fn($x, $y) => count($y['issues']) <=> count($x['issues']) ?: strnatcmp($x['ap'], $y['ap']));
        return ['criteria' => ['near_m' => $near, 'far_m' => $far, 'radius_m' => $radius, 'co_channel_m' => self::CO], 'plans' => $sum, 'aps' => $rows,
            'problem_pairs' => $pairs, 'plans_without_scale' => $noScale];
    }

    /** % ของพื้นที่แปลนที่อยู่ในรัศมีของ AP อย่างน้อยหนึ่งตัว (ไม่คิดผนัง) */
    private static function coverage(array $pl, array $in, float $r): int
    {
        $n = 40;
        $hit = 0;
        for ($i = 0; $i < $n; $i++) for ($j = 0; $j < $n; $j++) {
            $x = ($i + .5) / $n * $pl['width_m'];
            $y = ($j + .5) / $n * $pl['height_m'];
            foreach ($in as $p) if (($p['x'] - $x) ** 2 + ($p['y'] - $y) ** 2 <= $r * $r) { $hit++; break; }
        }
        return (int)round(100 * $hit / ($n * $n));
    }
}
