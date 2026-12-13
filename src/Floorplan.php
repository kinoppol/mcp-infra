<?php
declare(strict_types=1);

namespace Mcp;

use Mcp\Admin\Store;

/**
 * ผังติดตั้ง AP: เก็บแปลน + ตำแหน่ง AP และวิเคราะห์ระยะห่าง
 * ใช้ร่วมกันทั้งหน้า admin › ผังติดตั้ง AP และ tool unifi_ap_spacing · ผังเป็นของ site ใน UniFi และเชื่อม site ของ Omada มาวางร่วมได้
 *
 * ระยะคิดจากสเกลของแปลน · แปลนที่อยู่อาคารเดียวกัน (ชื่อ building ตรงกัน) ถือว่าวางซ้อนกันโดยมุมซ้ายบนตรงกัน
 * จึงคิดระยะข้ามชั้นได้ · ต่างอาคารคิดระยะได้เมื่ออาคารนั้นถูกวางลงบนผังบริเวณ (แปลนที่ไม่ระบุอาคาร) แล้ว — layout.links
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
    /** ชนิดพื้นที่ / วัสดุผนัง / วัสดุพื้น / วิธีติดตั้ง ที่รับ — ค่าลดทอนของวัสดุอยู่ที่ public/admin/assets/floorplan-rf.js */
    public const ROOM = ['room' => 'ห้อง', 'corridor' => 'ทางเดิน/ระเบียง', 'stair' => 'บันได', 'building' => 'อาคาร', 'open' => 'พื้นที่โล่ง'];
    public const WALL = ['brick', 'light', 'glass', 'concrete', 'metal', 'none'];
    public const SLAB = ['concrete', 'light', 'none'];
    public const PLACE = ['' => '', 'room' => 'ในห้อง', 'corridor' => 'ระเบียง/ทางเดินหน้าห้อง', 'outdoor' => 'นอกอาคาร'];
    public const MOUNT = ['ceiling' => 'ติดเพดาน', 'wall' => 'ติดผนัง'];

    public function __construct(private \PDO $db) {}

    public static function open(Config $c): self
    {
        return new self(Store::connect($c));
    }

    /** แปลนของ site (ไม่รวมรูป) เรียงตามอาคาร/ชั้น */
    public function plans(string $console, string $ref): array
    {
        $s = $this->db->prepare('SELECT id, console, site_ref, name, building, floor, floor_height, width_m, img_w, img_h, image_type, slab, layout, UNIX_TIMESTAMP(updated_at) AS ver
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
        $l = json_decode((string)($r['layout'] ?? ''), true);
        $r['layout'] = ['rooms' => $l['rooms'] ?? [], 'walls' => $l['walls'] ?? [], 'links' => $l['links'] ?? []];
        return $r;
    }

    /** @return list<array{mac:string,plan_id:int,x:float,y:float,place:string,mount:string,height_m:?float,azimuth:?int,floor:?int}> floor = null คือชั้นเดียวกับแปลน */
    public function placements(string $console, string $ref): array
    {
        $s = $this->db->prepare('SELECT a.mac, a.plan_id, a.x, a.y, a.place, a.mount, a.height_m, a.azimuth, a.floor FROM mgr_floorplan_aps a JOIN mgr_floorplans p ON p.id = a.plan_id WHERE p.console = ? AND p.site_ref = ?');
        $s->execute([$console, $ref]);
        return array_map(fn($r) => ['mac' => $r['mac'], 'plan_id' => (int)$r['plan_id'], 'x' => (float)$r['x'], 'y' => (float)$r['y'], 'place' => $r['place'], 'mount' => $r['mount'],
            'height_m' => $r['height_m'] === null ? null : (float)$r['height_m'], 'azimuth' => $r['azimuth'] === null ? null : (int)$r['azimuth'], 'floor' => $r['floor'] === null ? null : (int)$r['floor']], $s->fetchAll());
    }

    /**
     * เพิ่ม (id = 0) หรือแก้แปลน
     * @param array $f name, building, floor, floor_height, width_m, height_m (เฉพาะพื้นที่เปล่า), slab, layout (JSON), blank = ทิ้งรูปเดิม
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
            if (!is_numeric($v) || (float)$v < $min || (float)$v > $max) throw new \InvalidArgumentException("$label ต้องเป็นตัวเลข {$min}–{$max}");
            return (float)$v;
        };
        $w = $num('width_m', 1, 5000, 'ความกว้างจริง (เมตร)');
        $slab = (string)($f['slab'] ?? $old['slab'] ?? 'concrete');
        if (!in_array($slab, self::SLAB, true)) throw new \InvalidArgumentException('ชนิดพื้นไม่ถูกต้อง');
        $layout = isset($f['layout']) ? self::cleanLayout((string)$f['layout']) : null;
        if ($old && !empty($f['blank'])) $old['image_type'] = $old['image'] = null;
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
            $num('floor_height', 2, 20, 'ความสูงต่อชั้น (เมตร)') ?? 3.5, $w, $iw, $ih, $type, $b64, $slab, $user];
        if ($id) {
            $this->db->prepare('UPDATE mgr_floorplans SET name=?, building=?, floor=?, floor_height=?, width_m=?, img_w=?, img_h=?, image_type=?, image=?, slab=?, updated_by=? WHERE id=?')->execute([...$row, $id]);
            if ($layout !== null) $this->setLayout($id, $layout, $user);
            return $id;
        }
        $this->db->prepare('INSERT INTO mgr_floorplans (name, building, floor, floor_height, width_m, img_w, img_h, image_type, image, slab, updated_by, console, site_ref) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([...$row, $console, $ref]);
        $id = (int)$this->db->lastInsertId();
        if ($layout !== null) $this->setLayout($id, $layout, $user);
        return $id;
    }

    /** บันทึกห้อง/ผนัง — คง updated_at เดิมไว้ เพราะใช้เป็นเลขเวอร์ชันของรูปแปลน */
    public function setLayout(int $id, string $json, string $user): void
    {
        $this->db->prepare('UPDATE mgr_floorplans SET layout=?, updated_by=?, updated_at=updated_at WHERE id=?')->execute([self::cleanLayout($json), $user, $id]);
    }

    /** ตรวจและจัดรูปแบบ layout: {rooms:[{n,k,m,p:[[x,y]…]}], walls:[{m,p:[[x,y],[x,y]]}], links:[{b,x,y,r}]} พิกัดเป็นสัดส่วนของแปลน · links = อาคารที่วางบนผังบริเวณ (ดู siteFrames) */
    private static function cleanLayout(string $json): string
    {
        $in = json_decode($json, true);
        if (!is_array($in)) throw new \InvalidArgumentException('ข้อมูลห้อง/ผนังไม่ถูกต้อง');
        $pts = function (mixed $p, int $min, int $max): array {
            if (!is_array($p) || count($p) < $min || count($p) > $max) throw new \InvalidArgumentException("รูปทรงห้อง/ผนังต้องมี {$min}–{$max} จุด");
            return array_map(function ($q) {
                if (!is_array($q) || !is_numeric($q[0] ?? null) || !is_numeric($q[1] ?? null)) throw new \InvalidArgumentException('พิกัดห้อง/ผนังไม่ถูกต้อง');
                return [round(max(0, min(1, (float)$q[0])), 5), round(max(0, min(1, (float)$q[1])), 5)];
            }, array_values($p));
        };
        $mat = fn($m) => in_array($m, self::WALL, true) ? $m : 'brick';
        $out = ['rooms' => [], 'walls' => [], 'links' => []];
        foreach ((array)($in['rooms'] ?? []) as $r) {
            $k = $r['k'] ?? '';
            $out['rooms'][] = ['n' => mb_substr(trim((string)($r['n'] ?? '')), 0, 80), 'k' => is_string($k) && isset(self::ROOM[$k]) ? $k : 'room', 'm' => $mat($r['m'] ?? ''), 'p' => $pts($r['p'] ?? null, 3, 40)];
        }
        foreach ((array)($in['walls'] ?? []) as $w) $out['walls'][] = ['m' => $mat($w['m'] ?? ''), 'p' => $pts($w['p'] ?? null, 2, 2)];
        foreach ((array)($in['links'] ?? []) as $k) {
            $b = is_string($k['b'] ?? null) ? mb_substr(trim($k['b']), 0, 120) : '';
            foreach (['x', 'y', 'r'] as $n) if (!is_numeric($k[$n] ?? null) || abs((float)$k[$n]) > 1000) throw new \InvalidArgumentException('ตำแหน่งอาคารบนผังไม่ถูกต้อง');
            if ($b !== '') $out['links'][$b] = ['b' => $b, 'x' => round((float)$k['x'], 6), 'y' => round((float)$k['y'], 6), 'r' => round((float)$k['r'], 2)];
        }
        $out['links'] = array_values($out['links']);
        if (count($out['links']) > 200) throw new \InvalidArgumentException('หนึ่งผังวางอาคารได้ไม่เกิน 200 อาคาร');
        if (count($out['rooms']) > 400 || count($out['walls']) > 800) throw new \InvalidArgumentException('หนึ่งแปลนมีได้ไม่เกิน 400 ห้อง และ 800 ผนัง');
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** site ของ Omada ที่ใช้ผังร่วมกับ site นี้ */
    public function links(string $console, string $ref): array
    {
        $s = $this->db->prepare('SELECT controller, omada_site, name FROM mgr_floorplan_links WHERE console = ? AND site_ref = ? ORDER BY controller, name');
        $s->execute([$console, $ref]);
        return $s->fetchAll();
    }

    /** @param list<array{controller:string,omada_site:string,name:string}> $links แทนที่ของเดิมทั้งหมด */
    public function setLinks(string $console, string $ref, array $links): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM mgr_floorplan_links WHERE console = ? AND site_ref = ?')->execute([$console, $ref]);
            $s = $this->db->prepare('INSERT INTO mgr_floorplan_links (console, site_ref, controller, omada_site, name) VALUES (?,?,?,?,?)');
            foreach ($links as $l) $s->execute([$console, $ref, $l['controller'], $l['omada_site'], mb_substr($l['name'], 0, 120)]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** MAC ที่วางไว้ในผังของ site อื่นใน console เดียวกัน (Omada site เดียวอาจเชื่อมกับหลายผัง) */
    public function placedElsewhere(string $console, string $ref): array
    {
        $s = $this->db->prepare('SELECT a.mac FROM mgr_floorplan_aps a JOIN mgr_floorplans p ON p.id = a.plan_id WHERE a.console = ? AND p.site_ref <> ?');
        $s->execute([$console, $ref]);
        return $s->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * รวมข้อมูล AP ของ UniFi กับ Omada และจับคู่สัญญาณที่ AP ของ Omada ได้ยินจาก AP ของ UniFi
     * @param array $base จาก Unifi::apLayoutInfo()
     * @param list<array> $extra จาก Omada::apLayoutInfo()
     * @param list<string> $skip MAC ที่ไม่ต้องรวม (วางไว้ในผังอื่นแล้ว)
     * @return array{aps:array,heard:array}
     */
    public static function merge(array $base, array $extra, array $skip = []): array
    {
        $aps = $base['aps'] ?? []; $heard = $base['heard'] ?? []; $own = $base['own'] ?? [];
        foreach ($extra as $x) {
            $aps += array_diff_key($x['aps'] ?? [], array_flip($skip));
            foreach ($x['seen'] ?? [] as $s) {
                $to = $own[$s['bssid']] ?? null;
                if ($to && isset($aps[$s['by']])) $heard[$s['by']][$to][$s['band']] = max($s['signal'], $heard[$s['by']][$to][$s['band']] ?? -200);
            }
        }
        return ['aps' => $aps, 'heard' => $heard];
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

    /**
     * วาง/ย้าย AP (AP หนึ่งตัวอยู่ได้แปลนเดียว)
     * @param array $how place, mount, height_m, azimuth, floor ('' = ค่าอัตโนมัติ / ชั้นเดียวกับแปลน) — ไม่ส่ง key ไหนมา = คงเดิม
     */
    public function place(array $plan, string $mac, float $x, float $y, array $how = []): void
    {
        $set = ['plan_id' => $plan['id'], 'x' => max(0, min(1, $x)), 'y' => max(0, min(1, $y))];
        foreach (['place' => self::PLACE, 'mount' => self::MOUNT] as $k => $ok) if (isset($how[$k])) {
            if (!is_string($how[$k]) || !isset($ok[$how[$k]])) throw new \InvalidArgumentException('วิธีติดตั้งไม่ถูกต้อง');
            $set[$k] = $how[$k];
        }
        foreach (['height_m' => [0, 60, 'ความสูงจากพื้น (เมตร)'], 'azimuth' => [0, 359, 'ทิศที่หัน (องศา)']] as $k => [$min, $max, $label]) if (array_key_exists($k, $how)) {
            $v = trim((string)$how[$k]);
            if ($v !== '' && (!is_numeric($v) || (float)$v < $min || (float)$v > $max)) throw new \InvalidArgumentException("$label ต้องเป็นตัวเลข {$min}–{$max}");
            $set[$k] = $v === '' ? null : (float)$v;
        }
        if (array_key_exists('floor', $how)) {
            $v = trim((string)$how['floor']);
            if ($v !== '' && (filter_var($v, FILTER_VALIDATE_INT) === false || abs((int)$v - $plan['floor']) > 60)) throw new \InvalidArgumentException('ชั้นที่ติดตั้งไม่ถูกต้อง');
            $set['floor'] = $v === '' || (int)$v === $plan['floor'] ? null : (int)$v;
        }
        $cols = array_keys($set);
        $this->db->prepare('INSERT INTO mgr_floorplan_aps (console, mac, ' . implode(', ', $cols) . ') VALUES (?,?' . str_repeat(',?', count($cols)) . ')
            ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn($c) => "$c=VALUES($c)", $cols)))->execute([$plan['console'], self::mac($mac), ...array_values($set)]);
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

    /** ชื่อห้องที่จุดนี้อยู่ (ห้องเล็กสุดที่ครอบจุด) */
    public static function roomAt(array $plan, float $x, float $y): ?array
    {
        $best = null; $min = INF;
        foreach ($plan['layout']['rooms'] as $r) {
            $in = false; $area = 0; $p = $r['p'];
            for ($i = 0, $n = count($p), $j = $n - 1; $i < $n; $j = $i++) {
                [$ax, $ay] = $p[$i]; [$bx, $by] = $p[$j];
                $area += $bx * $ay - $ax * $by;
                if (($ay > $y) !== ($by > $y) && $x < ($bx - $ax) * ($y - $ay) / ($by - $ay) + $ax) $in = !$in;
            }
            if ($in && abs($area) < $min) { $min = abs($area); $best = $r; }
        }
        return $best;
    }

    /** จุดติดตั้งเป็นข้อความ เช่น "733 · ในห้อง · ติดเพดาน สูง 3.2 ม." */
    public static function installText(array $plan, array $p): string
    {
        $r = self::roomAt($plan, $p['x'], $p['y']);
        $place = self::PLACE[$p['place'] ?? ''] ?? '';
        if ($place === '' && $r) $place = $r['k'] === 'corridor' ? self::PLACE['corridor'] : ($r['k'] === 'room' ? self::PLACE['room'] : '');
        $f = $p['floor'] ?? $plan['floor'];
        return implode(' · ', array_filter([$f !== $plan['floor'] ? "ชั้น $f" : '', $r['n'] ?? '', $place, (self::MOUNT[$p['mount'] ?? ''] ?? self::MOUNT['ceiling']) . ' สูง ' . round(self::heightOf($plan, $p), 1) . ' ม.']));
    }

    /** ความสูงของ AP จากพื้นชั้นนั้น — ไม่ระบุ: เพดาน = ต่ำกว่าพื้นชั้นบน 0.4 ม., ผนัง = 2.5 ม. (ตรงกับ floorplan-rf.js) */
    private static function heightOf(array $plan, array $p): float
    {
        return $p['height_m'] ?? (($p['mount'] ?? '') === 'wall' ? min(2.5, $plan['floor_height'] - 0.4) : $plan['floor_height'] - 0.4);
    }

    /**
     * ผังบริเวณที่แต่ละอาคารวางอยู่: ชื่ออาคาร → ['site' => แปลน, x, y (เมตร), r (องศา)] — สูตรเดียวกับ floorplan-site.js
     * อาคารที่วางไว้หลายผังใช้ผังแรก
     */
    private static function siteFrames(array $plans): array
    {
        $out = [];
        foreach ($plans as $s) if ($s['building'] === '' && $s['width_m'] !== null) foreach ($s['layout']['links'] ?? [] as $l) {
            $out[$l['b']] ??= ['site' => $s, 'x' => $l['x'] * $s['width_m'], 'y' => $l['y'] * $s['height_m'], 'r' => deg2rad($l['r'])];
        }
        return $out;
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
        $frames = self::siteFrames($plans);
        $pos = [];
        $noScale = [];
        foreach ($plans as $pl) if ($pl['width_m'] === null) $noScale[] = $pl['name'];
        foreach ($placed as $p) {
            $pl = $byId[$p['plan_id']] ?? null;
            if (!$pl || $pl['width_m'] === null) continue;
            $f = $p['floor'] ?? $pl['floor'];
            $pos[$p['mac']] = ['plan' => $pl, 'floor' => $f, 'x' => $p['x'] * $pl['width_m'], 'y' => $p['y'] * $pl['height_m'], 'z' => $f * $pl['floor_height'] + self::heightOf($pl, $p), 'install' => self::installText($pl, $p)];
            $q = &$pos[$p['mac']];      // ตำแหน่งบนผังบริเวณ ใช้วัดระยะข้ามอาคาร
            $fr = $pl['building'] === '' ? null : ($frames[$pl['building']] ?? null);
            $q['site'] = $fr ? $fr['site']['id'] : ($pl['building'] === '' ? $pl['id'] : null);
            $q['sx'] = $fr ? $fr['x'] + $q['x'] * cos($fr['r']) - $q['y'] * sin($fr['r']) : $q['x'];
            $q['sy'] = $fr ? $fr['y'] + $q['x'] * sin($fr['r']) + $q['y'] * cos($fr['r']) : $q['y'];
            unset($q);
        }
        $name = fn(string $m) => (string)($aps[$m]['name'] ?? $m);
        $rows = [];
        $pairs = [];
        foreach ($pos as $m => $p) {
            $rows[$m] = ['ap' => $name($m), 'mac' => $m, 'plan_id' => $p['plan']['id'], 'plan' => $p['plan']['name'], 'floor' => $p['floor'], 'install' => $p['install'], 'online' => $aps[$m]['online'] ?? null,
                'channels' => array_map(fn($r) => $r['channel'], $aps[$m]['radios'] ?? []), 'nearest' => null, 'nearest_m' => null, 'issues' => []];
        }

        $macs = array_keys($pos);
        for ($i = 0, $n = count($macs); $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
            [$a, $b] = [$macs[$i], $macs[$j]];
            [$p, $q] = [$pos[$a], $pos[$b]];
            $same = $p['floor'] === $q['floor'];   // ชั้นเดียวกันจริง (AP บนแปลนเดียวกันอาจอยู่คนละชั้น)
            if ($p['plan']['id'] !== $q['plan']['id']) {
                if ($p['plan']['building'] === $q['plan']['building']) {
                    if ($p['plan']['building'] === '' || $p['plan']['floor'] === $q['plan']['floor']) continue;   // คนละแปลนในชั้นเดียวกัน (เช่น ปีกซ้าย/ขวา) ไม่รู้ตำแหน่งสัมพัทธ์
                } elseif ($p['site'] === null || $p['site'] !== $q['site']) continue;   // คนละอาคารที่ไม่ได้อยู่บนผังบริเวณเดียวกัน
            }
            $d = round(sqrt(($p['sx'] - $q['sx']) ** 2 + ($p['sy'] - $q['sy']) ** 2 + ($p['z'] - $q['z']) ** 2), 1);
            if ($same) foreach ([[$a, $b], [$b, $a]] as [$s, $t]) if ($rows[$s]['nearest_m'] === null || $d < $rows[$s]['nearest_m']) {
                $rows[$s]['nearest_m'] = $d;
                $rows[$s]['nearest'] = $name($t);
            }

            $sig = [];
            foreach (['2g', '5g'] as $band) {
                $v = array_filter([$heard[$a][$b][$band] ?? null, $heard[$b][$a][$band] ?? null], fn($x) => $x !== null);
                if ($v) $sig[$band] = max($v);
            }
            $issue = [];
            if ($same && $d < $near) $issue['near'] = "ใกล้กันเกินไป ($d ม.)";
            foreach (self::CO as $band => $lim) {
                [$ra, $rb] = [$aps[$a]['radios'][$band] ?? null, $aps[$b]['radios'][$band] ?? null];
                if (!$ra || !$rb || empty($aps[$a]['online']) || empty($aps[$b]['online'])) continue;
                if ($d > ($same ? $lim : $lim / 2)) continue;
                $hit = $band === '2g' ? abs($ra['channel'] - $rb['channel']) < 4 : (bool)array_intersect($ra['block'], $rb['block']);
                if ($hit) $issue["co_$band"] = ($band === '2g' ? '2.4' : '5') . " GHz ช่องทับกัน ({$ra['channel']} กับ {$rb['channel']}) ห่าง $d ม." . ($same ? '' : ' คนละชั้น');
            }
            // แรงกว่าที่เป็นไปได้ในที่โล่ง (ส่ง 20 dBm + เสาอากาศสองฝั่ง 6 dB + เผื่อ 5 dB) = สเกลหรือตำแหน่งบนผังผิด
            foreach ($sig as $band => $v) {
                if ($v > 31 - ($band === '2g' ? 40 : 47) - 20 * log10(max(1, $d))) $issue['check'] = "ได้ยินกันแรงถึง $v dBm ซึ่งแรงเกินระยะ $d ม. — ตรวจสเกลหรือตำแหน่งบนผัง";
            }
            if (!$issue) continue;
            $pairs[] = ['a' => $name($a), 'b' => $name($b), 'a_mac' => $a, 'b_mac' => $b, 'distance_m' => $d, 'same_floor' => $same, 'signal_dbm' => $sig ?: null, 'issues' => $issue];
            foreach ([[$a, $b], [$b, $a]] as [$s, $t]) foreach ($issue as $k => $txt) $rows[$s]['issues'][] = ['type' => $k, 'text' => $name($t) . ': ' . $txt];
        }

        $sum = [];
        foreach ($plans as $pl) {
            $in = array_filter($pos, fn($p) => $p['plan']['id'] === $pl['id'] || $p['site'] === $pl['id']);      // ผังบริเวณนับ AP จากแปลนอาคารด้วย
            if ($pl['building'] === '') $in = array_map(fn($p) => ['x' => $p['sx'], 'y' => $p['sy']] + $p, $in);
            $ds = [];
            foreach (array_keys($in) as $m) {
                $v = $rows[$m]['nearest_m'];
                if ($v === null) continue;
                $ds[] = $v;
                if ($v > $far && $rows[$m]['plan_id'] === $pl['id']) $rows[$m]['issues'][] = ['type' => 'far', 'text' => "AP ใกล้สุดห่าง $v ม. — ระหว่างทางอาจมีจุดอับสัญญาณ"];
            }
            $sum[] = ['plan_id' => $pl['id'], 'plan' => $pl['name'], 'building' => $pl['building'], 'floor' => $pl['floor'],
                'size_m' => $pl['width_m'] === null ? null : "{$pl['width_m']} × {$pl['height_m']}",
                'aps' => count(array_filter($placed, fn($p) => $p['plan_id'] === $pl['id'])),
                'aps_linked' => count(array_filter($in, fn($p) => $p['plan']['id'] !== $pl['id'])),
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
