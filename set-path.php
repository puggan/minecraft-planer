<?php

use Puggan\MinecraftPlaner\McConfig;

require __DIR__ . '/vendor/autoload.php';

(static function (?string $path) {
    if(McConfig::setPath($path ?? '', __DIR__)) {
        echo '[OK] Script is installed', PHP_EOL;
    } else {
        echo '[Error] Script is missing', PHP_EOL;
    }
})($argv[1] ?? null);
