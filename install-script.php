<?php

(static function () {
    $configPath = './config.json';
    if (!is_file($configPath)) {
        throw new \RuntimeException('missing config-file ./config.json');
    }
    /** @var ?object{path?: string|mixed} $config */
    $config = json_decode(
        file_get_contents($configPath) ?: throw new \RuntimeException('empty config-file'),
        flags: JSON_THROW_ON_ERROR
    );
    if (empty($config->path) || !is_string($config->path) || !is_dir($config->path) || !is_dir($config->path . '/kubejs/server_scripts')) {
        throw new \RuntimeException('invalid path in ./config.json');
    }

    $containerPath = $config->path . '/kubejs/exported/containers';
    if (!is_dir($containerPath)) {
        mkdir($config->path . '/kubejs/exported/containers', 0755, true);
    }

    copy('./container_and_recipes.js', $config->path . '/kubejs/server_scripts/container_and_recipes.js');
})();