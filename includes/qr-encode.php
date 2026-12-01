<?php
declare(strict_types=1);

/**
 * A small QR code maker that runs entirely on our own server (Phase B, 12/01).
 * Before this, ticket QR images and the admin two-factor setup QR were drawn by api.qrserver.com, so that outside
 * service saw every ticket code and every admin's 2FA secret. Nothing leaves the server now.
 *
 * Byte mode, error correction level M (about 15% of the code can be damaged and it still scans), versions 1-10
 * (up to 213 bytes: a ticket code is 13, a 2FA setup link about 100). All 8 masks are tried and the one with the
 * lowest standard penalty is kept, as the QR specification describes.
 */

/** [total codewords, EC codewords per block, [data codewords of each block]] for level M, versions 1-10 */
const QR_M_BLOCKS = [
    1 => [26, 10, [16]],
    2 => [44, 16, [28]],
    3 => [70, 26, [44]],
    4 => [100, 18, [32, 32]],
    5 => [134, 24, [43, 43]],
    6 => [172, 16, [27, 27, 27, 27]],
    7 => [196, 18, [31, 31, 31, 31]],
    8 => [242, 22, [38, 38, 39, 39]],
    9 => [292, 22, [36, 36, 36, 37, 37]],
    10 => [346, 26, [43, 43, 43, 43, 44]],
];
const QR_ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

/**
 * The module grid for $text: a list of rows, each a list of booleans (true = dark). No quiet zone. $onlyMask is for tests.
 * @return list<list<bool>>
 * @throws InvalidArgumentException when the text is longer than version 10 can hold
 */
function qr_matrix(string $text, ?int $onlyMask = null): array
{
    $len = strlen($text);
    $version = 0;
    foreach (QR_M_BLOCKS as $v => [, , $blocks]) {
        if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= 8 * array_sum($blocks)) { $version = $v; break; }
    }
    if ($version === 0) {
        throw new InvalidArgumentException('Text too long for a QR code here (' . $len . ' bytes).');
    }
    [, $ecLen, $blocks] = QR_M_BLOCKS[$version];
    $capBits = 8 * array_sum($blocks);

    // data bits: mode 0100, length, bytes, terminator, pad to a byte, then 0xEC 0x11 filler
    $bits = '0100' . str_pad(decbin($len), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
    for ($i = 0; $i < $len; $i++) { $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT); }
    $bits .= str_repeat('0', min(4, $capBits - strlen($bits)));
    $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
    $data = array_map('bindec', str_split($bits, 8));
    for ($pad = 0xEC; count($data) < $capBits / 8; $pad ^= 0xEC ^ 0x11) { $data[] = $pad; }

    // split into blocks, add Reed-Solomon error correction to each, interleave
    $divisor = qr_rs_divisor($ecLen);
    $dataBlocks = []; $ecBlocks = []; $k = 0;
    foreach ($blocks as $n) {
        $chunk = array_slice($data, $k, $n); $k += $n;
        $dataBlocks[] = $chunk;
        $ecBlocks[] = qr_rs_remainder($chunk, $divisor);
    }
    $codewords = [];
    for ($i = 0, $max = max($blocks); $i < $max; $i++) {
        foreach ($dataBlocks as $b) { if (isset($b[$i])) { $codewords[] = $b[$i]; } }
    }
    for ($i = 0; $i < $ecLen; $i++) {
        foreach ($ecBlocks as $b) { $codewords[] = $b[$i]; }
    }

    // try every mask, keep the one with the lowest penalty
    $best = null; $bestScore = PHP_INT_MAX;
    for ($mask = $onlyMask ?? 0; $mask < ($onlyMask === null ? 8 : $onlyMask + 1); $mask++) {
        $m = qr_build($version, $codewords, $mask);
        $score = qr_penalty($m);
        if ($score < $bestScore) { $best = $m; $bestScore = $score; }
    }
    return $best;
}

function qr_gf_mul(int $x, int $y): int
{
    $z = 0;
    for ($i = 7; $i >= 0; $i--) {
        $z = ($z << 1) ^ (($z >> 7) * 0x11D);
        $z ^= (($y >> $i) & 1) * $x;
    }
    return $z & 0xFF;
}

/** @return list<int> */
function qr_rs_divisor(int $degree): array
{
    $r = array_fill(0, $degree, 0);
    $r[$degree - 1] = 1;
    $root = 1;
    for ($i = 0; $i < $degree; $i++) {
        for ($j = 0; $j < $degree; $j++) {
            $r[$j] = qr_gf_mul($r[$j], $root);
            if ($j + 1 < $degree) { $r[$j] ^= $r[$j + 1]; }
        }
        $root = qr_gf_mul($root, 0x02);
    }
    return $r;
}

/** @return list<int> */
function qr_rs_remainder(array $data, array $divisor): array
{
    $r = array_fill(0, count($divisor), 0);
    foreach ($data as $b) {
        $factor = $b ^ array_shift($r);
        $r[] = 0;
        foreach ($divisor as $i => $d) { $r[$i] ^= qr_gf_mul($d, $factor); }
    }
    return $r;
}

