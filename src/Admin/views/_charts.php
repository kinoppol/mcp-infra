<?php
/**
 * แผนภูมิแบบ HTML/CSS ล้วน (CSP ห้าม script ภายนอก/inline — ไม่ใช้ไลบรารี)
 * สี series ตามลำดับคงที่: --series-1, --series-2 · ข้อความใช้สีข้อความเสมอ
 */
if (!function_exists('chart_nice_max')) {
    function chart_nice_max(float $v): int
    {
        if ($v <= 4) return 4;
        $p = 10 ** floor(log10($v));
        foreach ([1, 2, 2.5, 5, 10] as $m) if ($m * $p >= $v) return (int)ceil($m * $p);
        return (int)ceil($v);
    }

    function chart_thai_date(string $ymd, bool $long = false): string
    {
        static $m = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
        $t = strtotime($ymd);
        return (int)date('j', $t) . ($long ? ' ' . $m[(int)date('n', $t)] : '');
    }

    /**
     * แผนภูมิแท่งแนวตั้ง (ซ้อนได้) — $series = [ชื่อ => [ค่าแต่ละวัน]], $keys = วันที่ (Y-m-d)
     * แท่งล่างสุด = series แรก
     */
    function chart_columns(array $keys, array $series, string $aria): string
    {
        $names = array_keys($series);
        $tot = [];
        foreach ($keys as $i => $_) $tot[$i] = array_sum(array_map(fn($s) => $s[$i] ?? 0, $series));
        $max = chart_nice_max((float)max($tot ?: [0]));
        $o = '<div class="vchart" role="img" aria-label="' . h($aria) . '"><div class="vc-grid">';
        foreach ([1, .5, 0] as $f) $o .= '<span style="bottom:' . ($f * 100) . '%"><em>' . h(number_format($max * $f)) . '</em></span>';
        $o .= '</div><div class="vc-cols">';
        $prevMonth = '';
        foreach ($keys as $i => $d) {
            $tip = chart_thai_date($d, true) . ' — ' . implode(', ', array_map(fn($n) => $n . ' ' . number_format($series[$n][$i] ?? 0), $names));
            $o .= '<div class="vc-col" title="' . h($tip) . '" tabindex="0"><div class="vc-stack" style="height:' . round($tot[$i] / $max * 100, 2) . '%">';
            foreach (array_reverse($names, true) as $k => $n) {
                $v = $series[$n][$i] ?? 0;
                if ($v > 0) $o .= '<i class="s' . ($k + 1) . '" style="flex:' . $v . '"></i>';
            }
            $mon = date('n', strtotime($d));
            $o .= '</div><span class="vc-x">' . h(chart_thai_date($d, $mon !== $prevMonth)) . '</span></div>';
            $prevMonth = $mon;
        }
        return $o . '</div></div>';
    }

    /** คำอธิบายสี (แสดงเสมอเมื่อมี ≥ 2 series) */
    function chart_legend(array $names): string
    {
        $o = '<div class="legend">';
        foreach (array_values($names) as $k => $n) $o .= '<span><i class="s' . ($k + 1) . '"></i>' . h($n) . '</span>';
        return $o . '</div>';
    }

    /** ตารางข้อมูลเดียวกับแผนภูมิ (สำหรับโปรแกรมอ่านหน้าจอ / ดูตัวเลขละเอียด) */
    function chart_table(array $head, array $rows): string
    {
        $o = '<details class="chart-table"><summary>ดูเป็นตาราง</summary><div class="tablewrap"><table><thead><tr>';
        foreach ($head as $i => $c) $o .= '<th' . ($i ? ' class="num"' : '') . '>' . h($c) . '</th>';
        $o .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $o .= '<tr>';
            foreach (array_values($r) as $i => $c) $o .= '<td' . ($i ? ' class="num"' : '') . '>' . h(is_int($c) ? number_format($c) : (string)$c) . '</td>';
            $o .= '</tr>';
        }
        return $o . '</tbody></table></div></details>';
    }
}
