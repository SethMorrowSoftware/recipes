<?php
// public_html/src/lib/qty.php
// Free-form quantity handling. Recipe amounts are stored as text ("1/2",
// "1 1/2", "a pinch", "2-3") rather than a single DECIMAL, so the parser here
// is what lets the app still scale them for serving-size and shopping-list
// math. Anything non-numeric ("a pinch", "to taste") is passed through
// unchanged when scaled.

declare(strict_types=1);

/** Max stored length for a quantity string (matches the VARCHAR(32) columns). */
const QTY_MAX_LEN = 32;

/** Unicode vulgar fractions → decimal value. */
const QTY_UNICODE_FRACTIONS = [
    '¼' => 0.25, '½' => 0.5,  '¾' => 0.75,
    '⅓' => 1/3,  '⅔' => 2/3,
    '⅕' => 0.2,  '⅖' => 0.4,  '⅗' => 0.6, '⅘' => 0.8,
    '⅙' => 1/6,  '⅚' => 5/6,
    '⅛' => 0.125,'⅜' => 0.375,'⅝' => 0.625,'⅞' => 0.875,
];

/**
 * Parse a single numeric token — decimal, ASCII fraction ("3/4"), mixed number
 * ("1 1/2"), or a unicode vulgar fraction ("½", "1½") — into a float.
 * Returns null if the token has no leading numeric value.
 */
function qty_token_to_float(string $token): ?float {
    $t = trim($token);
    if ($t === '') return null;

    // Expand a trailing/leading unicode fraction into " a/b" form, e.g.
    // "1½" -> "1 1/2", "½" -> "0 1/2".
    foreach (QTY_UNICODE_FRACTIONS as $glyph => $val) {
        if (str_contains($t, $glyph)) {
            $whole = trim(str_replace($glyph, '', $t));
            $base  = ($whole === '' || !is_numeric($whole)) ? 0.0 : (float)$whole;
            return $base + $val;
        }
    }

    // Mixed number: "1 1/2"
    if (preg_match('#^(\d+)\s+(\d+)\s*/\s*(\d+)$#', $t, $m)) {
        $den = (float)$m[3];
        if ($den == 0.0) return (float)$m[1];
        return (float)$m[1] + (float)$m[2] / $den;
    }
    // Plain fraction: "3/4"
    if (preg_match('#^(\d+)\s*/\s*(\d+)$#', $t, $m)) {
        $den = (float)$m[2];
        if ($den == 0.0) return null;
        return (float)$m[1] / $den;
    }
    // Decimal / integer, possibly with a leading number of some other text.
    if (preg_match('#^-?\d*\.?\d+#', $t, $m) && $m[0] !== '' && is_numeric($m[0])) {
        return (float)$m[0];
    }
    return null;
}

/**
 * Format a float as a compact quantity string: trims trailing zeros, and
 * renders a handful of common fractions as vulgar glyphs for readability.
 */
function qty_format_float(float $n): string {
    if (!is_finite($n)) return '';
    // Round to 3 decimals to avoid 0.4999999 artifacts, then trim.
    $rounded = round($n, 3);
    $whole = (int)floor($rounded + 1e-9);
    $frac  = $rounded - $whole;

    // NB: list of [value, glyph] pairs, NOT a map — PHP casts float array
    // keys to int, which would collapse them all to 0.
    $glyphs = [
        [0.25, '¼'], [0.5, '½'], [0.75, '¾'],
        [1/3, '⅓'], [2/3, '⅔'],
        [0.125, '⅛'], [0.375, '⅜'], [0.625, '⅝'], [0.875, '⅞'],
    ];
    foreach ($glyphs as [$val, $glyph]) {
        if (abs($frac - $val) < 0.02) {
            return ($whole > 0 ? (string)$whole : '') . $glyph;
        }
    }
    $s = number_format($rounded, 3, '.', '');
    if (str_contains($s, '.')) $s = rtrim(rtrim($s, '0'), '.');
    return $s === '' ? '0' : $s;
}

/**
 * Trim a stored quantity for display: turns legacy DECIMAL values like
 * "2.000" / "0.500" into "2" / "0.5", leaves free-form text untouched.
 */
function qty_display(?string $qty): string {
    if ($qty === null) return '';
    $q = trim($qty);
    if ($q === '') return '';
    // Only reformat pure decimals; leave "1/2", "a pinch", "2-3" alone.
    if (preg_match('#^-?\d+\.\d+$#', $q)) {
        return qty_format_float((float)$q);
    }
    return $q;
}

/**
 * Scale a quantity string by a factor. Numeric quantities (incl. fractions,
 * mixed numbers, unicode fractions and simple "2-3" ranges) are multiplied;
 * anything non-numeric ("a pinch", "to taste") is returned unchanged so we
 * never fabricate a bogus number. Returns null for null input.
 */
function qty_scale(?string $qty, float $scale): ?string {
    if ($qty === null) return null;
    $q = trim($qty);
    if ($q === '') return null;
    if ($scale <= 0) $scale = 1.0;

    // Range "2-3" / "2–3": scale both ends.
    if (preg_match('#^(.+?)\s*[-–]\s*(.+)$#', $q, $m)) {
        $lo = qty_token_to_float($m[1]);
        $hi = qty_token_to_float($m[2]);
        if ($lo !== null && $hi !== null) {
            return qty_format_float($lo * $scale) . '–' . qty_format_float($hi * $scale);
        }
    }

    $val = qty_token_to_float($q);
    if ($val === null) {
        return $q; // non-numeric, pass through
    }
    // Only treat as fully numeric if the string is "just a number" (digits,
    // spaces, dot, slash, unicode fraction). Otherwise (e.g. "1 clove") keep
    // the original to avoid dropping trailing words.
    $stripped = str_replace(array_keys(QTY_UNICODE_FRACTIONS), '', $q);
    if (preg_match('#^[0-9\s./]*$#', $stripped)) {
        return qty_format_float($val * $scale);
    }
    return $q;
}

/**
 * Add two quantity strings. If both are purely numeric (incl. fractions),
 * returns their formatted sum; otherwise keeps whichever side has a value so
 * we never invent a bogus number (e.g. "a pinch" + "a pinch" → "a pinch").
 */
function qty_add(?string $a, ?string $b): ?string {
    $a = ($a === null || trim($a) === '') ? null : trim($a);
    $b = ($b === null || trim($b) === '') ? null : trim($b);
    if ($a === null) return $b;
    if ($b === null) return $a;

    $isNumeric = static function (string $q): bool {
        $stripped = str_replace(array_keys(QTY_UNICODE_FRACTIONS), '', $q);
        return qty_token_to_float($q) !== null && preg_match('#^[0-9\s./]*$#', $stripped) === 1;
    };
    if ($isNumeric($a) && $isNumeric($b)) {
        return qty_format_float((float)qty_token_to_float($a) + (float)qty_token_to_float($b));
    }
    // Mixed/non-numeric: keep the existing amount rather than guessing.
    return $a;
}

/**
 * Sanitize a user/AI supplied quantity for storage: trims, collapses inner
 * whitespace, caps to QTY_MAX_LEN. Empty → null.
 */
function qty_clean($qty): ?string {
    if ($qty === null) return null;
    $q = trim((string)$qty);
    if ($q === '') return null;
    $q = preg_replace('/\s+/u', ' ', $q) ?? $q;
    return mb_substr($q, 0, QTY_MAX_LEN);
}
