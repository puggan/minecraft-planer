<?php

namespace Puggan\MinecraftPlaner;

/**
 * @phpstan-import-type ConfigObject from McConfig
 * @phpstan-import-type ItemStack from McCache
 * @phpstan-type CraftingObject object{
 *      id: string,
 *      variant?: ?string,
 *      limit?: ?int,
 *  }
 * @phpstan-type PlanObject object{
 *      goals?: list<ItemStack>,
 *      crafting?: array<string, CraftingObject>,
 *      inventories?: list<string>,
 *      items?: list<ItemStack>,
 *      tagMap?: array<string, string>,
 *  }
 * @phpstan-type MissingItemRow object{
 *     id: string,
 *     needed: int,
 *     missing: int,
 *     crafted: int,
 *     inventory: int,
 *     status: string
 * }
 */
class McPlan
{
    /**
     * @var \stdClass&ConfigObject
     */
    private \stdClass $config;
    private string $selectedPlan;

    /** @var array list<ItemStack> */
    public array $goals = [];
    /** @var array<string, CraftingObject> */
    public array $crafting = [];
    /** @var array array<string, string|ItemStack> */
    public array $tagMap = [];
    /** @var array list<string> */
    public array $inventories = [];
    /** @var array list<ItemStack> */
    public array $items = [];
    /** @var array list<ItemStack> */
    private array $inventoriesItems = [];
    private string $dataDir;

    public function __construct(private string $projectDir, ?string $planName)
    {
        $this->dataDir = $this->projectDir . '/data';
        $this->config = McConfig::loadConfig($this->projectDir);
        $this->selectedPlan = $planName ?? $this->config->plan ?? 'main';
        $rawPlan = self::rawPlan($this->projectDir, $this->selectedPlan);
        $this->goals = $rawPlan->goals ?? [];
        $this->crafting = (array)($rawPlan->crafting ?? []);
        $this->inventories = $rawPlan->inventories ?? ['player_inventory'];
        $this->items = $rawPlan->items ?? [];
        $this->tagMap = (array)($rawPlan->tagMap ?? []);
        if ($this->inventories) {
            $mcPath = McConfig::path($this->config);
            foreach ($this->inventories as $inventoryName) {
                $this->loadInventory($inventoryName, $mcPath);
            }
        }
    }

    /**
     * @return \stdClass&PlanObject
     */
    public static function rawPlan(string $projectDir, string $planName): ?\stdClass
    {
        if (!is_file($projectDir . '/plans/' . $planName . '.json')) {
            return null;
        }
        /** @var \stdClass&PlanObject $rawPlan */
        $rawPlan = json_decode(
            file_get_contents($projectDir . '/plans/' . $planName . '.json') ?: throw new \RuntimeException('empty plan-file'),
            flags: JSON_THROW_ON_ERROR
        );
        return $rawPlan;
    }

    /**
     * @return array<string, int>
     */
    private function itemCount(bool $includeInventories): array
    {
        $itemCounts = [];
        foreach ($this->items as $item) {
            $itemCounts += [$item->id => 0];
            $itemCounts[$item->id] += $item->count;
        }

        if (!$includeInventories) {
            return $itemCounts;
        }

        foreach ($this->inventoriesItems as $item) {
            $itemCounts += [$item->id => 0];
            $itemCounts[$item->id] += $item->count;
        }

        return $itemCounts;
    }

