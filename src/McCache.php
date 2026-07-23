<?php

namespace Puggan\MinecraftPlaner;

/**
 * @phpstan-type Ingredient (
 *      object{item: string}
 *      |object{tag: string}
 *      |object{type: string}
 *      |list<
 *          object{item: string}
 *          |object{tag: string}
 *      >
 *  )
 * @phpstan-type RawRecipe object{
 *      id: string,
 *      type: string,
 *      json: object,
 *  }
 *
 * @phpstan-type ItemStack object{count: int, id: string}
 *
 * @phpstan-type Recipe object{
 *      id: string,
 *      type: string,
 *      output: list<ItemStack>,
 *      input: list<ItemStack>,
 *  }
 *
 * @phpstan-import-type ConfigObject from McConfig
 */
class McCache
{
    /** @var ConfigObject $config */
    private readonly object $config;
    private readonly string $dataPath;
    private readonly string $mcPath;

    /** @var array<string, array<string, array<string, int>>> $itemMap */
    private array $itemMap = [];
    /**
     * @var list<string>
     */
    private array $containerFiles;

    public function __construct(private readonly bool $silent, string $projectDir)
    {
        $this->dataPath = $projectDir . '/data';
        $this->config = McConfig::loadConfig($projectDir);
        $this->mcPath = McConfig::path($this->config);
        if (!is_dir($this->dataPath)) {
            mkdir($this->dataPath, 0777, true);
        }
        if (!is_dir($this->dataPath . '/containers')) {
            mkdir($this->dataPath . '/containers', 0777, true);
        }
    }

    public function copyJson(): void
    {
        $rootFiles = ['all_recipes_dump.json', 'item_remainders.json', 'item_tags.json', 'player_inventory.json'];
        foreach ($rootFiles as $rootFile) {
            if (is_file($this->mcPath . '/kubejs/exported/' . $rootFile)) {
                copy($this->mcPath . '/kubejs/exported/' . $rootFile, $this->dataPath . '/' . $rootFile);
            } elseif (is_file($this->dataPath . '/' . $rootFile)) {
                unlink($this->dataPath . '/' . $rootFile);
            }
        }

        /** @var array<string, string> $newContainers */
        $newContainers = [];
        $newContainerPath = $this->mcPath . '/kubejs/exported/containers/';
        $containerPathLength = strlen($newContainerPath);
        foreach (glob($newContainerPath . '*.json') ?: [] as $containerFile) {
            $newContainers[substr($containerFile, $containerPathLength)] = realpath($containerFile) ?: throw new \RuntimeException('container file not found: ' . $containerFile);
        }

        /** @var array<string, string> $oldContainers */
        $oldContainers = [];
        $oldContainerPath = $this->dataPath . '/containers/';
        $containerPathLength = strlen($oldContainerPath);
        foreach (glob($oldContainerPath . '*.json') ?: [] as $containerFile) {
            $oldContainers[substr($containerFile, $containerPathLength)] = realpath($containerFile) ?: throw new \RuntimeException('container file not found: ' . $containerFile);
        }

        foreach (array_diff_key($oldContainers, $newContainers) as $filePath) {
            unlink($filePath);
        }

        $this->containerFiles = array_keys($newContainers);
        foreach ($this->containerFiles as $fileName) {
            copy($newContainers[$fileName], $oldContainerPath . $fileName);
        }
    }

    private function itemMapAdd(?string $source, string $item, int $count): void
    {
        $nameParts = explode(':', $item, 2) + ['', ''];
        $this->itemMap += [$nameParts[0] => []];
        $this->itemMap[$nameParts[0]] += [$nameParts[1] => []];
        if (!$source) {
            return;
        }
        $this->itemMap[$nameParts[0]][$nameParts[1]] += [$source => 0];
        $this->itemMap[$nameParts[0]][$nameParts[1]][$source] += $count;
    }

    private function itemMapRegister(string $item): void
    {
        $this->itemMapAdd(null, $item, 0);
    }

