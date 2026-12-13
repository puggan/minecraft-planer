<?php

/**
 * @param list<string> $parameters
 */

use Puggan\MinecraftPlaner\McCache;
use Puggan\MinecraftPlaner\McPlan;

require __DIR__ . '/vendor/autoload.php';

(static function (?string $action, array $parameters) {
    $plan = new McPlan(__DIR__, null);

    switch ($action ?? 'status') {
        case 'checkout':
            if (!isset($parameters[0])) {
                throw new \RuntimeException('Missing parameter plan-name for checkout');
            }
            $plan->checkout($parameters[0])->status();
            break;

        case 'copy':
        case 'sync':
            (new McCache(true, __DIR__))->copyJson();
            break;

        case 'status':
            $plan->status();
            break;

        case 't':
        case 'tree':
            $plan->tree();
            break;

        case 'clear':
            $plan->clear($parameters[0] ?? null);
            $plan->status();
            break;

        case 'g':
        case 'goal':
            if (count($parameters) % 2) {
                throw new \RuntimeException('Invalid parameter count');
            }
            foreach (array_chunk($parameters, 2) as $parameterPair) {
                $itemId = $parameterPair[1];
                if (!preg_match('#^(?<sign>[+-]?)(?<count>\d+)$#', trim($parameterPair[0]), $matches)) {
                    throw new \RuntimeException('Invalid goal count');
                }
                switch ($matches['sign']) {
                    case '+':
                        $plan->modifyGoal((int)$matches['count'], $itemId);
                        break;

                    case '-':
                        $plan->modifyGoal(-(int)$matches['count'], $itemId);
                        break;

                    default:
                        $plan->setGoal((int)$matches['count'], $itemId);
                        break;
                }
            }

            $plan->status();
            break;

        case 'c':
        case 'craft':
            if (!isset($parameters[0])) {
                throw new \RuntimeException('Missing parameter item-id for craft');
            }
            if (!preg_match('#^(?<sign>[+-]?)(?<count>\d+)$#', trim($parameters[0]), $matches)) {
                if (!isset($parameters[1]) || $parameters[1] === '?') {
                    $plan->listCraft($parameters[0]);
                    break;
                }
                $plan->setCraft($parameters[0], null, $parameters[1]);
                $plan->status();
                break;
            }
            if (!isset($parameters[1])) {
                throw new \RuntimeException('Missing parameter item-id for craft');
            }
            if (!$matches['sign']) {
                $plan->setCraft($parameters[1], (int)$matches['count'], $parameters[2] ?? null);
            } else {
                $plan->modifyCraft($parameters[1], (int)$matches['count'], $parameters[2] ?? null);
            }
            $plan->status();
            break;

        case 'tag':
            if (!isset($parameters[0])) {
                throw new \RuntimeException('Missing parameter tag-id or "auto"');
            }
            if (isset($parameters[1])) {
                $plan->setTag($parameters[0], $parameters[1]);
                $plan->status();
                break;
            }
            if ($parameters[0] === 'auto') {
                $plan->autoTags($parameters[0]);
                break;
            }
            $plan->listTag($parameters[0]);
            $plan->listCraft($parameters[0]);
            break;

        case 'f':
        case 'favo':
        case 'favorites':
            if (!isset($parameters[0]) || $parameters[0] === 'auto') {
                $plan->autoApplyFavorites();
                break;
            }
            if ($parameters[0] === 'save') {
                $plan->favoritesSave();
                break;
            }

            $favoritesPlan = new McPlan(__DIR__, $parameters[0]);
            if (!$favoritesPlan->goals && !$favoritesPlan->tagMap && !$favoritesPlan->crafting) {
                throw new \RuntimeException('Unknown plan');
            }
            $plan->autoApplyFavorites($favoritesPlan);
            break;

        case 'items':
            if (!isset($parameters[0])) {
                print_r($plan->items);
                break;
            }
            if (!preg_match('#^(?<sign>[+-]?)(?<count>\d+)$#', trim($parameters[0]), $matches)) {
                $count = 1e9;
                $item = $parameters[0];
            } elseif (isset($parameters[1])) {
                $count = (int)$parameters[0];
                $item = $parameters[1];
            } else {
                print_r($plan->items);
                break;
            }
            $plan->addItem($item, $count);
            break;

        default:
            throw new \RuntimeException('Unknown action: ' . $action);
    }
})($argv[1] ?? null, array_slice($argv ?? [], 2));