    /**
     * @return array<string, int>
     */
    private function craftingInputs(string $itemId, int $count, ?string $overrideVariant = null): array
    {
        return $this->craftingIO($itemId, $count, $overrideVariant)->inputs;
    }
    /**
     * @return object{input: array<string, int>, output: array<string, int>}
     */
    private function craftingIO(string $itemId, int $count, ?string $overrideVariant = null): \stdClass
    {
        static $recipes;
        if (empty($recipes)) {
            $recipes = McCache::recipes($this->dataDir);
        }
        $itemRecipes = $recipes[$itemId] ?? [];
        if (!$itemRecipes) {
            return [];
        }
        if ($overrideVariant) {
            $craftingOrder = (object)['id' => $itemId, 'variant' => $overrideVariant];
        } elseif (isset($this->crafting[$itemId])) {
            $craftingOrder = $this->crafting[$itemId];
        } else {
            $craftingOrder = (object)['id' => $itemId, 'variant' => null];
        }

        $variant = $craftingOrder->variant ?? null;
        if ($variant) {
            $recipesMap = array_column($itemRecipes, null, 'id');
            if (!isset($recipesMap[$variant])) {
                return [];
            }

            $craftingRecipe = $recipesMap[$variant];
        } elseif (count($itemRecipes) !== 1) {
            return [];
        } else {
            $craftingRecipe = $itemRecipes[0];
        }

        $outputMap = array_column($craftingRecipe->output, 'count', 'id');
        $craftingOutput = $outputMap[$itemId] ?? 0;
        if ($craftingOutput <= 0) {
            return [];
        }

        if ($craftingOutput === 1) {
            $crafts = $count;
        } else {
            $crafts = ceil(abs($count) / $craftingOutput) * ($count <=> 0);
        }

        if (isset($craftingOrder->limit) && abs($crafts) < $craftingOrder->limit) {
            $crafts = ceil($craftingOrder->limit) * ($count <=> 0);
        }

        $inputs = [];
        foreach ($craftingRecipe->input as $input) {
            if (empty($this->tagMap[$input->id])) {
                $inputId = $input->id;
                $count = $input->count * $crafts;
            } elseif (is_string($this->tagMap[$input->id])) {
                $inputId = $this->tagMap[$input->id];
                $count = $input->count * $crafts;
            } else {
                $inputId = $this->tagMap[$input->id]->id;
                $count = $input->count * $crafts * $this->tagMap[$input->id]->count;
            }
            $inputs += [$inputId => 0];
            $inputs[$inputId] += $count;
        }

        $outputs = [];
        foreach ($craftingRecipe->output as $outputItems) {
            $outputs[$outputItems->id] = $outputItems->count * $crafts;
        }
        return (object)['inputs' => $inputs, 'outputs' => $outputs];
    }

    private function verifyCrafting(string $itemId, ?string $variant): void
    {
        if (!$this->craftingInputs($itemId, 1, $variant)) {
            if ($variant) {
                throw new \RuntimeException('Unknown variant ' . $variant . ' of ' . $itemId);
            }
            throw new \RuntimeException('Unknown crafting ' . $itemId . ' without variant');
        }
    }

    /**
     * @return array<string, MissingItemRow>
     */
    public function itemStatus(bool $includeInventories): array
    {
        $itemCounts = $this->itemCount($includeInventories);
        /** @var array<string, MissingItemRow> $missingItems */
        $missingItems = [];
        $todo = [];
        $done = [];
        foreach ($this->goals as $item) {
            $missingItem = (object)[
                'id' => $item->id,
                'needed' => 0,
                'missing' => $itemCounts[$item->id] ?? 0,
                'crafted' => 0,
                'inventory' => $itemCounts[$item->id] ?? 0,
                'status' => 'missing',
            ];
            $missingItems += [$item->id => $missingItem];
            $missingItems[$item->id]->missing -= $item->count;
            $missingItems[$item->id]->needed += $item->count;
            $todo[] = $item->id;
        }

        while ($todo) {
            $nextTodo = array_pop($todo);
            $missingItem = $missingItems[$nextTodo];
            if ($missingItem->missing >= 0) {
                if ($missingItem->inventory) {
                    $missingItem->status = 'inventory';
                }
                if ($missingItem->crafted) {
                    $missingItem->status = 'crafted';
                }
                $done[$nextTodo] = true;
                continue;
            }
            $crafted = max(0, abs($missingItem->missing) - $missingItem->crafted);
            if ($crafted) {
                $missingItem->status = 'missing';
            }
            if ($crafted && isset($this->crafting[$nextTodo])) {
                $craftingMaterials = $this->craftingIO($nextTodo, $crafted);

                if ($craftingMaterials->inputs) {
                    $missingItem->status = 'crafted';
                    if (isset($this->crafting[$nextTodo]->limit) && $this->crafting[$nextTodo]->limit < $crafted) {
                        $crafted = $this->crafting[$nextTodo]->limit;
                    }
                    foreach ($craftingMaterials->outputs as $outputId => $outputCount) {
                        if ($outputId === $nextTodo) {
                            $missingItem->crafted += $outputCount;
                        } elseif (isset($missingItems[$outputId])) {
                            $missingItems[$outputId]->missing += $outputCount;
                        } else {
                            $missingItems[$outputId] = (object)[
                                'id' => $outputId,
                                'needed' => 0,
                                'missing' => $outputCount + ($itemCounts[$outputId] ?? 0),
                                'crafted' => 0,
                                'inventory' => ($itemCounts[$outputId] ?? 0),
                                'status' => 'crafting-extra',
                            ];
                        }
                    }
                    foreach ($craftingMaterials->inputs as $inputId => $inputCount) {
                        if (isset($this->tagMap[$inputId])) {
                            $inputId = $this->tagMap[$inputId];
                        }
                        if (isset($missingItems[$inputId])) {
                            $inputItem = $missingItems[$inputId];
                        } else {
                            $inputItem = (object)[
                                'id' => $inputId,
                                'needed' => 0,
                                'missing' => $itemCounts[$inputId] ?? 0,
                                'crafted' => 0,
                                'inventory' => $itemCounts[$inputId] ?? 0,
                                'status' => $inputCount ? 'missing' : 'catalyst',
                            ];
                            $missingItems[$inputId] = $inputItem;
                        }
                        $inputItem->missing -= $inputCount;
                        $inputItem->needed += $inputCount;
                        $todo[] = $inputId;
                    }
                }
            }
            $done[$nextTodo] = true;
        }

        return $missingItems;
    }

