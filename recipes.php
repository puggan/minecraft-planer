<?php

(static function (?string $param1, ?string $param2, ?string $param3): void {
    if (!is_file('./data/items.json')) {
        throw new \RuntimeException('missing data/items.json');
    }
    /** @var array<string, list<string>> $items */
    $items = json_decode(
        file_get_contents('./data/items.json') ?: throw new \RuntimeException('empty items-file'),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    if (!is_file('./data/recipes.json')) {
        throw new \RuntimeException('missing data/recipes.json');
    }
    /**
     * @var array<
     *      string,
     *      list<
     *          object{
     *              id: string,
     *              type: string,
     *              input: list<
     *                   object{
     *                       count: int,
     *                       id: string
     *                   }
     *              >,
     *              output: list<
     *                  object{
     *                      count: int,
     *                      id: string
     *                  }
     *              >
     *          }
     *      >
     * > $recipes
     */
    $recipes = (array)json_decode(
        file_get_contents('./data/recipes.json') ?: throw new \RuntimeException('empty recipes-file'),
        flags: JSON_THROW_ON_ERROR
    );

    if (!$param1) {
        throw new \RuntimeException('item query missing found');
    }

    if (str_contains($param1, ':')) {
        $nameParts = explode(':', $param1, 3);
        $searchMod = $nameParts[0];
        $searchItem = $nameParts[1];
        $recipeVariant = $nameParts[2] ?? null;
        $multiplier = (float)($param2 ?? 1);
    } elseif (!$param2 || is_numeric($param2)) {
        $searchMod = 'minecraft';
        $searchItem = $param1;
        $multiplier = (float)($param2 ?? 1);
        $recipeVariant = null;
    } else {
        $searchMod = $param1;
        $searchItem = $param2;
        if (!$param3 || is_numeric($param3)) {
            $multiplier = (float)($param3 ?? 1);
            $recipeVariant = null;
            } else {
            $multiplier = 1;
            $recipeVariant = $param3;
        }
    }

    if (!in_array($searchItem, $items[$searchMod])) {
        throw new \RuntimeException('item not found');
    }
    $id = $searchMod . ':' . $searchItem;

    if (empty($recipes[$id])) {
        throw new \RuntimeException('no parsed recipe found');
    }

    $itemRecipes = array_column((array)$recipes[$id], null, 'id');

    if ($recipeVariant && !empty($itemRecipes[$recipeVariant])) {
        $itemRecipes = [$recipeVariant => $itemRecipes[$recipeVariant]];
    }
    echo '#---------------------------#', PHP_EOL;
    foreach ($itemRecipes as $recipe) {
        echo "Crafting: {$multiplier}x {$searchMod}:{$searchItem}", PHP_EOL;
        echo "Variant: {$recipe->id}", PHP_EOL;
        echo "Type: {$recipe->type}", PHP_EOL;
        echo "Output:", PHP_EOL;
        foreach ($recipe->output as $output) {
            echo "    ", $output->count * $multiplier, 'x ', $output->id, PHP_EOL;
        }
        echo "Input:", PHP_EOL;
        foreach ($recipe->input as $input) {
            echo "    ", $input->count * $multiplier, 'x ', $input->id, PHP_EOL;
        }
        echo '#---------------------------#', PHP_EOL;
    }
})($argv[1] ?? null, $argv[2] ?? null, $argv[3] ?? null);