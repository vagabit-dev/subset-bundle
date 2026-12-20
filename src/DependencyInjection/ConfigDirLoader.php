<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\DependencyInjection;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Yaml\Yaml;

final class ConfigDirLoader
{
    /**
     * @param array<string, array<string, mixed>> $dumps
     * @param array<string, array<string, mixed>> $profiles
     *
     * @return array{dumps: array<string, array<string, mixed>>, profiles: array<string, array<string, mixed>>}
     */
    public function load(string $directory, array $dumps, array $profiles, ContainerBuilder $container): array
    {
        $resourceDirectory = is_dir($directory) ? $directory : dirname($directory);
        if (is_dir($resourceDirectory)) {
            $container->addResource(new DirectoryResource($resourceDirectory));
        }
        if (!is_dir($directory)) {
            return ['dumps' => $dumps, 'profiles' => $profiles];
        }

        $this->loadDumps($directory.'/dumps', $dumps);
        $this->loadProfiles($directory.'/anonymization', $profiles);

        return ['dumps' => $dumps, 'profiles' => $profiles];
    }

    /** @param array<string, array<string, mixed>> $dumps */
    private function loadDumps(string $directory, array &$dumps): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $files = glob($directory.'/*.yaml') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $name = basename($file, '.yaml');
            if (array_key_exists($name, $dumps)) {
                throw new \InvalidArgumentException(sprintf('Dump "%s" is configured both in simple config and in "%s".', $name, $file));
            }

            try {
                $dump = (new Configuration())->processDumpFile($name, $this->parseYaml($file));
            } catch (\Throwable $exception) {
                throw new \InvalidArgumentException(sprintf('Invalid dump configuration in "%s": %s', $file, $exception->getMessage()), 0, $exception);
            }

            $dumps[$name] = $dump;
        }
    }

    /** @param array<string, array<string, mixed>> $profiles */
    private function loadProfiles(string $directory, array &$profiles): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'yaml' || str_ends_with($file->getFilename(), '.pending.yaml')) {
                continue;
            }
            if (in_array('pending', explode(DIRECTORY_SEPARATOR, $file->getPath()), true)) {
                continue;
            }
            $files[] = $file->getPathname();
        }
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $relative = substr($file, strlen(rtrim($directory, DIRECTORY_SEPARATOR)) + 1);
            $segments = explode(DIRECTORY_SEPARATOR, $relative);
            if (count($segments) < 2) {
                throw new \InvalidArgumentException(sprintf('Profile entity file "%s" must be inside a named profile directory.', $file));
            }
            $profileName = array_shift($segments);

            if ($segments === ['tables.yaml']) {
                try {
                    $tables = Configuration::processTableProfileFile($this->parseYaml($file))['tables'];
                } catch (\Throwable $exception) {
                    throw new \InvalidArgumentException(sprintf('Invalid profile table file "%s": %s', $file, $exception->getMessage()), 0, $exception);
                }

                if (!isset($profiles[$profileName])) {
                    $profiles[$profileName] = [
                        'secret' => null,
                        'default_strategy' => null,
                        'entities' => [],
                        'tables' => [],
                        'source' => 'dir',
                        'directory' => dirname($file),
                    ];
                }
                foreach ($tables as $table => $columns) {
                    foreach (array_keys($profiles[$profileName]['tables'] ?? []) as $existingTable) {
                        if (strcasecmp((string) $existingTable, (string) $table) === 0) {
                            throw new \InvalidArgumentException(sprintf('Table "%s" appears more than once in anonymization profile "%s" ("%s" and "%s").', $table, $profileName, 'simple config', $file));
                        }
                    }
                    $profiles[$profileName]['tables'][$table] = [
                        '__profile_columns' => $columns,
                        '__profile_file' => $file,
                    ];
                }
                $profiles[$profileName]['source'] = 'dir';
                $profiles[$profileName]['directory'] = dirname($file);
                continue;
            }

            try {
                $entity = Configuration::processEntityProfileFile($this->parseYaml($file));
            } catch (\Throwable $exception) {
                throw new \InvalidArgumentException(sprintf('Invalid profile entity file "%s": %s', $file, $exception->getMessage()), 0, $exception);
            }

            $class = $entity['entity'];
            if (!isset($profiles[$profileName])) {
                $profiles[$profileName] = [
                    'secret' => null,
                    'default_strategy' => null,
                    'entities' => [],
                    'tables' => [],
                    'source' => 'dir',
                    'directory' => rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$profileName,
                ];
            }
            $existing = $profiles[$profileName]['entities'][$class] ?? null;
            if ($existing !== null) {
                $existingFile = is_array($existing) ? ($existing['__profile_file'] ?? 'simple config') : 'simple config';
                throw new \InvalidArgumentException(sprintf(
                    'Entity "%s" appears more than once in anonymization profile "%s" ("%s" and "%s").',
                    $class,
                    $profileName,
                    $existingFile,
                    $file,
                ));
            }

            $profiles[$profileName]['entities'][$class] = [
                '__profile_fields' => $entity['fields'],
                '__profile_file' => $file,
            ];
            $profiles[$profileName]['source'] = 'dir';
        }
    }

    /** @return array<string, mixed> */
    private function parseYaml(string $file): array
    {
        try {
            $config = Yaml::parseFile($file, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException(sprintf('Unable to parse YAML: %s', $exception->getMessage()), 0, $exception);
        }

        if (!is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new \InvalidArgumentException(sprintf('YAML file "%s" must contain a mapping.', $file));
        }

        return $config;
    }
}