<?php

use Puggan\MinecraftPlaner\McCache;

require __DIR__ . '/vendor/autoload.php';

(static function (bool $silent): void {
    new McCache($silent, __DIR__)->run();
})(!empty($argv[1]));