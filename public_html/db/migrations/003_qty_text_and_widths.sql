-- public_html/db/migrations/003_qty_text_and_widths.sql
-- Store ingredient / pantry / shopping quantities as free-form text instead of
-- DECIMAL(10,3). Real recipe amounts are things like "1/2", "1 1/2", "a pinch"
-- and "2-3" — forcing them through a DECIMAL column truncated fractions to 0
-- (or, under strict sql_mode, 500'd the whole save). Scaling math now lives in
-- src/lib/qty.php, which parses the numeric part when it needs to.
--
-- Also widens shopping_items.source_label so a long recipe title (up to 160
-- chars) can be copied into it without a "Data too long" error.
--
-- Safe to re-run: MODIFY is idempotent, and the trailing-zero cleanup only
-- touches values that still contain a dot.

SET NAMES utf8mb4;

ALTER TABLE ingredients     MODIFY qty VARCHAR(32) NULL;
ALTER TABLE pantry_items    MODIFY qty VARCHAR(32) NULL;
ALTER TABLE shopping_items  MODIFY qty VARCHAR(32) NULL;

ALTER TABLE shopping_items  MODIFY source_label VARCHAR(191) NOT NULL DEFAULT '';

-- Tidy legacy DECIMAL text ("200.000" -> "200", "0.500" -> "0.5") left behind
-- by the column-type change so the UI doesn't show trailing zeros.
UPDATE ingredients    SET qty = TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM qty)) WHERE qty LIKE '%.%';
UPDATE pantry_items   SET qty = TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM qty)) WHERE qty LIKE '%.%';
UPDATE shopping_items SET qty = TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM qty)) WHERE qty LIKE '%.%';
