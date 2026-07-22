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

                        let dumpedRecipes = [];
                        let remainders = {};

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
                                let recipeType = recipeObj.getType ? String(recipeObj.getType()) : 'unknown';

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

                                // Capture Crafting Remainders
                                try {
                                    let ingredients = recipeObj.getIngredients ? recipeObj.getIngredients() : null;
                                    if (ingredients) {
                                        ingredients.forEach(
                                            ing => {
                                                ing.getItems().forEach(
                                                    stack => {
                                                        if (!stack.empty) {
                                                            let remainder = stack.getCraftingRemainder();
                                                            if (remainder && !remainder.empty) {
                                                                remainders[stack.id.toString()] = remainder.id.toString();
                                                            }
                                                        }
                                                    }
                                                );
                                            }
                                        );
                                    }
                                } catch (e) {
                                    // Ignored for non-standard ingredients
                                    console.error('Failed parse ingredients remainders');
                                }
                            }
                        );

                        JsonIO.write(
                            'kubejs/exported/all_recipes_dump.json',
                            {
                                total_recipes: dumpedRecipes.length,
                                recipes: dumpedRecipes
                            }
                        );

                        JsonIO.write('kubejs/exported/item_remainders.json', remainders);

                        console.log(`[Recipe Dump] Successfully exported ${dumpedRecipes.length} recipes!`);

                        let executor = ctx.getSource().getPlayer();
                        if (executor) {
                            dumpPlayerInventory(executor);
                        }

                        // Export item tags dynamically inside recipes event where item registry is ready
                        try {
                            let tagsDump = {};

                            // Iterate over all registered item IDs and map their tags
                            Item.getItemTypes().forEach(
                                item => {
                                    let itemId = item.arch$registryName().toString();
                                    let stack = Item.of(itemId);

                                    stack.getTags().forEach(
                                        tagLoc => {
                                            let tagId = '#' + tagLoc.toString();
                                            if (!tagsDump[tagId]) {
                                                tagsDump[tagId] = [];
                                            }
                                            if (!tagsDump[tagId].includes(itemId)) {
                                                tagsDump[tagId].push(itemId);
                                            }
                                        }
                                    );
                                }
                            );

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
