<?php
declare(strict_types=1);

namespace Mcp\Admin;

/**
 * ตัวสร้าง QR code ขนาดเล็ก (byte mode, ระดับแก้ผิด M, version 1–10 ≈ สูงสุด 213 ไบต์) → SVG
 * ใช้แสดง otpauth:// ให้แอป Authenticator สแกน โดยไม่ต้องพึ่งไลบรารีหรือบริการภายนอก
 */
final class Qr
{
    /** version => [EC codewords ต่อ block, [[จำนวน block, data codewords ต่อ block], ...]] (ระดับ M) */
    private const BLOCKS = [
        1 => [10, [[1, 16]]], 2 => [16, [[1, 28]]], 3 => [26, [[1, 44]]], 4 => [18, [[2, 32]]], 5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]], 7 => [18, [[4, 31]]], 8 => [22, [[2, 38], [2, 39]]], 9 => [22, [[3, 36], [2, 37]]],
        10 => [26, [[4, 43], [1, 44]]],
    ];
    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    private int $size;
    /** @var array<int, array<int, bool>> [y][x] */
    private array $m = [];
    /** @var array<int, array<int, bool>> */
    private array $fn = [];

    public static function svg(string $text, int $scale = 5): string
    {
        $q = new self();
        $m = $q->encode($text);
        $n = count($m);
        $pad = 4;
        $path = '';
        foreach ($m as $y => $row) foreach ($row as $x => $dark) if ($dark) $path .= 'M' . ($x + $pad) . ' ' . ($y + $pad) . 'h1v1h-1z';
        $w = $n + 2 * $pad;
        $px = $w * $scale;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $w . '" width="' . $px . '" height="' . $px . '" shape-rendering="crispEdges" role="img" aria-label="QR code">'
            . '<rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
    }

    /** @return array<int, array<int, bool>> */
    public function encode(string $text): array
    {
        $len = strlen($text);
        $ver = 0;
        foreach (self::BLOCKS as $v => [$ec, $groups]) {
            $cap = 0;
            foreach ($groups as [$c, $d]) $cap += $c * $d;
            $need = (4 + ($v <= 9 ? 8 : 16) + 8 * $len + 7) >> 3;
            if ($need <= $cap) { $ver = $v; break; }
        }
        if (!$ver) throw new \InvalidArgumentException('ข้อความยาวเกินกว่าที่ QR (version 10) รองรับ');
        [$ecLen, $groups] = self::BLOCKS[$ver];
        $cap = 0;
        foreach ($groups as [$c, $d]) $cap += $c * $d;

        // ---- บิตข้อมูล
        $bits = '0100' . str_pad(decbin($len), $ver <= 9 ? 8 : 16, '0', STR_PAD_LEFT);
        for ($i = 0; $i < $len; $i++) $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
        $bits .= str_repeat('0', min(4, $cap * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $data = array_map('bindec', str_split($bits, 8));
        for ($p = 0; count($data) < $cap; $p ^= 1) $data[] = $p ? 0x11 : 0xEC;

        // ---- แบ่ง block + Reed-Solomon แล้วสลับ (interleave)
        $blocks = []; $ecs = []; $off = 0;
        $gen = self::rsGenerator($ecLen);
        foreach ($groups as [$c, $d]) for ($b = 0; $b < $c; $b++) {
            $blk = array_slice($data, $off, $d); $off += $d;
            $blocks[] = $blk; $ecs[] = self::rsRemainder($blk, $gen);
        }
        $final = [];
        $maxD = max(array_map('count', $blocks));
        for ($i = 0; $i < $maxD; $i++) foreach ($blocks as $blk) if ($i < count($blk)) $final[] = $blk[$i];
        for ($i = 0; $i < $ecLen; $i++) foreach ($ecs as $e) $final[] = $e[$i];

        // ---- วาดโครงและวางข้อมูล
        $this->size = 17 + 4 * $ver;
        $this->m = $this->fn = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->functionPatterns($ver);
        $this->placeData($final);

        $best = null; $bestScore = PHP_INT_MAX; $base = $this->m;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->m = $base;
            $this->applyMask($mask);
            $this->drawFormat($mask);
            $s = $this->penalty();
            if ($s < $bestScore) { $bestScore = $s; $best = $this->m; }
        }
        return $best;
    }

    // ------------------------------------------------------------ patterns
    private function set(int $x, int $y, bool $dark): void
    {
        $this->m[$y][$x] = $dark;
        $this->fn[$y][$x] = true;
    }

    private function functionPatterns(int $ver): void
    {
        $n = $this->size;
        for ($i = 0; $i < $n; $i++) { $this->set(6, $i, $i % 2 === 0); $this->set($i, 6, $i % 2 === 0); }
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx; $y = $cy + $dy;
                if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) continue;
                $d = max(abs($dx), abs($dy));
                $this->set($x, $y, $d !== 2 && $d !== 4);
            }
        }
        $al = self::ALIGN[$ver]; $k = count($al);
        for ($i = 0; $i < $k; $i++) for ($j = 0; $j < $k; $j++) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $k - 1) || ($i === $k - 1 && $j === 0)) continue;
            for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $this->set($al[$i] + $dx, $al[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
        }
        $this->drawFormat(0);   // จองตำแหน่ง (เขียนทับภายหลัง)
        if ($ver >= 7) {
            $rem = $ver;
            for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            $bits = ($ver << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = $n - 11 + $i % 3; $b = intdiv($i, 3);
                $this->set($a, $b, $bit); $this->set($b, $a, $bit);
            }
        }
    }

    private function drawFormat(int $mask): void
    {
        $n = $this->size;
        $data = (0 << 3) | $mask;   // ระดับ M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $g = fn(int $i) => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) $this->set(8, $i, $g($i));
        $this->set(8, 7, $g(6)); $this->set(8, 8, $g(7)); $this->set(7, 8, $g(8));
        for ($i = 9; $i < 15; $i++) $this->set(14 - $i, 8, $g($i));
        for ($i = 0; $i < 8; $i++) $this->set($n - 1 - $i, 8, $g($i));
        for ($i = 8; $i < 15; $i++) $this->set(8, $n - 15 + $i, $g($i));
        $this->set(8, $n - 8, true);   // dark module
    }

    private function placeData(array $bytes): void
    {
        $n = $this->size; $i = 0; $total = count($bytes) * 8;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right = 5;
            for ($v = 0; $v < $n; $v++) for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                $y = (($right + 1) & 2) === 0 ? $n - 1 - $v : $v;
                if (!$this->fn[$y][$x] && $i < $total) {
                    $this->m[$y][$x] = (($bytes[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                    $i++;
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        $n = $this->size;
        for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
            if ($this->fn[$y][$x]) continue;
            $inv = match ($mask) {
                0 => ($x + $y) % 2 === 0,
                1 => $y % 2 === 0,
                2 => $x % 3 === 0,
                3 => ($x + $y) % 3 === 0,
                4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                default => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
            };
            if ($inv) $this->m[$y][$x] = !$this->m[$y][$x];
        }
    }

    private function penalty(): int
    {
        $n = $this->size; $m = $this->m; $s = 0; $dark = 0;
        $lines = [];
        for ($i = 0; $i < $n; $i++) {
            $row = ''; $col = '';
            for ($j = 0; $j < $n; $j++) { $row .= $m[$i][$j] ? '1' : '0'; $col .= $m[$j][$i] ? '1' : '0'; }
            $lines[] = $row; $lines[] = $col;
            $dark += substr_count($row, '1');
        }
        foreach ($lines as $l) {
            if (preg_match_all('/0{5,}|1{5,}/', $l, $mm)) foreach ($mm[0] as $run) $s += strlen($run) - 2;
            $s += 40 * (preg_match_all('/(?=10111010000|00001011101)/', $l));
        }
        for ($y = 0; $y < $n - 1; $y++) for ($x = 0; $x < $n - 1; $x++) {
            $c = $m[$y][$x];
            if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) $s += 3;
        }
        $s += 10 * intdiv((int)abs($dark * 100 / ($n * $n) - 50), 5);
        return $s;
    }

    // ---------------------------------------------------------- Reed-Solomon
    private static function gfMul(int $a, int $b): int
    {
        $r = 0;
        for ($i = 7; $i >= 0; $i--) {
            $r = ($r << 1) ^ (($r >> 7) * 0x11D);
            if (($b >> $i) & 1) $r ^= $a;
        }
        return $r & 0xFF;
    }

    private static function rsGenerator(int $deg): array
    {
        $r = array_fill(0, $deg, 0); $r[$deg - 1] = 1; $root = 1;
        for ($i = 0; $i < $deg; $i++) {
            for ($j = 0; $j < $deg; $j++) {
                $r[$j] = self::gfMul($r[$j], $root);
                if ($j + 1 < $deg) $r[$j] ^= $r[$j + 1];
            }
            $root = self::gfMul($root, 0x02);
        }
        return $r;
    }

    private static function rsRemainder(array $data, array $gen): array
    {
        $r = array_fill(0, count($gen), 0);
        foreach ($data as $b) {
            $f = $b ^ array_shift($r);
            $r[] = 0;
            foreach ($gen as $i => $g) $r[$i] ^= self::gfMul($g, $f);
        }
        return $r;
    }
}
