<?php

/**
 * @param list<string> $parameters
 */

use Puggan\MinecraftPlaner\McPlan;

(static function (?string $action, array $parameters) {
    if (!$action) {
        throw new \RuntimeException('Missing action');
    }

    $plan = new McPlan(__DIR__, null);

    switch ($action) {
        case 'checkout':
            $plan->checkout($parameters[0]);
            break;
        default:
            throw new \RuntimeException('Unknown action: ' . $action);
    }
})($argv[1] ?? null, array_slice($argv ?? [], 2));