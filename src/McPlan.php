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
    /** @var array array<string, string> */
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
        $this->inventories = $rawPlan->inventories ?? [];
        $this->items = $rawPlan->items ?? [];
        $this->tagMap = (array) ($rawPlan->tagMap ?? []);
        // TODO load inventoryItems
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
            $inputId = $this->tagMap[$input->id] ?? $input->id;
            $inputs += [$inputId => 0];
            $inputs[$inputId] += $input->count * $crafts;
        }

        return $inputs;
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
     * @return array<string, int>
     */
    public function missingItems(bool $includeInventories): array
    {
        $itemCounts = $this->itemCount($includeInventories);
        $missingItems = [];
        $todo = [];
        $done = [];
        foreach ($this->goals as $item) {
            $missingItems += [$item->id => $itemCounts[$item->id] ?? 0];
            $missingItems[$item->id] -= $item->count;
            $todo[] = $item->id;
        }
        while ($todo) {
            $nextTodo = array_pop($todo);
            $missing = $missingItems[$nextTodo];
            if ($missing >= 0) {
                $done[$nextTodo] = true;
                continue;
            }
            if (isset($this->crafting[$nextTodo])) {
                $inputs = $this->craftingInputs($nextTodo, $missing);
                foreach ($inputs as $inputId => $inputCount) {
                    if (isset($this->tagMap[$inputId])) {
                        $inputId = $this->tagMap[$inputId];
                    }
                    $missingItems += [$inputId => $itemCounts[$inputId] ?? 0];
                    $missingItems[$inputId] += $inputCount;
                    if (empty($done[$inputId]) && !in_array($inputId, $todo)) {
                        $todo[] = $inputId;
                    }
                }
            }
        }

        return array_filter(
            $missingItems,
            static function ($count) {
                return $count < 0;
            }
        );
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
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT
            ) . PHP_EOL
        );
    }

    public function status(): void
    {
        $red   = "\033[31m";
        $blue  = "\033[94m";
        $reset = "\033[0m";

        echo '# Plan: ', $this->selectedPlan, PHP_EOL;
        $missingItems = $this->missingItems(true);
        if ($missingItems) {
            echo 'Items still missing:', PHP_EOL;
            foreach ($missingItems as $missingItemId => $missingItemCount) {
                $status = 'missing';
                $statusColor = $red;
                if (isset($this->crafting[$missingItemId])) {
                    $status = 'crafting';
                    $statusColor = $blue;
                }
                echo '  ', abs($missingItemCount), 'x ', $missingItemId, " {$statusColor}[{$status}]{$reset}", PHP_EOL;
            }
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
}