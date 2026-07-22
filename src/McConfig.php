<?php

namespace Puggan\MinecraftPlaner;

/**
 * @phpstan-type ConfigObject object{
 *     path?: string|mixed,
 *     plan?: string,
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
    static function saveConfig(string $projectDir, object $config): void
    {
        file_put_contents($projectDir . '/config.json', json_encode($config, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL);
    }


    /**
     * @param ConfigObject $config
     */
    public static function path(object $config, bool $allowMissingJson = false): string
    {
        if (empty($config->path) || !is_string($config->path) || !is_dir($config->path) || !is_dir($config->path . '/kubejs/exported/containers')) {
            throw new \RuntimeException('invalid path in ./config.json');
        }
        if (!$allowMissingJson && !is_file($config->path . '/kubejs/exported/all_recipes_dump.json')) {
            throw new \RuntimeException('all_recipes_dump.json not found');
        }
        return $config->path;
    }

    public static function setPath(string $newPath, string $projectDir): bool
    {
        if (!$newPath) {
            throw new \RuntimeException('missing required param path');
        }

        try {
            $config = self::loadConfig($projectDir);
        } catch (\RuntimeException) {
            /** @var \stdClass&ConfigObject $config */
            $config = new \stdClass();
        }

        $path = realpath($newPath) ?: throw new \RuntimeException('invalid path');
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
        self::saveConfig($projectDir, $config);

        return is_file($mcPath . '/kubejs/server_scripts/container_and_recipes.js');
    }

    public static function installScript(string $projectDir): void
    {
        $mcPath = self::path(self::loadConfig($projectDir), true);

        $containerPath = $mcPath . '/kubejs/exported/containers';
        if (!is_dir($containerPath)) {
            mkdir($containerPath, 0755, true);
        }

        copy('./container_and_recipes.js', $mcPath . '/kubejs/server_scripts/container_and_recipes.js');
    }
}