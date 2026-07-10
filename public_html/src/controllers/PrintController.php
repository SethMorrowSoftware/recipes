<?php
// public_html/src/controllers/PrintController.php

declare(strict_types=1);

class PrintController {

    public function page(): void {
        $uid = require_login();

        $mode = $_GET['mode'] ?? 'shopping';
        if (!in_array($mode, ['shopping','card','booklet','week'], true)) $mode = 'shopping';

        $recipes = Recipe::listForUser($uid);
        $shoppingRaw = Shopping::listForUser($uid);

        // Group shopping by aisle — shared with the /shopping page so both
        // views organise identically (and both inherit aisles from the user's
        // recipe ingredients for manual items).
        $byAisle = Shopping::groupByAisle($uid, $shoppingRaw);

        // Ids requested for card/booklet/week
        $cardId   = isset($_GET['id']) ? (int)$_GET['id'] : null;
        $idsParam = (string)($_GET['ids'] ?? '');
        $bookletIds = array_values(array_filter(array_map('intval', array_filter(explode(',', $idsParam)))));

        $cardRecipe = null;
        if ($cardId) $cardRecipe = Recipe::findFull($uid, $cardId);

        $bookletRecipes = [];
        foreach ($bookletIds as $rid) {
            $r = Recipe::findFull($uid, (int)$rid);
            if ($r) $bookletRecipes[] = $r;
        }

        // Week: pull plan, fetch recipe full
        $week = Plan::forUser($uid);
        $weekRecipes = [];
        foreach ($week as $day => $entry) {
            if (!$entry) continue;
            $r = Recipe::findFull($uid, (int)$entry['id']);
            if ($r) $weekRecipes[] = ['day' => $day, 'recipe' => $r];
        }

        render('print/index.php', [
            'title'           => 'print · my little cookbook',
            'active'          => 'print',
            'mode'            => $mode,
            'recipes'         => $recipes,
            'shoppingByAisle' => $byAisle,
            'shoppingTotal'   => count($shoppingRaw),
            'cardId'          => $cardId,
            'cardRecipe'      => $cardRecipe,
            'bookletIds'      => $bookletIds,
            'bookletRecipes'  => $bookletRecipes,
            'weekRecipes'     => $weekRecipes,
        ]);
    }

}