    /**
     * @param Ingredient $ingredient
     */
    private function ingredientToId(object|array $ingredient): string
    {
        if (is_array($ingredient)) {
            $subIds = [];
            foreach ($ingredient as $subIngredient) {
                $subIds[] = $this->ingredientToId($subIngredient);
            }
            return implode('|', $subIds);
        }

        if (isset($ingredient->item)) {
            $this->itemMapRegister($ingredient->item);
            return $ingredient->item;
        }

        if (isset($ingredient->tag)) {
            return '#' . $ingredient->tag;
        }

        if (isset($ingredient->type)) {
            switch ($ingredient->type) {
                case 'bucketlib:milk':
                    // TODO
                    return 'bucketlib:milk';

                case 'neoforge:components':
                    /** @var object{type: string, items: string} $ingredient */
                    return $ingredient->items . '{NBT}';

                case 'neoforge:difference':
                    /** @var object{type: string, base: object{tag: string}} $ingredient */
                    return $this->ingredientToId($ingredient->base);

                case 'neoforge:intersection':
                    /** @var object{type: string, children: list<object{tag: string}>} $ingredient */
                    return $this->ingredientToId($ingredient->children);

                case 'neoforge:compound':
                    /** @var object{type: string, children: list<object{item: string}>} $ingredient */
                    return $this->ingredientToId($ingredient->children);

                default:
                    print_r($ingredient);
                    throw new \RuntimeException('unknown ingredient type: ' . $ingredient->type);
            }
        }

        print_r($ingredient);
        throw new \RuntimeException('unknown ingredient structure');
    }

    /**
     * @return list<RawRecipe>
     */
    private static function rawRecipes(string $dataDir): array
    {
        /**
         * @var object{
         *      total_recipes: int,
         *      recipes: list<
         *          object{
         *              id: string,
         *              type: string,
         *              json: object,
         *          }
         *      >
         *  } $rawRecipes
         */
        $rawRecipes = json_decode(
            file_get_contents($dataDir . '/all_recipes_dump.json') ?: throw new \RuntimeException('empty recipes'),
            flags: JSON_THROW_ON_ERROR
        );
        return $rawRecipes->recipes;
    }

    /**
     * @return list<
     *      object{
     *          slot: int,
     *          id: string,
     *          count: int
     *      }
     *  >
     */
    private static function rawPlayerInventory(string $dataDir): array
    {
        if (!is_file($dataDir . '/player_inventory.json')) {
            return [];
        }

        /**
         * @var object{
         *      player_name: string,
         *      uuid: string,
         *      items: list<
         *          object{
         *              slot: int,
         *              id: string,
         *              count: int
         *          }
         *      >
         *  } $player
         */
        $player = json_decode(
            file_get_contents($dataDir . '/player_inventory.json') ?: throw new \RuntimeException('empty player-inventory'),
            flags: JSON_THROW_ON_ERROR
        );

        return $player->items;
    }

    /**
     * @return \stdClass&object{
     *      block_id: string,
     *      dimension: string,
     *      coordinates: object{
     *          x: int,
     *          y: int,
     *          z: int
     *      },
     *      items: list<
     *          object{
     *              slot: int,
     *              id: string,
     *              count: int
     *          }
     *      >
     *  }
     */
    private function rawContainers(string $fileName): \stdClass
    {
        /**
         * @var \stdClass&object{
         *      block_id: string,
         *      dimension: string,
         *      coordinates: object{
         *          x: int,
         *          y: int,
         *          z: int
         *      },
         *      items: list<
         *          object{
         *              slot: int,
         *              id: string,
         *              count: int
         *          }
         *      >
         *  } $container
         */
        $container = json_decode(
            file_get_contents($this->dataPath . '/containers/' . $fileName) ?: throw new \RuntimeException('empty container: ' . $fileName),
            flags: JSON_THROW_ON_ERROR
        );
        return $container;
    }

