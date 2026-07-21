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

ServerEvents.recipes(
    event => {
        let dumpedRecipes = [];
        let remainders = {};

        event.forEachRecipe(
            {},
            recipe => {
                try {
                    dumpedRecipes.push(
                        {
                            id: recipe.getId().toString(),
                            type: recipe.getType().toString(),
                            json: JSON.parse(recipe.json.toString()),
                        }
                    );
                } catch (e) {
                    dumpedRecipes.push(
                        {
                            id: recipe.getId().toString(),
                            type: recipe.getType().toString(),
                            raw: String(recipe),
                            error: (e && e.message) ? String(e.message) : String(e)
                        }
                    );
                }

                try {
                    // B. Capture Item Crafting Remainders (e.g. buckets, bottles)
                    let ingredients = recipe.getOriginalRecipeIngredients();
                    if (ingredients) {
                        ingredients.forEach(
                            ingredients => {
                                ingredients.getItemStacks().forEach(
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
