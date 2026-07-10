// public_html/assets/js/qty.js
// Client-side mirror of src/lib/qty.php. Recipe quantities are free-form text
// ("1/2", "1 1/2", "a pinch", "2-3"), so scaling for the servings slider needs
// to parse the numeric part the same way the server does.

const UNICODE_FRACTIONS = {
  '¼': 0.25, '½': 0.5, '¾': 0.75,
  '⅓': 1 / 3, '⅔': 2 / 3,
  '⅕': 0.2, '⅖': 0.4, '⅗': 0.6, '⅘': 0.8,
  '⅙': 1 / 6, '⅚': 5 / 6,
  '⅛': 0.125, '⅜': 0.375, '⅝': 0.625, '⅞': 0.875,
};

const GLYPHS = [
  [0.25, '¼'], [0.5, '½'], [0.75, '¾'],
  [1 / 3, '⅓'], [2 / 3, '⅔'],
  [0.125, '⅛'], [0.375, '⅜'], [0.625, '⅝'], [0.875, '⅞'],
];

/** Parse one numeric token (decimal, fraction, mixed number, unicode fraction). */
export function qtyToNumber(str) {
  if (str === null || str === undefined) return null;
  const t = String(str).trim();
  if (t === '') return null;

  for (const [glyph, val] of Object.entries(UNICODE_FRACTIONS)) {
    if (t.includes(glyph)) {
      const whole = t.replace(glyph, '').trim();
      const base = (whole === '' || Number.isNaN(Number(whole))) ? 0 : Number(whole);
      return base + val;
    }
  }
  let m;
  if ((m = t.match(/^(\d+)\s+(\d+)\s*\/\s*(\d+)$/))) {
    const den = Number(m[3]);
    return den ? Number(m[1]) + Number(m[2]) / den : Number(m[1]);
  }
  if ((m = t.match(/^(\d+)\s*\/\s*(\d+)$/))) {
    const den = Number(m[2]);
    return den ? Number(m[1]) / den : null;
  }
  if ((m = t.match(/^-?\d*\.?\d+/)) && !Number.isNaN(Number(m[0]))) {
    return Number(m[0]);
  }
  return null;
}

/** Is the whole string "just a number" (so it's safe to multiply)? */
export function isPureNumeric(str) {
  const t = String(str == null ? '' : str).trim();
  if (qtyToNumber(t) === null) return false;
  let stripped = t;
  for (const glyph of Object.keys(UNICODE_FRACTIONS)) stripped = stripped.split(glyph).join('');
  return /^[0-9\s./]*$/.test(stripped);
}

/** Format a number compactly, using vulgar-fraction glyphs where they fit. */
export function formatNumber(n) {
  if (!Number.isFinite(n)) return '';
  const rounded = Math.round(n * 1000) / 1000;
  const whole = Math.floor(rounded + 1e-9);
  const frac = rounded - whole;
  for (const [val, glyph] of GLYPHS) {
    if (Math.abs(frac - val) < 0.02) return (whole > 0 ? String(whole) : '') + glyph;
  }
  let s = rounded.toFixed(3);
  if (s.includes('.')) s = s.replace(/0+$/, '').replace(/\.$/, '');
  return s === '' ? '0' : s;
}

/** Clean a stored quantity for display (trims "2.000" → "2"). */
export function qtyDisplay(str) {
  if (str === null || str === undefined) return '';
  const q = String(str).trim();
  if (/^-?\d+\.\d+$/.test(q)) return formatNumber(Number(q));
  return q;
}