    /**
     * @param RawRecipe $rawRecipe
     * @return ?(\stdClass&Recipe)
     */
    private function parseRecipe(object $rawRecipe): ?\stdClass
    {
        /** @var list<ItemStack> $output */
        $output = [];
        /** @var list<ItemStack> $input */
        $input = [];

        switch ($rawRecipe->type) {
            case 'casting:fuel':
                return null;

            // Pattern & Key / 1 Result
            case 'extendedcrafting:shaped_ender_crafter':
            case 'extendedcrafting:shaped_flux_crafter':
            case 'extendedcrafting:shaped_table':
            case 'kubejs:shaped':
            case 'minecraft:crafting_shaped':
                /**
                 * @var object{
                 *      type: string,
                 *      category: string,
                 *      key: array<
                 *          string,
                 *          Ingredient
                 *      >,
                 *      pattern: list<string>,
                 *      result: object{
                 *          count: int,
                 *          id: string
                 *      }
                 *  } $recipeJson
                 */
                $recipeJson = $rawRecipe->json;
                $output[] = $recipeJson->result;
                $inputByType = [];
                foreach (array_count_values(str_split(implode('', $recipeJson->pattern))) as $patternKey => $count) {
                    if ($patternKey === ' ') {
                        continue;
                    }
                    try {
                        $itemId = $this->ingredientToId($recipeJson->key->$patternKey);
                    } catch (\RuntimeException $e) {
                        print_r($rawRecipe);
                        throw $e;
                    }
                    if ($itemId) {
                        $inputByType += [$itemId => 0];
                        $inputByType[$itemId] += $count;
                    }
                }
                ksort($inputByType);
                foreach ($inputByType as $itemId => $value) {
                    $input[] = (object)[
                        'count' => $value,
                        'id' => $itemId,
                    ];
                }
                break;

            // Ingrediants / 1-Result
            case 'kubejs:shapeless':
            case 'minecraft:crafting_shapeless':
                /**
                 * @var object{
                 *      type: string,
                 *      category: string,
                 *      ingredients: list<Ingredient>,
                 *      result: object{
                 *          count: int,
                 *          id: string
                 *      }
                 *  } $recipeJson
                 */
                $recipeJson = $rawRecipe->json;
                $output[] = $recipeJson->result;
                $inputByType = [];
                foreach ($recipeJson->ingredients as $ingredient) {
                    try {
                        $itemId = $this->ingredientToId($ingredient);
                    } catch (\RuntimeException $e) {
                        print_r($rawRecipe);
                        throw $e;
                    }
                    if ($itemId) {
                        $inputByType += [$itemId => 0];
                        $inputByType[$itemId]++;
                    }
                }
                foreach ($inputByType as $itemId => $value) {
                    $input[] = (object)[
                        'count' => $value,
                        'id' => $itemId,
                    ];
                }
                break;

            // 1-Ingrediant / 1-Result
            case 'minecraft:blasting':
            case 'minecraft:smelting':
            case 'minecraft:stonecutting':
                /**
                 * @var object{
                 *      type: string,
                 *      ingredient: Ingredient,
                 *      result: ItemStack
                 *  } $recipeJson
                 */
                $recipeJson = $rawRecipe->json;
                $output[] = $recipeJson->result;
                try {
                    $itemId = $this->ingredientToId($recipeJson->ingredient);
                } catch (\RuntimeException $e) {
                    print_r($rawRecipe);
                    throw $e;
                }
                if ($itemId) {
                    $input[] = (object)[
                        'count' => 1,
                        'id' => $itemId,
                    ];
                }
                break;

            // 1-Input / 1-Output
            case 'casting:melting':
            case 'mekanism:evaporating':
            case 'mekanism:crushing':
                /**
                 * @var object{
                 *      type: string,
                 *      input: list<
                 *          object{item: string, count: int}
                 *          |object{tag: string, count: int}
                 *          |object{fluid: string, amount: int}
                 *      >,
                 *      output: object{
                 *           amount: int,
                 *           id: string,
                 *       }
                 *     |object{
                 *           count: int,
                 *           id: string,
                 *       }
                 *  } $recipeJson
                 */
                $recipeJson = $rawRecipe->json;
                /*
                    $output[] = (object)[
                        'id' => $recipeJson->output->id,
                        'count' => $recipeJson->output->amount ?? $recipeJson->output->count,
                    ];
                */
                $recipeOutput = $recipeJson->output;
                if (property_exists($recipeOutput, 'amount')) {
                    $output[] = (object)[
                        'id' => $recipeJson->output->id,
                        'count' => $recipeOutput->amount,
                    ];
                } else if (property_exists($recipeOutput, 'count')) {
                    $output[] = (object)[
                        'id' => $recipeJson->output->id,
                        'count' => $recipeOutput->count,
                    ];
                } else {
                    print_r($rawRecipe);
                    throw new \RuntimeException('unknown output format');
                }

                if (is_array($recipeJson->input)) {
                    $inputs = $recipeJson->input;
                } else {
                    $inputs = [$recipeJson->input];
                }
                try {
                    foreach ($inputs as $ingredient) {
                        if (property_exists($ingredient, 'fluid')) {
                            $input[] = (object)[
                                'id' => $ingredient->fluid,
                                'count' => $ingredient->amount,
                            ];
                            continue;
                        }
                        $input[] = (object)[
                            'id' => $this->ingredientToId($ingredient),
                            'count' => $ingredient->count,
                        ];
                    }
                } catch (\RuntimeException $e) {
                    print_r($rawRecipe);
                    throw $e;
                }
                break;

            // 1-Input / 1-Result-(basePredicate)
            case 'immersiveengineering:blast_furnace':
            case 'immersiveengineering:crusher':
                /**
                 * @var object{
                 *      type: string,
                 *      input: object{item: string},
                 *      result: object{
                 *          count: int,
                 *          basePredicate: object{
                 *              item: string,
                 *          }
                 *      }
                 *      |object{
                 *           count: int,
                 *           item: string,
                 *      }
                 *  } $recipeJson
                 */
                $recipeJson = $rawRecipe->json;
                if (isset($recipeJson->result->basePredicate)) {
                    $output[] = (object)[
                        'id' => $recipeJson->result->basePredicate->item,
                        'count' => $recipeJson->result->count,
                    ];
                } else {
                    $output[] = (object)[
                        'id' => $recipeJson->result->item,
                        'count' => 1,
                    ];
                }
                $input[] = (object)[
                    'id' => $this->ingredientToId($recipeJson->input),
                    'count' => 1,
                ];
                break;

            case 'actuallyadditions:laser':
                /**
                 * @var object{
                 *      type: string,
                 *      ingredient: Ingredient,
                 *      result: ItemStack|list<ItemStack>
                 *  } $recipeJson
                 */
                $recipeJson = $rawRecipe->json;

                if (is_array($recipeJson->result)) {
                    foreach ($recipeJson->result as $result) {
                        $output[] = (object)[
                            'count' => $result->count ?? 1,
                            'id' => $result->id,
                        ];
                    }
                } else {
                    $output[] = (object)[
                        'count' => $recipeJson->result->count ?? 1,
                        'id' => $recipeJson->result->id,
                    ];
                }

                try {
                    $itemId = $this->ingredientToId($recipeJson->ingredient);
                } catch (\RuntimeException $e) {
                    print_r($rawRecipe);
                    throw $e;
                }
                if ($itemId) {
                    $input[] = (object)[
                        'count' => 1,
                        'id' => $itemId,
                    ];
                }
                break;

            case 'custommachinery:custom_machine':
                /**
                 * @var object{
                 *      machine: string,
                 *      time: int,
                 *      requirements: list<
                 *          object{
                 *              type: "custommachinery:item",
                 *              mode: "input"|"output",
                 *              chance?: float,
                 *              ingredient: (
                 *                  object{count: int, item: string}
                 *                  |object{count: int, tag: string}
                 *              )
                 *          }
                 *          |object{type: "custommachinery:structure"|"custommachinery:energy_per_tick"}
                 *          |object{
                 *              type: "custommachinery:chemical",
                 *              mode: "input"|"output",
                 *              chemical: string,
                 *              amount: int,
                 *          }
                 *      >
                 *      |object{
                 *          type: "custommachinery:item",
                 *          mode: "input"|"output",
                 *          chance?: float,
                 *          ingredient: (
                 *              object{count: int, item: string}
                 *              |object{count: int, tag: string}
                 *          )
                 *      }
                 *      |object{type: "custommachinery:structure"|"custommachinery:energy_per_tick"}
                 *      |object{
                 *          type: "custommachinery:chemical",
                 *          mode: "input"|"output",
                 *          chemical: string,
                 *          amount: int,
                 *      }
                 *  } $recipeJson
                 */
                $recipeJson = $rawRecipe->json;
                // $generatesPower = false;
                $sideEffect = false;
                $requirements = is_object($recipeJson->requirements) ? [$recipeJson->requirements] : $recipeJson->requirements;
                foreach ($requirements as $requirement) {
                    $multiplier = str_ends_with($requirement->type, '_per_tick') ? $recipeJson->time : 1;
                    switch ($requirement->type) {
                        case 'custommachinery:dimension':
                        case 'custommachinery:heat_per_tick':
                        case 'custommachinery:position':
                        case 'custommachinery:structure':
                        case 'custommachinery:temperature':
                        case 'custommachinery:weather':
                            continue 2;

                        case 'custommachinery:command':
                            $sideEffect = true;
                            continue 2;

                        case 'custommachinery:energy':
                        case 'custommachinery:energy_per_tick':
                            if ($requirement->mode === 'output') {
                                // $generatesPower = true;
                                $sideEffect = true;
                            }
                            continue 2;

                        case 'custommachinery:chemical':
                        case 'custommachinery:chemical_per_tick':
                            switch ($requirement->mode) {
                                case 'input':
                                    $input[] = (object)[
                                        'id' => $requirement->chemical,
                                        'count' => $requirement->amount * $multiplier,
                                    ];
                                    break;

                                case 'output':
                                    $output[] = (object)[
                                        'id' => $requirement->chemical,
                                        'count' => $requirement->amount * $multiplier,
                                    ];
                                    break;

                                default:
                                    throw new \RuntimeException('unknown mode: ' . $requirement->mode);
                            }
                            break;

                        case 'custommachinery:fluid':
                        case 'custommachinery:fluid_per_tick':
                            switch ($requirement->mode) {
                                case 'input':
                                    $input[] = (object)[
                                        'id' => $requirement->ingredient->fluid,
                                        'count' => $requirement->ingredient->amount * $multiplier,
                                    ];
                                    break;

                                case 'output':
                                    $output[] = (object)[
                                        'id' => $requirement->ingredient->fluid,
                                        'count' => $requirement->ingredient->amount * $multiplier,
                                    ];
                                    break;

                                default:
                                    throw new \RuntimeException('unknown mode: ' . $requirement->mode);
                            }
                            break;

                        case 'custommachinery:item':
                            switch ($requirement->mode) {
                                case 'input':
                                    $multiplier = isset($requirement->chance) && $requirement->chance === 0 ? 0 : 1;
                                    $input[] = (object)[
                                        'id' => $this->ingredientToId($requirement->ingredient),
                                        'count' => $requirement->ingredient->count * $multiplier,
                                    ];
                                    break;

                                case 'output':
                                    $output[] = (object)[
                                        'id' => $this->ingredientToId($requirement->ingredient),
                                        'count' => $requirement->ingredient->count,
                                    ];
                                    break;

                                default:
                                    throw new \RuntimeException('unknown mode: ' . $requirement->mode);
                            }
                            break;

                        case 'custommachinery:entity':
                            $input[] = (object)[
                                'id' => $requirement->filter,
                                'count' => 0,
                            ];
                            break;

                        case 'custommachinery:block':
                            switch ($requirement->action) {
                                case 'REPLACE_DESTROY':
                                    /*$input[] = (object)[
                                        'id' => $requirement->filter->state,
                                        'count' => 1,
                                    ];*/
                                    $output[] = (object)[
                                        'id' => $requirement->block,
                                        'count' => 1,
                                    ];
                                    break;
                                default:
                                    throw new \RuntimeException('unknown action: ' . $requirement->action);
                            }
                            break;

                        case 'custommachinery:loot_table':
                            $output[] = (object)[
                                'id' => 'loot:' . $requirement->table,
                                'count' => 1,
                            ];
                            break;

                        default:
                            print_r($rawRecipe);
                            throw new \RuntimeException('unknown requirement type: ' . $requirement->type);
                    }
                }
                if (!$output && $sideEffect) {
                    return null;
                }
                break;

            case 'casting:solidifier':
                /**
                 * @var object{
                 *      mold: Ingredient,
                 *      output: Ingredient,
                 *      fluid: ItemStack
                 *  } $recipeJson
                 */
                $recipeJson = $rawRecipe->json;
                $input[] = (object)[
                    'id' => $recipeJson->fluid->id,
                    'count' => $recipeJson->fluid->amount,
                ];
                $input[] = (object)[
                    'id' => self::ingredientToId($recipeJson->mold),
                    'count' => 0,
                ];
                $output[] = (object)[
                    'id' => self::ingredientToId($recipeJson->output),
                    'count' => $recipeJson->output->count,
                ];
                break;

            case 'TODO':
                // TODO
                print_r($rawRecipe);
                break;

            /*
            case 'actuallyadditions:coffee_ingredient':
                // TODO
                break;
            case 'actuallyadditions:color_change':
                // TODO
                break;
            case 'actuallyadditions:copy_nbt':
                // TODO
                break;
            case 'actuallyadditions:copy_nbt_shapeless':
                // TODO
                break;
            case 'actuallyadditions:crushing':
                // TODO
                break;
            case 'actuallyadditions:empowering':
                // TODO
                break;
            case 'actuallyadditions:fermenting':
                // TODO
                break;
            case 'actuallyadditions:liquid_fuel':
                // TODO
                break;
            case 'actuallyadditions:mining_lens':
                // TODO
                break;
            case 'actuallyadditions:pressing':
                // TODO
                break;
            case 'advanced_ae:reaction':
                // TODO
                break;
            case 'ae2:add_item_upgrade':
                // TODO
                break;
            case 'ae2:charger':
                // TODO
                break;
            case 'ae2:crafting_unit_transform':
                // TODO
                break;
            case 'ae2:entropy':
                // TODO
                break;
            case 'ae2:facade':
                // TODO
                break;
            case 'ae2:inscriber':
                // TODO
                break;
            case 'ae2:matter_cannon':
                // TODO
                break;
            case 'ae2:quartz_cutting':
                // TODO
                break;
            case 'ae2:remove_item_upgrade':
                // TODO
                break;
            case 'ae2:storage_cell_disassembly':
                // TODO
                break;
            case 'ae2:storage_cell_upgrade':
                // TODO
                break;
            case 'ae2:transform':
                // TODO
                break;
            case 'ae2wtlib:combine':
                // TODO
                break;
            case 'ae2wtlib:upgrade':
                // TODO
                break;
            case 'almostunified:client_recipe_tracker':
                // TODO
                break;
            case 'bblcore:coloring':
                // TODO
                break;
            case 'bibliocraft:big_book_cloning':
                // TODO
                break;
            case 'bibliocraft:printing_table_binding_typewriter_pages':
                // TODO
                break;
            case 'bibliocraft:printing_table_cloning':
                // TODO
                break;
            case 'bibliocraft:printing_table_cloning_with_enchantments':
                // TODO
                break;
            case 'bibliocraft:printing_table_merging':
                // TODO
                break;
            case 'bibliocraft:typewriter_page_cloning':
                // TODO
                break;
            case 'bigreactors:fluidizerfluidmixing':
                // TODO
                break;
            case 'bigreactors:fluidizersolid':
                // TODO
                break;
            case 'bigreactors:fluidizersolidmixing':
                // TODO
                break;
            case 'bigreactors:reprocessor':
                // TODO
                break;
            case 'cable_facades:directional_facade':
                // TODO
                break;
            case 'cable_facades:facade':
                // TODO
                break;
            case 'casting:coolant':
                // TODO
                break;
            case 'casting:equipment_modifier':
                // TODO
                break;
            case 'casting:mixing':
                // TODO
                break;
            case 'chargers:upgrade_charger':
                // TODO
                break;
            case 'cloche:cloche':
                // TODO
                break;
            case 'cloche:dimensional_upgrade':
                // TODO
                break;
            case 'cloche:speed_upgrade':
                // TODO
                break;
            case 'compressedfurnace:crusher':
                // TODO
                break;
            case 'constructionstick:smithing_upgrade':
                // TODO
                break;
            case 'enderstorage:create_recipe':
                // TODO
                break;
            case 'enderstorage:recolour_recipe':
                // TODO
                break;
            case 'extendedae:circuit_cutter':
                // TODO
                break;
            case 'extendedae:crystal_assembler':
                // TODO
                break;
            case 'extendedae:crystal_fixer':
                // TODO
                break;
            case 'framedblocks:apply_camo':
                // TODO
                break;
            case 'framedblocks:frame':
                // TODO
                break;
            case 'framedblocks:rotate_shape':
                // TODO
                break;
            case 'immersiveengineering:alloy':
                // TODO
                break;
            case 'immersiveengineering:arc_furnace':
                // TODO
                break;
            case 'immersiveengineering:blast_furnace_fuel':
                // TODO
                break;
            case 'immersiveengineering:blueprint':
                // TODO
                break;
            case 'immersiveengineering:bottling_machine':
                // TODO
                break;
            case 'immersiveengineering:cloche':
                // TODO
                break;
            case 'immersiveengineering:coke_oven':
                // TODO
                break;
            case 'immersiveengineering:crafting_special_flare_bullet_color':
                // TODO
                break;
            case 'immersiveengineering:crafting_special_jerrycan_refill':
                // TODO
                break;
            case 'immersiveengineering:crafting_special_potion_bullet_fill':
                // TODO
                break;
            case 'immersiveengineering:crafting_special_speedloader_load':
                // TODO
                break;
            case 'immersiveengineering:earmuffs':
                // TODO
                break;
            case 'immersiveengineering:fermenter':
                // TODO
                break;
            case 'immersiveengineering:fertilizer':
                // TODO
                break;
            case 'immersiveengineering:generated_list':
                // TODO
                break;
            case 'immersiveengineering:generator_fuel':
                // TODO
                break;
            case 'immersiveengineering:hammer_crushing':
                // TODO
                break;
            case 'immersiveengineering:ie_item_repair':
                // TODO
                break;
            case 'immersiveengineering:metal_press':
                // TODO
                break;
            case 'immersiveengineering:mineral_mix':
                // TODO
                break;
            case 'immersiveengineering:mixer':
                // TODO
                break;
            case 'immersiveengineering:no_container_item':
                // TODO
                break;
            case 'immersiveengineering:powerpack':
                // TODO
                break;
            case 'immersiveengineering:refinery':
                // TODO
                break;
            case 'immersiveengineering:revolver_assembly':
                // TODO
                break;
            case 'immersiveengineering:revolver_cycle':
                // TODO
                break;
            case 'immersiveengineering:rgb':
                // TODO
                break;
            case 'immersiveengineering:sawmill':
                // TODO
                break;
            case 'immersiveengineering:shader_bag':
                // TODO
                break;
            case 'immersiveengineering:shaped_fluid':
                // TODO
                break;
            case 'immersiveengineering:shapeless_fluid':
                // TODO
                break;
            case 'immersiveengineering:squeezer':
                // TODO
                break;
            case 'immersiveengineering:thermoelectric_source':
                // TODO
                break;
            case 'immersiveengineering:turn_and_copy':
                // TODO
                break;
            case 'immersiveengineering:windmill_biome':
                // TODO
                break;
            case 'inworldrecipes:block_interaction':
                // TODO
                break;
            case 'inworldrecipes:right_click_on_block_transforms_item':
                // TODO
                break;
            case 'mcjtylib:copy_components':
                // TODO
                break;
            case 'mekanism:activating':
                // TODO
                break;
            case 'mekanism:bin_extract':
                // TODO
                break;
            case 'mekanism:bin_insert':
                // TODO
                break;
            case 'mekanism:centrifuging':
                // TODO
                break;
            case 'mekanism:chemical_conversion':
                // TODO
                break;
            case 'mekanism:chemical_infusing':
                // TODO
                break;
            case 'mekanism:clear_configuration':
                // TODO
                break;
            case 'mekanism:combining':
                // TODO
                break;
            case 'mekanism:compressing':
                // TODO
                break;
            case 'mekanism:crystallizing':
                // TODO
                break;
            case 'mekanism:dissolution':
                // TODO
                break;
            case 'mekanism:energy_conversion':
                // TODO
                break;
            case 'mekanism:enriching':
                // TODO
                break;
            case 'mekanism:injecting':
                // TODO
                break;
            case 'mekanism:mek_data':
                // TODO
                break;
            case 'mekanism:metallurgic_infusing':
                // TODO
                break;
            case 'mekanism:nucleosynthesizing':
                // TODO
                break;
            case 'mekanism:oxidizing':
                // TODO
                break;
            case 'mekanism:painting':
                // TODO
                break;
            case 'mekanism:pigment_extracting':
                // TODO
                break;
            case 'mekanism:pigment_mixing':
                // TODO
                break;
            case 'mekanism:purifying':
                // TODO
                break;
            case 'mekanism:reaction':
                // TODO
                break;
            case 'mekanism:rotary':
                // TODO
                break;
            case 'mekanism:sawing':
                // TODO
                break;
            case 'mekanism:separating':
                // TODO
                break;
            case 'mekanismtools:banner_shield':
                // TODO
                break;
            case 'mekanismtools:paxel':
                // TODO
                break;
            case 'mekanism:washing':
                // TODO
                break;
            case 'minecraft:campfire_cooking':
                // TODO
                break;
            case 'minecraft:crafting_decorated_pot':
                // TODO
                break;
            case 'minecraft:crafting_special_armordye':
                // TODO
                break;
            case 'minecraft:crafting_special_bannerduplicate':
                // TODO
                break;
            case 'minecraft:crafting_special_bookcloning':
                // TODO
                break;
            case 'minecraft:crafting_special_firework_rocket':
                // TODO
                break;
            case 'minecraft:crafting_special_firework_star':
                // TODO
                break;
            case 'minecraft:crafting_special_firework_star_fade':
                // TODO
                break;
            case 'minecraft:crafting_special_mapcloning':
                // TODO
                break;
            case 'minecraft:crafting_special_mapextending':
                // TODO
                break;
            case 'minecraft:crafting_special_repairitem':
                // TODO
                break;
            case 'minecraft:crafting_special_shielddecoration':
                // TODO
                break;
            case 'minecraft:crafting_special_shulkerboxcoloring':
                // TODO
                break;
            case 'minecraft:crafting_special_suspiciousstew':
                // TODO
                break;
            case 'minecraft:crafting_special_tippedarrow':
                // TODO
                break;
            case 'minecraft:smithing_transform':
                // TODO
                break;
            case 'minecraft:smithing_trim':
                // TODO
                break;
            case 'minecraft:smoking':
                // TODO
                break;
            case 'opolisutilities:catalogue':
                // TODO
                break;
            case 'opolisutilities:cloche':
                // TODO
                break;
            case 'opolisutilities:drying_table':
                // TODO
                break;
            case 'opolisutilities:fluid_generator':
                // TODO
                break;
            case 'opolisutilities:resource_generator':
                // TODO
                break;
            case 'opolisutilities:soaking_table':
                // TODO
                break;
            case 'opolisutilities:speed_upgrades':
                // TODO
                break;
            case 'opolisutilities:summoning_block':
                // TODO
                break;
            case 'replication:matter_value':
                // TODO
                break;
            case 'rftoolsutility:spawner':
                // TODO
                break;
            case 'rftoolsutility:syringe':
                // TODO
                break;
            case 'sfm:disk_reset':
                // TODO
                break;
            case 'sfm:label_gun_reset':
                // TODO
                break;
            case 'sfm:printing_press':
                // TODO
                break;
            case 'stellaris:fuel_refinery':
                // TODO
                break;
            case 'stellaris:rocket_station':
                // TODO
                break;
            case 'stellaris:water_seperator':
                // TODO
                break;
            case 'storagedrawers:add_detached_upgrade':
                // TODO
                break;
            case 'storagedrawers:add_upgrade':
                // TODO
                break;
            case 'storagedrawers:keyring':
                // TODO
                break;
            case 'storagedrawers:personal_key_cycle':
                // TODO
                break;
            case 'storagedrawers:remote_group_upgrade':
                // TODO
                break;
            case 'strainers:shaped_tag_output':
                // TODO
                break;
            case 'strainers:strainer':
                // TODO
                break;
            */
            default:
                if ($this->silent) {
                    return null;
                }
                throw new \RuntimeException('Unknown recipe-type: ' . $rawRecipe->type);
        }

        /** @phpstan-ignore booleanNot.alwaysFalse (extra safe-guard) */
        if (!$output) {
            throw new \RuntimeException('Broken recipe: ' . $rawRecipe->id);
        }

        if (count($input) === 1 && count($output) === 1 && $input[0]->id === $output[0]->id && $input[0]->count === $output[0]->count) {
            return null;
        }

        $recipe = (object)[
            'id' => $rawRecipe->id,
            'type' => $rawRecipe->type,
            'output' => $output,
            'input' => $input,
        ];
        return $recipe;
    }