    public function checkout(string $newPlanName): self
    {
        $this->config->plan = $newPlanName;
        McConfig::saveConfig($this->projectDir, $this->config);
        $newPlan = new self($this->projectDir, $newPlanName);
        $newPlan->save();
        return $newPlan;
    }

    private function save(): void
    {
        if (!is_dir($this->projectDir . '/plans')) {
            mkdir($this->projectDir . '/plans');
        }
        file_put_contents(
            $this->projectDir . '/plans/' . $this->selectedPlan . '.json',
            json_encode(
                [
                    'goals' => $this->goals,
                    'crafting' => $this->crafting,
                    'inventories' => $this->inventories,
                    'items' => $this->items,
                    'tagMap' => $this->tagMap,
                ],
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            ) . PHP_EOL
        );
    }

    public function status(): void
    {
        $red = "\033[31m";
        $green = "\033[92m";
        $blue = "\033[94m";
        $yellow = "\033[93m";
        $reset = "\033[0m";

        echo '# Plan: ', $this->selectedPlan, PHP_EOL;
        echo 'Items still missing:', PHP_EOL;
        foreach ($this->itemStatus(true) as $missingItem) {
            $statusColor = match ($missingItem->status) {
                'missing' => $red,
                'crafted' => $blue,
                'catalyst' => $yellow,
                'inventory' => $green,
                default => $reset,
            };
            $missing = $missingItem->missing < 0 ? -$missingItem->missing : 0;
            echo "  {$missing} of {$missingItem->needed} {$missingItem->id} {$statusColor}[{$missingItem->status}]{$reset}", PHP_EOL;
        }
    }

