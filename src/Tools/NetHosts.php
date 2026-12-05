<?php
namespace Mcp\Tools;

/** ตัวช่วยเลือกเครื่องจากรายการหลายเครื่อง (pfSense / Omada / UniFi) */
final class NetHosts
{
    /** คืนชื่อเครื่องที่จะใช้: ระบุ $a[$key] หรือถ้ามีเครื่องเดียวใช้เครื่องนั้น */
    public static function pick(array $hosts, array $a, string $key, string $label): string
    {
        if (!$hosts) throw new \RuntimeException("ยังไม่ได้ตั้งค่า $label (หน้า admin › อุปกรณ์เครือข่าย)");
        $h = trim((string)($a[$key] ?? ''));
        if ($h === '') {
            if (count($hosts) === 1) return (string)array_key_first($hosts);
            throw new \InvalidArgumentException("มี $label หลายเครื่อง ต้องระบุ $key: " . implode(', ', array_keys($hosts)));
        }
        if (!isset($hosts[$h])) throw new \InvalidArgumentException("ไม่รู้จัก $key \"$h\" — มี: " . implode(', ', array_keys($hosts)));
        return $h;
    }

    /** ชื่อเครื่องเป้าหมาย: ระบุ = เครื่องนั้น, ไม่ระบุ = ทุกเครื่อง */
    public static function targets(array $hosts, array $a, string $key, string $label): array
    {
        if (trim((string)($a[$key] ?? '')) !== '') return [self::pick($hosts, $a, $key, $label)];
        if (!$hosts) self::pick($hosts, $a, $key, $label);
        return array_keys($hosts);
    }

    /** รันกับทุกเครื่องเป้าหมาย ใส่ชื่อเครื่องในแต่ละแถว เครื่องที่ผิดพลาดแยกไว้ใน errors */
    public static function each(array $targets, string $key, callable $fn): array
    {
        $rows = []; $errors = [];
        foreach ($targets as $h) {
            try { foreach ((array)$fn($h) as $r) $rows[] = [$key => $h] + (array)$r; }
            catch (\Throwable $e) { $errors[$h] = $e->getMessage(); }
        }
        return $errors ? ['items' => $rows, 'errors' => $errors] : $rows;
    }

    /** ค้นข้อความใน array แบบไม่สนตัวพิมพ์ */
    public static function filter(array $rows, string $q): array
    {
        $q = strtolower(trim($q));
        if ($q === '') return $rows;
        $q2 = preg_match('/^[0-9a-f:.\-]+$/', $q) && preg_match('/[:.\-]/', $q) ? preg_replace('/[^a-f0-9]/', '', $q) : '';
        return array_values(array_filter($rows, function ($r) use ($q, $q2) {
            $j = strtolower(json_encode($r, JSON_UNESCAPED_UNICODE));
            // MAC: เทียบแบบไม่สนตัวคั่น (aa:bb / aa-bb / aabb)
            return str_contains($j, $q) || (strlen($q2) >= 6 && str_contains(preg_replace('/[^a-f0-9]/', '', $j), $q2));
        }));
    }

    public static function names(array $hosts): string
    {
        return implode(', ', array_keys($hosts)) ?: '(ยังไม่ได้ตั้งค่า)';
    }
}