    public function run(): void
    {
        $this->copyJson();

        /** @var array<string, list<Recipe>> $recipes */
        $recipes = [];
        $tried = 0;
        $ok = 0;
        $failed = 0;
        foreach (self::rawRecipes($this->dataPath) as $rawRecipe) {
            try {
                $tried++;
                $recipe = $this->parseRecipe($rawRecipe);
            } catch (\Throwable $e) {
                $failed++;
                print_r($rawRecipe);
                $recipe = null;
                echo $e, PHP_EOL;
            }
            if ($recipe) {
                $ok++;
                foreach ($recipe->output as $output) {
                    $recipes[$output->id][] = $recipe;
                }
            }
        }
        $procent = floor(100 * $ok / $tried);
        $missing = $tried - $ok;
        $skipped = $missing - $failed;
        echo "Parsed {$ok} of {$tried} Recipes [{$procent}%]";
        echo $skipped ? " {$skipped} skipped" : '';
        echo $failed ? " {$failed} failed" : '';
        echo PHP_EOL;

        foreach (self::rawPlayerInventory($this->dataPath) as $item) {
            $this->itemMapAdd('player', $item->id, $item->count);
        }

        foreach ($this->containerFiles as $fileName) {
            try {
                $container = $this->rawContainers($fileName);
            } catch (\JsonException $e) {
                echo $e;
                continue;
            }

            foreach ($container->items as $item) {
                $this->itemMapAdd(strtr($fileName, ['.json' => '', '_' => ' ']), $item->id, $item->count);
            }
        }

        $this->save($recipes);
    }

    /**
     * @param array<string, list<Recipe>> $recipes
     */
    private function save(array $recipes): void
    {
        ksort($this->itemMap);
        foreach (array_keys($this->itemMap) as $itemNameSpace) {
            ksort($this->itemMap[$itemNameSpace]);
        }

        file_put_contents($this->dataPath . '/recipes.json', json_encode($recipes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        file_put_contents($this->dataPath . '/itemMap.json', json_encode($this->itemMap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        file_put_contents($this->dataPath . '/items.json', json_encode(array_map('array_keys', $this->itemMap), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, list<Recipe>>
     */
    public static function recipes(string $dataDir): array
    {
        /**
         * @var array<string, list<Recipe>> $recipes
         */
        $recipes = (array)json_decode(
            file_get_contents($dataDir . '/recipes.json') ?: throw new \RuntimeException('empty recipes'),
            flags: JSON_THROW_ON_ERROR
        );
        return $recipes;
    }
}