<?php

/**
 * @param string $needles
 * @param list<string> $haystack
 * @return list<string>
 */
function nameMatches(string $needles, array $haystack): array
{
    $matches = [];
    $nameParts = array_filter(explode('*', $needles));
    foreach ($haystack as $item) {
        foreach ($nameParts as $namePart) {
            if (!str_contains($item, $namePart)) {
                continue 2;
            }
        }
        $matches[] = $item;
    }
    return $matches;
}

(static function (?string $search1, ?string $search2): void {
    if (!is_file('./data/items.json')) {
        throw new \RuntimeException('missing data/items.json');
    }
    /** @var array<string, list<string>> $items */
    $items = json_decode(
        file_get_contents('./data/items.json') ?: throw new \RuntimeException('empty items-file'),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    if (!$search2) {
        $searchMod = null;
        $searchItem = $search1;

        if ($search1 && str_contains($search1, ':')) {
            $nameParts = explode(':', $search1, 2);
            $searchMod = $nameParts[0];
            $searchItem = $nameParts[1];
        } elseif ($search1 && str_starts_with($search1, '@')) {
            $searchMod = substr($search1, 1);
            $searchItem = '*';
        }
    } else {
        $searchMod = $search1;
        $searchItem = $search2;
    }

    if (!$searchItem) {
        throw new \RuntimeException('nothing to search for');
    }

    if ($searchMod && str_starts_with($searchMod, '@')) {
        $searchMod = substr($searchMod, 1);
    }

    if ($searchMod) {
        if (isset($items[$searchMod])) {
            $filteredMods = [$searchMod => $items[$searchMod]];
        } else {
            $matchingMods = nameMatches($searchMod, array_keys($items));
            if (!$matchingMods) {
                throw new \RuntimeException('Mod not found: ' . $searchMod);
            }
            $filteredMods = [];
            foreach ($matchingMods as $modId) {
                $filteredMods[$modId] = $items[$modId];
            }
        }
    } else {
        $filteredMods = $items;
    }

    foreach ($filteredMods as $modId => $items) {
        $matchingInMod = nameMatches($searchItem, $items);
        foreach ($matchingInMod as $item) {
            echo $modId, ':', $item, PHP_EOL;
        }
    }
})($argv[1] ?? null, $argv[2] ?? null);