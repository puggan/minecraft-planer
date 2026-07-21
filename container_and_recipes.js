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

// =================================================================
// 1. ONE-TIME RECIPE DUMP (Runs once when world/server loads)
// =================================================================
ServerEvents.recipes(
    event => {
        let dumpedRecipes = [];

        // Loop through every recipe currently registered in the game
        event.forEachRecipe(
            {},
            recipe => {
                try {
                    dumpedRecipes.push({
                        id: recipe.getId().toString(),
                        type: recipe.getType().toString(),
                        // Converts internal recipe structure to clean JSON object
                        json: JSON.parse(recipe.getOriginalRecipeResult() || recipe.json.toString())
                    });
                } catch (e) {
                    // Fallback for custom or strangely structured mod recipes
                    dumpedRecipes.push(
                        {
                            id: recipe.getId().toString(),
                            type: recipe.getType().toString(),
                            raw: recipe.toString()
                        }
                    );
                }
            }
        );

        // Exports all recipes into ONE single file on startup
        JsonIO.write(
            'kubejs/exported/all_recipes_dump.json',
            {
                total_recipes: dumpedRecipes.length,
                recipes: dumpedRecipes
            }
        );

        console.log(`[Recipe Dump] Successfully exported ${dumpedRecipes.length} recipes to kubejs/exported/all_recipes_dump.json`);
    }
);


// =================================================================
// 2. CONTAINER EXPORTER (Runs every time you open/right-click a block)
// =================================================================

BlockEvents.rightClicked(
    event => {
        const { block, player, level } = event;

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
                coordinates: { x: pos.x, y: pos.y, z: pos.z },
                items: extractItems(inventory)
            }
        );
    }
);