    public function tree(): void
    {
        /** @var array<string, \stdClass&object{id: string, status: ?string, partOf: list<string>, missingItem: MissingItemRow}> $treeItems */
        $treeItems = [];
        $todo = [];
        $missingItemsMap = $this->itemStatus(true);
        foreach ($this->goals as $goalItem) {
            $missingItem = $missingItemsMap[$goalItem->id];
            $treeItems[$missingItem->id] = (object)[
                'id' => $missingItem->id,
                'missingItem' => $missingItem,
                'status' => null,
                'partOf' => ['goal'],
            ];
            $todo[] = $missingItem->id;
        }
        while ($todo) {
            $nextItemId = array_pop($todo);
            $missingItem = $missingItemsMap[$nextItemId];
            if (!$missingItem->crafted) {
                if ($missingItem->missing < 0) {
                    $treeItems[$nextItemId]->status = 'missing';
                } elseif ($missingItem->needed <= 0) {
                    $treeItems[$nextItemId]->status = 'catalyst';
                } else {
                    $treeItems[$nextItemId]->status = 'done';
                }
                continue;
            }
            $haveAllMats = true;
            $inputs = $this->craftingInputs($nextItemId, $missingItem->crafted);
            foreach (array_keys($inputs) as $inputId) {
                $inputItem = $missingItemsMap[$inputId];
                if ($inputItem->missing < 0) {
                    $haveAllMats = false;
                }
                if (!isset($treeItems[$inputId])) {
                    $treeItems[$inputId] = (object)[
                        'id' => $inputId,
                        'missingItem' => $inputItem,
                        'status' => null,
                        'partOf' => [$nextItemId],
                    ];
                    $todo[] = $inputId;
                    continue;
                }
                $treeItems[$inputId]->partOf[] = $nextItemId;
            }
            $treeItems[$nextItemId]->status = $haveAllMats ? 'craftable' : 'pending';
        }

        echo '# Plan: ', $this->selectedPlan, PHP_EOL;
        foreach ($this->goals as $goalItem) {
            $this->printTree($goalItem->id, 0, $treeItems);
        }
    }

    /**
     * @param array<string, \stdClass&object{id: string, status: ?string, partOf: list<string>, missingItem: MissingItemRow}> $treeItems
     */
    public function printTree(string $itemId, int $depth, array $treeItems): void
    {
        $red = "\033[31m";
        $green = "\033[92m";
        $blue = "\033[94m";
        $yellow = "\033[93m";
        $reset = "\033[0m";

        $statusColor = match ($treeItems[$itemId]->status) {
            'done', 'catalyst' => $green,
            'missing' => $red,
            'craftable' => $blue,
            'pending' => $yellow,
            default => $reset,
        };

        $missingItem = $treeItems[$itemId]->missingItem;
        $missing = $missingItem->missing < 0 ? -$missingItem->missing : 0;
        echo str_repeat('  ', $depth), " * {$missing} of {$missingItem->needed} {$itemId} {$statusColor}[{$treeItems[$itemId]->status}]{$reset}", PHP_EOL;
        foreach ($treeItems as $treeItem) {
            if (!in_array($itemId, $treeItem->partOf)) {
                continue;
            }
            $this->printTree($treeItem->id, $depth + 1, $treeItems);
        }
    }

    public function clear(?string $part): void
    {
        if ($part === 'all' || $part === '*') {
            $part = null;
        }

        if (!$part || $part === 'goals') {
            $this->goals = [];
        }
        if (!$part || $part === 'crafting') {
            $this->crafting = [];
        }
        if (!$part || $part === 'inventories') {
            $this->inventories = [];
        }
        if (!$part || $part === 'items') {
            $this->items = [];
        }
        if (!$part || $part === 'tags') {
            $this->tagMap = [];
        }
        $this->save();
    }

    public function setGoal(int $count, string $itemId): void
    {
        $goalMap = array_column($this->goals, null, 'id');
        if (!isset($goalMap[$itemId])) {
            if (!$count) {
                return;
            }
            $this->goals[] = (object)['id' => $itemId, 'count' => $count];
            $this->save();
            return;
        }
        $goalMap[$itemId]->count = $count;
        if ($count) {
            $this->save();
            return;
        }
        $this->goals = array_values(
            array_filter(
                $this->goals,
                function ($goal) {
                    return $goal->count;
                }
            )
        );
        $this->save();
    }

    public function modifyGoal(int $count, string $itemId): void
    {
        $goalMap = array_column($this->goals, null, 'id');
        if (!isset($goalMap[$itemId])) {
            if (!$count) {
                return;
            }
            $this->goals[] = (object)['id' => $itemId, 'count' => $count];
            $this->save();
            return;
        }
        $goalMap[$itemId]->count += $count;
        if ($goalMap[$itemId]->count) {
            $this->save();
            return;
        }
        $this->goals = array_values(
            array_filter(
                $this->goals,
                function ($goal) {
                    return $goal->count;
                }
            )
        );
        $this->save();
    }

