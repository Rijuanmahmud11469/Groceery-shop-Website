<?php
/**
 * Rayan's Grocery — Phase 8 barcode support.
 *
 * Produces machine-readable barcodes as inline SVG (no external library, works offline):
 *   - EAN-13 (and UPC-A, printed as EAN-13 with a leading 0) for numeric retail barcodes,
 *   - EAN-8 for short numeric retail barcodes,
 *   - Code 128 (sets B and C) for everything else, such as SKUs like "RICE-001".
 * Check digits are validated for EAN-13 / UPC-A / EAN-8.
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

/** Code 128 bar/space widths for symbol values 0–106 (106 = stop, which has a 7th element). */
const CODE128_PATTERNS = [
 '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
 '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
 '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
 '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
 '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
 '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
 '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
 '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
 '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
 '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
 '114131','311141','411131','211412','211214','211232','2331112',
];
const EAN_L = ['0001101','0011001','0010011','0111101','0100011','0110001','0101111','0111011','0110111','0001011'];
const EAN_G = ['0100111','0110011','0011011','0100001','0011101','0111001','0000101','0010001','0001001','0010111'];
const EAN_R = ['1110010','1100110','1101100','1000010','1011100','1001110','1010000','1000100','1001000','1110100'];
const EAN13_PARITY = ['LLLLLL','LLGLGG','LLGGLG','LLGGGL','LGLLGG','LGGLLG','LGGGLL','LGLGLG','LGLGGL','LGGLGL'];

/** GS1 check digit for the digits that precede it (works for EAN-8, UPC-A, EAN-13). */
function gs1_check_digit(string $body): int {
    $sum = 0; $len = strlen($body);
    for ($i = 0; $i < $len; $i++) {
        $d = (int)$body[$len - 1 - $i];
        $sum += ($i % 2 === 0) ? $d * 3 : $d;
    }
    return (10 - ($sum % 10)) % 10;
}

/** Returns '' if the code can be printed, otherwise a human-readable problem. Empty codes are allowed. */
function barcode_problem(string $code): string {
    if ($code === '') return '';
    if (ctype_digit($code) && in_array(strlen($code), [8, 12, 13], true)) {
        $body = substr($code, 0, -1);
        if ((int)substr($code, -1) !== gs1_check_digit($body)) {
            $kind = ['8' => 'EAN-8', '12' => 'UPC-A', '13' => 'EAN-13'][(string)strlen($code)];
            return "Barcode {$code} looks like {$kind} but its check digit is wrong (expected " . gs1_check_digit($body) . '). Re-scan the product or correct the number.';
        }
        return '';
    }
    if (strlen($code) > 40) return 'Barcode is too long (maximum 40 characters).';
    if (!preg_match('/^[\x20-\x7E]+$/', $code)) return 'Barcode may only contain English letters, digits and standard symbols.';
    return '';
}

/** Printable as some barcode (even if an EAN check digit is wrong, it can still be printed as Code 128). */
function barcode_printable(string $code): bool {
    return $code !== '' && strlen($code) <= 40 && (bool)preg_match('/^[\x20-\x7E]+$/', $code);
}

/** EAN/UPC only when the check digit is valid; any other printable value is encoded as Code 128. */
function barcode_symbology(string $code): string {
    $validGs1 = ctype_digit($code) && in_array(strlen($code), [8, 12, 13], true)
        && (int)substr($code, -1) === gs1_check_digit(substr($code, 0, -1));
    if ($validGs1 && strlen($code) === 13) return 'EAN-13';
    if ($validGs1 && strlen($code) === 12) return 'UPC-A';
    if ($validGs1 && strlen($code) === 8) return 'EAN-8';
    return 'Code 128';
}

