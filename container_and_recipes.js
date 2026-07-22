const Capabilities = Java.loadClass('net.neoforged.neoforge.capabilities.Capabilities');

function extractItems(inventory) {
    let itemsList = [];
    let slotCount = inventory.getSlots();

    for (let i = 0; i < slotCount; i++) {
        let item = inventory.getStackInSlot(i);
        if (!item.empty) {
            itemsList.push({
                slot: i,
                id: item.id.toString(),
                count: item.count
            });
        }
    }
    return itemsList;
}

// Helper function to dump the player's inventory to disk
function dumpPlayerInventory(player) {
    let items = extractItems(player.inventory);
    JsonIO.write(
        'kubejs/exported/player_inventory.json',
        {
            player_name: player.username.toString(),
            uuid: player.uuid.toString(),
            items: items
        }
    );
}

ServerEvents.commandRegistry(
    event => {
        const {commands: Commands} = event;

        event.register(
            Commands.literal('rexport')
                .requires(src => src.hasPermission(2))
                .executes(
                    ctx => {
                        let server = ctx.getSource().getServer();
                        let recipeManager = server.getRecipeManager();
                        let registryAccess = server.registryAccess();
                        let allRecipes = recipeManager.getRecipes();

                        let JsonOpsClass = Java.loadClass('com.mojang.serialization.JsonOps');
                        let RegistryOpsClass = Java.loadClass('net.minecraft.resources.RegistryOps');
                        let registryOpsInstance = RegistryOpsClass.create(JsonOpsClass.INSTANCE, registryAccess);
                        let BuiltInRegistries = Java.loadClass('net.minecraft.core.registries.BuiltInRegistries');

                        let dumpedRecipes = [];

                        let getCodec = (recipeObj) => {
                            try {
                                let serializer = recipeObj.serializer || (recipeObj.getSerializer ? recipeObj.getSerializer() : null);
                                if (!serializer) return null;

                                let codec = (typeof serializer.codec === 'function') ? serializer.codec() : serializer.codec;
                                if (!codec) return null;

                                if (typeof codec.codec === 'function' && typeof codec.encodeStart !== 'function') {
                                    return codec.codec();
                                }
                                return codec;
                            } catch (e) {
                            }
                            return null;
                        };

                        allRecipes.forEach(
                            recipeHolder => {
                                let recipeId = recipeHolder.id ? recipeHolder.id().toString() : recipeHolder.getId().toString();
                                let recipeObj = recipeHolder.value ? recipeHolder.value() : recipeHolder;
                                let recipeType = 'unknown';
                                try {
                                    let serializer = recipeObj.serializer || (recipeObj.getSerializer ? recipeObj.getSerializer() : null);
                                    if (serializer && BuiltInRegistries.RECIPE_SERIALIZER) {
                                        let serializerId = BuiltInRegistries.RECIPE_SERIALIZER.getKey(serializer);
                                        if (serializerId) {
                                            recipeType = serializerId.toString();
                                        }
                                    }
                                } catch (e) {}

                                // Fallback if serializer key fails
                                if (recipeType === 'unknown' && recipeObj.getType) {
                                    recipeType = String(recipeObj.getType());
                                }

                                let parsedJson = null;
                                let errors = [];

                                // 1. Try KubeJS built-in json getter
                                try {
                                    if (typeof recipeObj.toJson === 'function') {
                                        parsedJson = JSON.parse(recipeObj.toJson().toString());
                                    } else if (recipeHolder.json) {
                                        parsedJson = JSON.parse(recipeHolder.json.toString());
                                    } else if (recipeObj.json) {
                                        parsedJson = JSON.parse(recipeObj.json.toString());
                                    }

                                    // Fallback to Mojang Codec with RegistryOps
                                    if (!parsedJson) {
                                        let codec = getCodec(recipeObj);
                                        if (codec && typeof codec.encodeStart === 'function') {
                                            let result = codec.encodeStart(registryOpsInstance, recipeObj);
                                            if (result) {
                                                let jsonElement = result.resultOrPartial().orElse(null);
                                                if (jsonElement) {
                                                    parsedJson = JSON.parse(jsonElement.toString());
                                                }
                                            }
                                        }
                                    }
                                } catch (e) {
                                    errors.push((e && e.message) ? String(e.message) : String(e))
                                }

                                // 2. Fallback: Serialize using Minecraft's GSON / RecipeSerializer if json string was empty
                                if (!parsedJson) {
                                    try {
                                        if (recipeObj.getResultItem) {
                                            errors.push('Failed to serialize ' + recipeObj.getResultItem(registryAccess).id.toString());
                                        } else {
                                            errors.push('Failed to serialize.');
                                        }
                                    } catch (e) {
                                        errors.push((e && e.message) ? String(e.message) : String(e))
                                    }
                                }

                                dumpedRecipes.push(
                                    {
                                        id: recipeId,
                                        type: recipeType,
                                        json: parsedJson,
                                        errors: errors
                                    }
                                );
                            }
                        );

                        JsonIO.write(
                            'kubejs/exported/all_recipes_dump.json',
                            {
                                total_recipes: dumpedRecipes.length,
                                recipes: dumpedRecipes
                            }
                        );

                        console.log(`[Recipe Dump] Successfully exported ${dumpedRecipes.length} recipes!`);

                        let remainders = {};

                        try {
                            let BuiltInRegistries = Java.loadClass('net.minecraft.core.registries.BuiltInRegistries');
                            let itemRegistry = BuiltInRegistries.ITEM;

                            itemRegistry.entrySet().forEach(entry => {
                                let itemId = entry.getKey().location().toString();
                                let stack = Item.of(itemId);

                                // Fetch remainder directly from the Item or ItemStack
                                if (stack && !stack.empty) {
                                    let remainder = null;

                                    // KubeJS / Native Item methods for remainder
                                    if (typeof stack.getCraftingRemainder === 'function') {
                                        remainder = stack.getCraftingRemainder();
                                    } else if (stack.getItem && typeof stack.getItem().getCraftingRemainder === 'function') {
                                        remainder = stack.getItem().getCraftingRemainder();
                                    } else if (stack.hasCraftingRemainingItem && stack.hasCraftingRemainingItem()) {
                                        remainder = stack.getCraftingRemainingItem();
                                    }

                                    // Extract ID if a valid remainder stack/item exists
                                    if (remainder && !remainder.empty) {
                                        let remainderId = remainder.id ? remainder.id.toString() : (remainder.getItem ? remainder.getItem().arch$registryName().toString() : null);

                                        // Ignore self-referencing remainders or invalid air items
                                        if (remainderId && remainderId !== 'minecraft:air' && remainderId !== itemId) {
                                            remainders[itemId] = remainderId;
                                        }
                                    }
                                }
                            });

                            JsonIO.write('kubejs/exported/item_remainders.json', remainders);
                            console.log(`[Exporter] Successfully exported ${Object.keys(remainders).length} crafting remainders!`);
                        } catch (e) {
                            console.error('Failed to export remainders: ' + e);
                        }

                        let executor = ctx.getSource().getPlayer();
                        if (executor) {
                            dumpPlayerInventory(executor);
                        }

                        // Export item tags dynamically inside recipes event where item registry is ready
                        try {
                            let tagsDump = {};

                            // Load Vanilla BuiltInRegistries class
                            let BuiltInRegistries = Java.loadClass('net.minecraft.core.registries.BuiltInRegistries');
                            let itemRegistry = BuiltInRegistries.ITEM;

                            // Iterate through every item in the registry
                            itemRegistry.entrySet().forEach(entry => {
                                let itemId = entry.getKey().location().toString();
                                let stack = Item.of(itemId);

                                if (stack && stack.getTags) {
                                    stack.getTags().forEach(tagLoc => {
                                        // Compatible with both TagKey and ResourceLocation types
                                        let tagStr = tagLoc.location ? tagLoc.location().toString() : tagLoc.toString();
                                        let tagId = '#' + tagStr;

                                        if (!tagsDump[tagId]) {
                                            tagsDump[tagId] = [];
                                        }
                                        if (!tagsDump[tagId].includes(itemId)) {
                                            tagsDump[tagId].push(itemId);
                                        }
                                    });
                                }
                            });

                            JsonIO.write('kubejs/exported/item_tags.json', tagsDump);
                            console.log(`[Exporter] Exported ${Object.keys(tagsDump).length} item tags!`);
                        } catch (e) {
                            console.error('Failed to export tags: ' + e);
                        }
                    }
                )
        )
    }
);

BlockEvents.rightClicked(
    event => {
        const {block, player, level} = event;

        // Always update player inventory on click
        dumpPlayerInventory(player);

        let inventory = level.getCapability(Capabilities.ItemHandler.BLOCK, block.pos, null);
        if (!inventory || inventory.getSlots() === 0) return;

        // Format file name cleanly: "dimension_x_y_z.json"
        let dim = level.dimension.toString().replace(':', '_');
        let pos = block.pos;
        let fileName = `kubejs/exported/containers/${dim}_${pos.x}_${pos.y}_${pos.z}.json`;

        // Write container contents to disk
        JsonIO.write(
            fileName,
            {
                block_id: block.id.toString(),
                dimension: level.dimension.toString(),
                coordinates: {x: pos.x, y: pos.y, z: pos.z},
                items: extractItems(inventory)
            }
        );
    }
);