    public function setCraft(string $itemId, ?int $count, ?string $variant): void
    {
        if (empty($this->crafting[$itemId])) {
            $this->verifyCrafting($itemId, $variant);
            $this->crafting[$itemId] = (object)[
                'id' => $itemId,
                'count' => $count,
                'variant' => $variant,
            ];
            $this->save();
            return;
        }
        if ($variant) {
            $this->crafting[$itemId]->variant = $variant;
        }
        if ($count === 0) {
            unset($this->crafting[$itemId]);
        } else {
            $this->verifyCrafting($itemId, $this->crafting[$itemId]->variant);
            $this->crafting[$itemId]->count = $count;
        }
        $this->save();
    }

    public function modifyCraft(string $itemId, int $count, ?string $variant): void
    {
        if (empty($this->crafting[$itemId])) {
            if (!$count) {
                return;
            }
            $this->setCraft($itemId, $count, $variant);
            return;
        }
        if ($variant) {
            if (!$this->craftingInputs($itemId, 1, $variant)) {
                throw new \RuntimeException('Unknown variant ' . $variant . ' of ' . $itemId);
            }
            $this->crafting[$itemId]->variant = $variant;
        }
        if (!$count) {
            $this->save();
            return;
        }
        $this->crafting[$itemId]->count += $count;
        if (!$this->crafting[$itemId]->count) {
            unset($this->crafting[$itemId]);
        }
        $this->save();
    }

    private function loadInventory(string $inventoryName, string $mcPath): void
    {
        $player = in_array($inventoryName, ['player', 'player_inventory', 'player_inventory.json']);
        $filePath = ($player ? '/player_inventory' : '/containers/' . $inventoryName) . '.json';
        if ($mcPath && is_file($mcPath . '/kubejs/exported' . $filePath)) {
            $rawJson = file_get_contents($mcPath . '/kubejs/exported' . $filePath);
        //} elseif (is_file($this->dataDir . $filePath)) {
        //    $rawJson = file_get_contents($this->dataDir . $filePath);
        } else {
            return;
        }

        if (!$rawJson) {
            return;
        }
        /** @var object{items: list<ItemStack>} $rawInventory */
        $rawInventory = json_decode($rawJson, flags: JSON_THROW_ON_ERROR);
        $this->inventoriesItems = self::mergeInventories($this->inventoriesItems, $rawInventory->items);
    }

    /**
     * @param list<ItemStack> $lists
     * @return list<ItemStack>
     */
    public static function mergeInventories(array ...$lists): array
    {
        $itemMap = [];
        foreach ($lists as $list) {
            foreach ($list as $item) {
                $itemMap += [$item->id => 0];
                $itemMap[$item->id] += $item->count;
            }
        }
        ksort($itemMap);

        $newLists = [];
        foreach ($itemMap as $itemId => $itemCount) {
            if (!$itemCount) {
                continue;
            }
            $newLists[] = (object)[
                'count' => $itemCount,
                'id' => $itemId
            ];
        }

        return $newLists;
    }

