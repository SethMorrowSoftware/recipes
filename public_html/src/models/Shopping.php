<?php
// public_html/src/models/Shopping.php
// Shopping list data access. Prepared statements only.

declare(strict_types=1);

class Shopping {

    /** @return array<int, array<string,mixed>> */
    public static function listForUser(int $user_id): array {
        $stmt = db()->prepare(
            'SELECT id, name, qty, unit, source_recipe_id, source_label,
                    aisle, checked, position, created_at
               FROM shopping_items
              WHERE user_id = ?
              ORDER BY checked ASC, position ASC, id ASC'
        );
        $stmt->execute([$user_id]);
        return $stmt->fetchAll();
    }

    public static function findById(int $user_id, int $id): ?array {
        $stmt = db()->prepare(
            'SELECT id, name, qty, unit, source_recipe_id, source_label,
                    aisle, checked, position, created_at
               FROM shopping_items
              WHERE id = ? AND user_id = ?
              LIMIT 1'
        );
        $stmt->execute([$id, $user_id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Add a manual or pantry-sourced item. Dedupes by normalized name + same
     * source label so that "from Carbonara" and "manual" don't collide.
     */
    public static function add(int $user_id, array $patch): array {
        $name = trim((string)($patch['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('name_required');
        if (mb_strlen($name) > 128) throw new InvalidArgumentException('name_too_long');

        $sourceLabel = mb_substr(trim((string)($patch['source_label'] ?? $patch['source'] ?? 'manual')), 0, 191);
        $aisle = self::normalizeAisle($patch['aisle'] ?? null);
        $qty   = qty_clean($patch['qty'] ?? null);
        $unit  = mb_substr((string)($patch['unit'] ?? ''), 0, 16);
        $sourceRecipeId = isset($patch['source_recipe_id']) && $patch['source_recipe_id'] !== ''
            ? (int)$patch['source_recipe_id'] : null;

        // Dedupe by normalized name + identical source label
        $key = pantry_normalize($name);
        $existing = self::findByKeyAndSource($user_id, $key, $sourceLabel);
        if ($existing) return $existing;

        $position = self::nextPosition($user_id);

        $stmt = db()->prepare(
            'INSERT INTO shopping_items
                (user_id, name, qty, unit, source_recipe_id, source_label,
                 aisle, checked, position, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, NOW())'
        );
        $stmt->execute([$user_id, $name, $qty, $unit, $sourceRecipeId, $sourceLabel, $aisle, $position]);
        return self::findById($user_id, (int)db()->lastInsertId());
    }

    public static function update(int $user_id, int $id, array $patch): ?array {
        $existing = self::findById($user_id, $id);
        if (!$existing) return null;

        $fields = [];
        $params = [];
        if (array_key_exists('checked', $patch)) {
            $fields[] = 'checked = ?';
            $params[] = $patch['checked'] ? 1 : 0;
        }
        if (array_key_exists('qty', $patch)) {
            $fields[] = 'qty = ?';
            $params[] = qty_clean($patch['qty']);
        }
        if (array_key_exists('unit', $patch)) {
            $fields[] = 'unit = ?';
            $params[] = mb_substr((string)$patch['unit'], 0, 16);
        }
        if (array_key_exists('name', $patch) && trim((string)$patch['name']) !== '') {
            $fields[] = 'name = ?';
            $params[] = mb_substr(trim((string)$patch['name']), 0, 128);
        }
        if (!$fields) return $existing;

        $params[] = $id;
        $params[] = $user_id;
        $sql = 'UPDATE shopping_items SET ' . implode(', ', $fields) . ' WHERE id = ? AND user_id = ?';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return self::findById($user_id, $id);
    }

    public static function delete(int $user_id, int $id): bool {
        $stmt = db()->prepare('DELETE FROM shopping_items WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $user_id]);
        return $stmt->rowCount() > 0;
    }

    public static function clearAll(int $user_id): int {
        $stmt = db()->prepare('DELETE FROM shopping_items WHERE user_id = ?');
        $stmt->execute([$user_id]);
        return $stmt->rowCount();
    }

    /**
     * Add every ingredient of $recipe_id to the user's shopping list, scaled.
     * Dedupes per (normalized name, source label = recipe title). When an
     * ingredient is already on the list from the same recipe, its quantity is
     * updated instead of silently skipped:
     *   - $mode 'replace' (a re-add at a new scale) overwrites with the new qty,
     *   - $mode 'sum' (building from a plan where the recipe repeats) adds to it.
     *
     * @return array{added:int, updated:int, skipped:int}
     */
    public static function addFromRecipe(int $user_id, int $recipe_id, float $scale = 1.0, string $mode = 'replace'): array {
        $recipe = Recipe::findFull($user_id, $recipe_id);
        if (!$recipe) throw new InvalidArgumentException('recipe_not_found');

        $sourceLabel = mb_substr((string)$recipe['title'], 0, 191);
        $added = 0;
        $updated = 0;
        foreach ($recipe['ingredients'] as $ing) {
            $name = (string)$ing['name'];
            if ($name === '') continue;
            $key = pantry_normalize($name);
            $scaledQty = qty_scale($ing['qty'] ?? null, $scale);

            $existing = self::findByKeyAndSource($user_id, $key, $sourceLabel);
            if ($existing) {
                $newQty = $mode === 'sum'
                    ? qty_add($existing['qty'] ?? null, $scaledQty)
                    : $scaledQty;
                $upd = db()->prepare('UPDATE shopping_items SET qty = ? WHERE id = ? AND user_id = ?');
                $upd->execute([$newQty, (int)$existing['id'], $user_id]);
                $updated++;
                continue;
            }

            $position = self::nextPosition($user_id);
            $stmt = db()->prepare(
                'INSERT INTO shopping_items
                    (user_id, name, qty, unit, source_recipe_id, source_label,
                     aisle, checked, position, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, NOW())'
            );
            $stmt->execute([
                $user_id, $name, $scaledQty, mb_substr((string)($ing['unit'] ?? ''), 0, 16),
                $recipe_id, $sourceLabel, self::normalizeAisle($ing['aisle'] ?? null),
                $position,
            ]);
            $added++;
        }
        return ['added' => $added, 'updated' => $updated, 'skipped' => 0];
    }

    /**
     * Move all checked items into pantry (in_stock=1, last_bought=NOW(),
     * purchase_count++). Dedupes by normalized name. Removes the moved rows
     * from the shopping list afterwards.
     *
     * Returns {added: new pantry rows created, moved: shopping rows consumed}.
     *
     * @return array{added:int, moved:int}
     */
    public static function moveCheckedToPantry(int $user_id): array {
        $pdo = db();
        $stmt = $pdo->prepare(
            'SELECT id, name, qty, unit, aisle FROM shopping_items
              WHERE user_id = ? AND checked = 1
              ORDER BY position ASC, id ASC'
        );
        $stmt->execute([$user_id]);
        $rows = $stmt->fetchAll();
        if (!$rows) return ['added' => 0, 'moved' => 0, 'skipped' => 0];

        $movedIds = [];
        $added = 0;
        $skipped = 0;
        $seen = [];

        $pdo->beginTransaction();
        try {
            foreach ($rows as $row) {
                $name = (string)$row['name'];
                $key = pantry_normalize($name);
                // A name that normalizes to nothing can't become a keyed pantry
                // row; leave it on the list rather than aborting the whole move.
                if ($key === '') { $skipped++; continue; }

                $firstTime = !isset($seen[$key]) && Pantry::findByKey($user_id, $key) === null;
                if ($firstTime) $added++;

                // Restock (in_stock=1, last_bought, purchase_count++), then carry
                // over the qty/unit and map the shopping aisle to a pantry
                // category so the amount just bought isn't lost. Count each
                // distinct key once per move.
                Pantry::restock($user_id, $name);
                if (!isset($seen[$key])) {
                    $patch = [];
                    $q = qty_clean($row['qty'] ?? null);
                    if ($q !== null) $patch['qty'] = $q;
                    $u = mb_substr((string)($row['unit'] ?? ''), 0, 16);
                    if ($u !== '') $patch['unit'] = $u;
                    $cat = self::aisleToPantryCategory((string)($row['aisle'] ?? ''));
                    if ($cat !== null) $patch['category'] = $cat;
                    if ($patch) Pantry::addOrUpdate($user_id, $name, $patch);
                }

                $seen[$key] = true;
                $movedIds[] = (int)$row['id'];
            }
            // Bulk delete only the rows we actually moved.
            if ($movedIds) {
                $place = implode(',', array_fill(0, count($movedIds), '?'));
                $del = $pdo->prepare("DELETE FROM shopping_items WHERE user_id = ? AND id IN ($place)");
                $del->execute(array_merge([$user_id], $movedIds));
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['added' => $added, 'moved' => count($movedIds), 'skipped' => $skipped];
    }

    /**
     * Map a shopping-list aisle to the closest pantry category so a moved item
     * keeps a sensible category. Returns null when there's no valid mapping
     * (leaving the pantry item's keyword-derived category in place).
     */
    private static function aisleToPantryCategory(string $aisle): ?string {
        // Aisles and pantry categories share most names; only differences need
        // remapping. Both vocabularies live in constants.php.
        return in_array($aisle, PANTRY_CATEGORIES, true) ? $aisle : null;
    }

    // ---- internals ---------------------------------------------------------

    private static function findByKeyAndSource(int $user_id, string $key, string $sourceLabel): ?array {
        if ($key === '') return null;
        // Normalize in PHP so the rule matches pantry_normalize() exactly.
        $stmt = db()->prepare(
            'SELECT id, name, qty, unit, source_recipe_id, source_label,
                    aisle, checked, position, created_at
               FROM shopping_items
              WHERE user_id = ? AND source_label = ?'
        );
        $stmt->execute([$user_id, $sourceLabel]);
        foreach ($stmt->fetchAll() as $row) {
            if (pantry_normalize((string)$row['name']) === $key) return $row;
        }
        return null;
    }

    private static function nextPosition(int $user_id): int {
        $stmt = db()->prepare('SELECT COALESCE(MAX(position), 0) + 1 AS p FROM shopping_items WHERE user_id = ?');
        $stmt->execute([$user_id]);
        $row = $stmt->fetch();
        return (int)($row['p'] ?? 1);
    }

    private static function normalizeAisle($val): string {
        $aisle = (string)($val ?? '');
        return $aisle !== '' && in_array($aisle, AISLES, true) ? $aisle : 'Other';
    }

    /**
     * name(lowercase) => aisle map across the user's ingredients, so a manual
     * shopping item ("tomatoes") can inherit the aisle its recipes assign.
     */
    public static function aisleMap(int $user_id): array {
        $stmt = db()->prepare(
            'SELECT LOWER(i.name) AS name, i.aisle
               FROM ingredients i
               INNER JOIN recipes r ON r.id = i.recipe_id
              WHERE r.user_id = ?'
        );
        $stmt->execute([$user_id]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            if (!isset($out[$row['name']])) $out[$row['name']] = $row['aisle']; // first wins
        }
        return $out;
    }

    /**
     * Group a list of shopping items into [aisle => items[]] in AISLES order,
     * dropping empty aisles. Items keep their incoming order (unchecked before
     * checked, then position). Used by both the shopping page and print view.
     *
     * @param array<int,array<string,mixed>> $items
     * @return array<string, array<int,array<string,mixed>>>
     */
    public static function groupByAisle(int $user_id, array $items): array {
        $map = self::aisleMap($user_id);
        $byAisle = [];
        foreach (AISLES as $a) $byAisle[$a] = [];
        $byAisle['Other'] = $byAisle['Other'] ?? [];
        foreach ($items as $item) {
            $aisle = (string)($item['aisle'] ?? 'Other');
            if ($aisle === 'Other' || $aisle === '') {
                $key = mb_strtolower((string)$item['name'], 'UTF-8');
                if (isset($map[$key])) $aisle = $map[$key];
            }
            if (!isset($byAisle[$aisle])) $aisle = 'Other';
            $byAisle[$aisle][] = $item;
        }
        return array_filter($byAisle, static fn($v) => count($v) > 0);
    }
}
