<?php

namespace Puggan\MinecraftPlaner;

/**
 * @phpstan-type ConfigObject object{
 *     path?: string|mixed,
 * }
 */
class McConfig
{
    /**
     * @return \stdClass&ConfigObject
     */
    static function loadConfig(string $projectDir): \stdClass
    {
        $configPath = $projectDir . '/config.json';
        if (!$projectDir || !is_file($configPath)) {
            throw new \RuntimeException('missing config-file ./config.json');
        }
        /** @var \stdClass&ConfigObject $config */
        $config = json_decode(
            file_get_contents($configPath) ?: throw new \RuntimeException('empty config-file'),
            flags: JSON_THROW_ON_ERROR
        ) ?: new \stdClass();
        return $config;
    }

    /**
     * @param ConfigObject $config
     */
    public static function path(object $config): string
    {
        if (empty($config->path) || !is_string($config->path) || !is_dir($config->path) || !is_dir($config->path . '/kubejs/exported/containers')) {
            throw new \RuntimeException('invalid path in ./config.json');
        }
        if (!is_file($config->path . '/kubejs/exported/all_recipes_dump.json')) {
            throw new \RuntimeException('all_recipes_dump.json not found');
        }
        return $config->path;
    }
}