    public function listCraft(string $baseItemId): void
    {
        static $recipes;
        if (empty($recipes)) {
            $recipes = McCache::recipes($this->dataDir);
        }

        $itemIds = self::expandTag($this->dataDir, $baseItemId);
        if (!$itemIds) {
            echo '# ERROR: empty tag', PHP_EOL;
            return;
        }
        $multi = count($itemIds) > 1 || $baseItemId !== $itemIds[0];
        if (!$multi) {
            $itemId = $itemIds[0];
            if (empty($recipes[$itemId])) {
                echo '# ERROR: no recipes for ', $itemId, PHP_EOL;
                return;
            }
            echo '# recipes for ', $itemId, PHP_EOL;
            foreach ($recipes[$itemId] as $recipe) {
                echo '  * ', $recipe->id, ' <- ', json_encode($recipe->input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
            }
            return;
        }

        echo '# variants of tag ', $baseItemId, PHP_EOL;
        foreach ($itemIds as $itemId) {
            if (empty($recipes[$itemId])) {
                echo '  * ', $itemId, ': no crafting', PHP_EOL;
                continue;
            }
            echo '  * ', $itemId, ':', PHP_EOL;
            foreach ($recipes[$itemId] as $recipe) {
                echo '    * ', $recipe->id, ' <- ', json_encode($recipe->input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
            }
        }
    }

    /**
     * @return string[]
     */
    public static function expandTag(string $dataDir, string $tagId): array
    {
        /** @var array<string, list<string>> $rawTags */
        static $rawTags;
        if (str_contains($tagId, '|')) {
            $itemMap = [];
            $tagIds = explode('|', $tagId);
            foreach ($tagIds as $tagId) {
                $tagItems = self::expandTag($dataDir, $tagId);
                $itemMap += array_combine($tagItems, $tagItems);
            }
            return array_values($itemMap);
        }

        if ($tagId[0] !== '#') {
            return [$tagId];
        }

        if (!isset($rawTags)) {
            $rawTags = json_decode(
                file_get_contents($dataDir . '/item_tags.json') ?: throw new \RuntimeException('Empty item_tags.json'),
                true,
                flags: JSON_THROW_ON_ERROR
            );
        }

        return $rawTags[$tagId] ?? [];
    }

    public function listTag(string $tagId): void
    {
        $selected = $this->tagMap[$tagId] ?? null;
        echo '# Included in Tag: ', $tagId, PHP_EOL;
        foreach (self::expandTag($this->dataDir, $tagId) as $itemId) {
            echo '  * ', $itemId, $selected === $itemId ? ' (current)' : '', PHP_EOL;
        }
    }

    public function setTag(string $tagId, ?string $itemId): void
    {
        if (!$itemId) {
            if (!isset($this->tagMap[$tagId])) {
                return;
            }
            unset($this->tagMap[$tagId]);
            $this->save();
            return;
        }
        $this->tagMap[$tagId] = $itemId;
        ksort($this->tagMap);
        $this->save();
    }

    public function autoTags(string $int): void
    {
        $updates = 0;
        foreach ($this->itemStatus(true) as $itemRow) {
            if (isset($this->tagMap[$itemRow->id])) {
                continue;
            }
            if ($itemRow->id[0] !== '#') {
                continue;
            }
            $expanded = self::expandTag($this->dataDir, $itemRow->id);
            if (!$expanded) {
                echo 'NO targets for ', $itemRow->id, PHP_EOL;
                continue;
            }

            $matchCount = count($expanded);
            if ($matchCount !== 1) {
                echo $matchCount, ' targets for ', $itemRow->id, ': ', implode(', ', $expanded), PHP_EOL;
                continue;
            }

            $this->tagMap[$itemRow->id] = $expanded[0];
            $updates++;
            echo 'Matching ', $itemRow->id, ' -> ', $this->tagMap[$itemRow->id], PHP_EOL;
        }
        if ($updates) {
            $this->save();
        }
        print_r($this->tagMap);
    }

    public function favoritesSave(): void
    {
        $favorites = new McPlan($this->projectDir, '../favorites');
        $favorites->tagMap += $this->tagMap;
        $favorites->crafting += $this->crafting;
        $favorites->save();
    }

    public function autoApplyFavorites(?McPlan $copyFrom = null): void
    {
        if (!$copyFrom) {
            $copyFrom = new McPlan($this->projectDir, '../favorites');
        }

        $totalUpdated = 0;
        do {
            $updates = 0;
            $missing = 0;
            foreach ($this->itemStatus(true) as $itemRow) {
                if ($itemRow->status !== 'missing') {
                    continue;
                }
                if (isset($copyFrom->crafting[$itemRow->id])) {
                    $this->crafting[$itemRow->id] = $copyFrom->crafting[$itemRow->id];
                    $updates++;
                    echo 'Crafting added ', $itemRow->id, PHP_EOL;
                    continue;
                }
                if (isset($copyFrom->tagMap[$itemRow->id])) {
                    $this->tagMap[$itemRow->id] = $copyFrom->tagMap[$itemRow->id];
                    $updates++;
                    echo 'Tag added ', $itemRow->id, PHP_EOL;
                    continue;
                }
                $missing++;
            }
            $totalUpdated += $updates;
        } while ($updates > 0);
        echo 'Updated ', $totalUpdated, ' of ', $totalUpdated + $missing, PHP_EOL;
        if ($totalUpdated > 0) {
            $this->save();
        }
    }

    public function addItem(string $item, int $count): void
    {
        $this->items[] = (object)[
            'id' => $item,
            'count' => $count,
        ];
        $this->save();
    }
}