/** One complete symbol with the given mask. @return list<list<bool>> */
function qr_build(int $version, array $codewords, int $mask): array
{
    $size = 17 + 4 * $version;
    $mod = array_fill(0, $size, array_fill(0, $size, false));
    $fn = array_fill(0, $size, array_fill(0, $size, false));
    $set = function (int $x, int $y, bool $dark) use (&$mod, &$fn): void { $mod[$y][$x] = $dark; $fn[$y][$x] = true; };

    for ($i = 0; $i < $size; $i++) { $set(6, $i, $i % 2 === 0); $set($i, 6, $i % 2 === 0); }      // timing
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {                            // finders + separators
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx; $y = $cy + $dy;
                if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) { continue; }
                $d = max(abs($dx), abs($dy));
                $set($x, $y, $d !== 2 && $d !== 4);
            }
        }
    }
    $pos = QR_ALIGN[$version]; $n = count($pos);                                                   // alignment
    for ($i = 0; $i < $n; $i++) {
        for ($j = 0; $j < $n; $j++) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) { continue; }
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) { $set($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1); }
            }
        }
    }
    // format bits (level M = 00, then the mask), BCH-protected
    $f = $mask; $rem = $f;
    for ($i = 0; $i < 10; $i++) { $rem = ($rem << 1) ^ (($rem >> 9) * 0x537); }
    $fb = (($f << 10) | $rem) ^ 0x5412;
    $bit = fn (int $v, int $i): bool => (($v >> $i) & 1) === 1;
    for ($i = 0; $i <= 5; $i++) { $set(8, $i, $bit($fb, $i)); }
    $set(8, 7, $bit($fb, 6)); $set(8, 8, $bit($fb, 7)); $set(7, 8, $bit($fb, 8));
    for ($i = 9; $i < 15; $i++) { $set(14 - $i, 8, $bit($fb, $i)); }
    for ($i = 0; $i < 8; $i++) { $set($size - 1 - $i, 8, $bit($fb, $i)); }
    for ($i = 8; $i < 15; $i++) { $set(8, $size - 15 + $i, $bit($fb, $i)); }
    $set(8, $size - 8, true);
    if ($version >= 7) {                                                                            // version bits
        $rem = $version;
        for ($i = 0; $i < 12; $i++) { $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25); }
        $vb = ($version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $a = $size - 11 + $i % 3; $b = intdiv($i, 3);
            $set($a, $b, $bit($vb, $i)); $set($b, $a, $bit($vb, $i));
        }
    }

    // data, in the zigzag order, masked
    $total = count($codewords) * 8; $i = 0;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) { $right = 5; }
        for ($vert = 0; $vert < $size; $vert++) {
            for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                $y = (($right + 1) & 2) === 0 ? $size - 1 - $vert : $vert;
                if ($fn[$y][$x]) { continue; }
                $dark = $i < $total && (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                $i++;
                $flip = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    default => ((($x + $y) % 2) + ($x * $y) % 3) % 2 === 0,
                };
                $mod[$y][$x] = $dark !== $flip;
            }
        }
    }
    return $mod;
}

/** The standard mask penalty (runs, 2x2 blocks, finder-like patterns, dark balance). Lower is better. */
function qr_penalty(array $m): int
{
    $size = count($m); $score = 0; $dark = 0;
    $lines = [];
    for ($i = 0; $i < $size; $i++) {
        $row = ''; $col = '';
        for ($j = 0; $j < $size; $j++) { $row .= $m[$i][$j] ? '1' : '0'; $col .= $m[$j][$i] ? '1' : '0'; }
        $lines[] = $row; $lines[] = $col;
        $dark += substr_count($row, '1');
    }
    foreach ($lines as $line) {
        if (preg_match_all('/0{5,}|1{5,}/', $line, $runs)) {
            foreach ($runs[0] as $r) { $score += 3 + strlen($r) - 5; }
        }
        $score += 40 * (preg_match_all('/(?=10111010000|00001011101)/', $line));
    }
    for ($y = 0; $y < $size - 1; $y++) {
        for ($x = 0; $x < $size - 1; $x++) {
            $c = $m[$y][$x];
            if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) { $score += 3; }
        }
    }
    $total = $size * $size;
    $score += 10 * intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 10;
    return $score;
}

/** PNG bytes (black on white, 4-module quiet zone), at least $px pixels wide. Needs GD. */
function qr_png(string $text, int $px = 220): string
{
    $m = qr_matrix($text);
    $mods = count($m) + 8;
    $scale = max(1, intdiv($px + $mods - 1, $mods));
    $img = imagecreate($mods * $scale, $mods * $scale);
    $white = imagecolorallocate($img, 255, 255, 255);
    $black = imagecolorallocate($img, 0, 0, 0);
    imagefill($img, 0, 0, $white);
    foreach ($m as $y => $row) {
        foreach ($row as $x => $on) {
            if ($on) { imagefilledrectangle($img, ($x + 4) * $scale, ($y + 4) * $scale, ($x + 5) * $scale - 1, ($y + 5) * $scale - 1, $black); }
        }
    }
    ob_start();
    imagepng($img);
    imagedestroy($img);
    return (string) ob_get_clean();
}

/** Inline SVG markup (black on white, 4-module quiet zone), scaled to $px. Safe to echo: contains no input text. */
function qr_svg(string $text, int $px = 220, string $label = 'QR code'): string
{
    $m = qr_matrix($text);
    $n = count($m) + 8;
    $d = '';
    foreach ($m as $y => $row) {
        foreach ($row as $x => $on) { if ($on) { $d .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z'; } }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n . ' ' . $n . '" width="' . $px . '" height="' . $px
        . '" shape-rendering="crispEdges" role="img" aria-label="' . htmlspecialchars($label) . '"><rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $d . '"/></svg>';
}
