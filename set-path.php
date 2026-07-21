<?php

(static function (?string $path) {
    $configPath = './config.json';
    if (is_file($configPath)) {
        /** @var ?(\stdClass&object{path?: string|mixed}) $config */
        $config = json_decode(
            file_get_contents($configPath) ?: throw new \RuntimeException('empty config-file'),
            flags: JSON_THROW_ON_ERROR
        );
    }
    if (empty($config)) {
        $config = (object)[];
    }
    if (!$path) {
        throw new \RuntimeException('missing required param path');
    }
    $path = realpath($path) ?: throw new \RuntimeException('invalid path');
    echo 'Testing path: ', json_encode($path, JSON_UNESCAPED_SLASHES), PHP_EOL;
    if (!is_dir($path) && is_file($path)) {
        $path = dirname($path);
    }
    if (!is_dir($path)) {
        throw new \RuntimeException('invalid path');
    }

    $pathTests = [
        '',
        '/minecraft',
        '/../',
        '/../..',
    ];
    $mcPath = null;
    foreach ($pathTests as $pathTest) {
        $testMainPath = $path . $pathTest;
        if (is_dir($testMainPath) && is_dir($testMainPath . '/kubejs/server_scripts')) {
            $mcPath = $testMainPath;
            break;
        }
    }

    if (!$mcPath) {
        throw new \RuntimeException('invalid path, no subfolder kubejs/server_scripts');
    }
    echo '[OK] MC path found: ', json_encode($mcPath, JSON_UNESCAPED_SLASHES), PHP_EOL;
    $mcRealPath = realpath($mcPath);
    echo '[OK] MC real path: ', json_encode($mcRealPath, JSON_UNESCAPED_SLASHES), PHP_EOL;

    $config->path = $mcPath;
    file_put_contents($configPath, json_encode($config, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL);

    if (is_file($configPath . '/kubejs/server_scripts/container_and_recipes.js')) {
        echo '[OK] Script is installed', PHP_EOL;
    } else {
        echo '[Error] Script is missing', PHP_EOL;
    }
})($argv[1] ?? null);