/** Module string ('1' = bar, '0' = space) without quiet zones. */
function ean13_modules(string $code13): string {
    $first = (int)$code13[0];
    $m = '101';
    for ($i = 1; $i <= 6; $i++) {
        $d = (int)$code13[$i];
        $m .= EAN13_PARITY[$first][$i - 1] === 'L' ? EAN_L[$d] : EAN_G[$d];
    }
    $m .= '01010';
    for ($i = 7; $i <= 12; $i++) $m .= EAN_R[(int)$code13[$i]];
    return $m . '101';
}
function ean8_modules(string $code8): string {
    $m = '101';
    for ($i = 0; $i < 4; $i++) $m .= EAN_L[(int)$code8[$i]];
    $m .= '01010';
    for ($i = 4; $i < 8; $i++) $m .= EAN_R[(int)$code8[$i]];
    return $m . '101';
}
function code128_values(string $code): array {
    // Set C (digit pairs) is denser for all-numeric codes of even length; otherwise set B.
    if (ctype_digit($code) && strlen($code) % 2 === 0 && strlen($code) >= 4) {
        $values = [105];
        foreach (str_split($code, 2) as $pair) $values[] = (int)$pair;
    } else {
        $values = [104];
        foreach (str_split($code) as $ch) $values[] = ord($ch) - 32;
    }
    $sum = $values[0];
    for ($i = 1, $n = count($values); $i < $n; $i++) $sum += $values[$i] * $i;
    $values[] = $sum % 103;
    $values[] = 106;
    return $values;
}
function code128_modules(string $code): string {
    $m = '';
    foreach (code128_values($code) as $v) {
        $bar = true;
        foreach (str_split(CODE128_PATTERNS[$v]) as $w) { $m .= str_repeat($bar ? '1' : '0', (int)$w); $bar = !$bar; }
    }
    return $m;
}

/** [modules, quietLeft, quietRight, symbology] for a printable code. */
function barcode_modules(string $code): array {
    $sym = barcode_symbology($code);
    if ($sym === 'UPC-A') return [ean13_modules('0' . $code), 11, 7, $sym];
    if ($sym === 'EAN-13') return [ean13_modules($code), 11, 7, $sym];
    if ($sym === 'EAN-8') return [ean8_modules($code), 7, 7, $sym];
    return [code128_modules($code), 10, 10, $sym];
}

/**
 * Inline SVG barcode. Width is set by the surrounding element (the SVG scales to 100% width),
 * height in millimetres. Bars are drawn with crispEdges so thermal printers keep sharp edges.
 */
function barcode_svg(string $code, float $heightMm = 12.0): string {
    if (!barcode_printable($code)) return '';
    [$modules, $ql, $qr] = barcode_modules($code);
    $total = $ql + strlen($modules) + $qr;
    $rects = '';
    $len = strlen($modules);
    for ($i = 0; $i < $len;) {
        if ($modules[$i] === '1') {
            $j = $i; while ($j < $len && $modules[$j] === '1') $j++;
            $rects .= '<rect x="' . ($ql + $i) . '" y="0" width="' . ($j - $i) . '" height="100"/>';
            $i = $j;
        } else $i++;
    }
    return '<svg class="barcode-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' 100" preserveAspectRatio="none"'
         . ' style="height:' . $heightMm . 'mm" shape-rendering="crispEdges" role="img" aria-label="Barcode '
         . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '"><rect width="' . $total . '" height="100" fill="#fff"/><g fill="#000">' . $rects . '</g></svg>';
}

/** In-store EAN-13 (GS1 prefix 2xx is reserved for internal use, so it cannot clash with real products). */
function instore_ean13(int $productId): string {
    $body = '20' . str_pad((string)$productId, 10, '0', STR_PAD_LEFT);
    return $body . gs1_check_digit($body);
}

/** Label stock the shop can print on. Sheet layouts must be checked once against the real label sheet. */
const LABEL_SIZES = [
    'a4-3x8'     => ['label' => 'A4 sheet · 24 labels, 3 × 8 (63.5 × 33.9 mm)', 'w' => 63.5, 'h' => 33.9, 'cols' => 3, 'rows' => 8, 'gap' => 2.5, 'top' => 12.9, 'side' => 7.25, 'sheet' => true],
    'a4-4x10'    => ['label' => 'A4 sheet · 40 labels, 4 × 10 (48.5 × 25.4 mm)', 'w' => 48.5, 'h' => 25.4, 'cols' => 4, 'rows' => 10, 'gap' => 0, 'top' => 21.5, 'side' => 8.0, 'sheet' => true],
    'roll-38x25' => ['label' => 'Thermal label roll · 38 × 25 mm', 'w' => 38, 'h' => 25, 'sheet' => false],
    'roll-50x30' => ['label' => 'Thermal label roll · 50 × 30 mm', 'w' => 50, 'h' => 30, 'sheet' => false],
];
