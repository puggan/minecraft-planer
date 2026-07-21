<?php

use Puggan\MinecraftPlaner\McConfig;

require __DIR__ . '/vendor/autoload.php';

(static function () {
    McConfig::installScript(__DIR__);
})();