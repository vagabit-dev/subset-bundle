<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scan;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Yaml\Yaml;
use Vagabit\SubsetBundle\Anonymization\Profile\AnonymizationProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;

final class PendingMerger
{
    public function __construct(
        private readonly ProfileFileLocator $fileLocator,
        private readonly YamlDumper $yamlDumper,
    ) {
    }

    public function merge(string $profileName, AnonymizationProfile $profile, string $target): PendingMergeResult
    {
        if (!in_array($target, ['config', 'dir'], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported profile write target "%s".', $target));
        }

        $updated = [];
        $removedPending = [];
        $remainingPending = [];
        $configFile = $this->fileLocator->configProfileFile();
        $configProfiles = [];
        $configOther = [];
        if ($target === 'config') {
            if ($profile->source === 'dir') {
                throw new \InvalidArgumentException(sprintf('Profile "%s" is loaded from config_dir; --target=config can merge only a profile owned by "%s".', $profileName, $configFile));
            }
            [$configProfiles, $configOther] = $this->readConfigFile($configFile, $profileName);
        }

        foreach ($profile->entities as $class => $entityProfile) {
            $pending = $this->findEntityPendingFile($profileName, $class, $target);
            if ($pending === null || !is_file($pending)) {
                continue;
            }

            if ($target === 'dir') {
                $mainFile = $entityProfile->file;
                if ($mainFile === null || !is_file($mainFile)) {
                    throw new \InvalidArgumentException(sprintf('Cannot merge pending changes for "%s": its entity profile is not owned by a directory file.', $class));
                }
                $document = $this->readYamlMap($mainFile, 'entity profile');
                if (($document['entity'] ?? null) !== $class || !is_array($document['fields'] ?? null)) {
                    throw new \InvalidArgumentException(sprintf('Invalid entity profile file "%s" for "%s".', $mainFile, $class));
                }
                $fields = $document['fields'];
                $pendingDocument = $this->readYamlMap($pending, 'pending entity file');
                $fields = $this->mergeEntityFields($fields, $pendingDocument, $class, $pending);
                $updated[$mainFile] = $this->yamlDumper->entityFile($class, $this->profileFields($fields));
            } else {
                $document = $configProfiles[$profileName] ?? null;
                if (!is_array($document) || !is_array($document['entities'][$class] ?? null)) {
                    throw new \InvalidArgumentException(sprintf('Cannot merge pending changes for "%s": profile "%s" is not owned by "%s".', $class, $profileName, $configFile));
                }
                $pendingDocument = $this->readYamlMap($pending, 'pending entity file');
                $configProfiles[$profileName]['entities'][$class] = $this->mergeEntityFields($document['entities'][$class], $pendingDocument, $class, $pending);
                $updated[$configFile] = '';
            }

            if ($this->hasReviewMarkers($pendingDocument)) {
                $remainingPending[] = $pending;
            } else {
                $removedPending[] = $pending;
            }
        }

        $pendingTableFile = $this->fileLocator->tablePendingFile($profileName, $target);
        if (is_file($pendingTableFile)) {
            if ($target === 'dir') {
                $tableFile = $profile->directory === null ? null : $profile->directory.DIRECTORY_SEPARATOR.'tables.yaml';
                if ($tableFile === null || !is_file($tableFile)) {
                    throw new \InvalidArgumentException(sprintf('Cannot merge table pending file "%s": profile "%s" has no owned tables.yaml file.', $pendingTableFile, $profileName));
                }
                $tableDocument = $this->readYamlMap($tableFile, 'profile table file');
                $tables = $tableDocument['tables'] ?? [];
                if (!is_array($tables)) {
                    throw new \InvalidArgumentException(sprintf('Invalid tables mapping in "%s".', $tableFile));
                }
                $pendingDocument = $this->readYamlMap($pendingTableFile, 'pending table file');
                $this->mergeTables($tables, $pendingDocument, $pendingTableFile);
                $updated[$tableFile] = $this->yamlDumper->tableFile($this->tableProfiles($tables));
            } else {
                if (!is_array($configProfiles[$profileName]['tables'] ?? null)) {
                    throw new \InvalidArgumentException(sprintf('Cannot merge table pending file "%s": profile "%s" is not owned by "%s".', $pendingTableFile, $profileName, $configFile));
                }
                $tables = $configProfiles[$profileName]['tables'];
                $pendingDocument = $this->readYamlMap($pendingTableFile, 'pending table file');
                $this->mergeTables($tables, $pendingDocument, $pendingTableFile);
                $configProfiles[$profileName]['tables'] = $tables;
                $updated[$configFile] = '';
            }

            if ($this->hasReviewMarkers($pendingDocument)) {
                $remainingPending[] = $pendingTableFile;
            } else {
                $removedPending[] = $pendingTableFile;
            }
        }

        if ($target === 'config' && isset($updated[$configFile])) {
            unset($updated[$configFile]);
            $updated[$configFile] = $this->yamlDumper->configFile($configProfiles, $configOther);
        }

        foreach ($updated as $path => $content) {
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Unable to create profile directory "%s".', $directory));
            }
            if (file_put_contents($path, $content) === false) {
                throw new \RuntimeException(sprintf('Unable to write merged profile file "%s".', $path));
            }
        }
        foreach ($removedPending as $path) {
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException(sprintf('Unable to remove merged pending file "%s".', $path));
            }
        }

        return new PendingMergeResult(array_keys($updated), $removedPending, $remainingPending);
    }

    /** @param array<string, mixed> $fields @param array<string, mixed> $pending */
    private function mergeEntityFields(array $fields, array $pending, string $class, string $pendingFile): array
    {
        if (($pending['entity'] ?? null) !== $class) {
            throw new \InvalidArgumentException(sprintf('Pending file "%s" refers to a different entity than "%s".', $pendingFile, $class));
        }
        foreach ($pending['added'] ?? [] as $field => $definition) {
            if (!is_array($definition) || !isset($definition['type'])) {
                throw new \InvalidArgumentException(sprintf('Pending addition "%s::%s" in "%s" must include a type.', $class, $field, $pendingFile));
            }
            $fields[$field] = $definition;
        }
        foreach ($pending['removed'] ?? [] as $field) {
            unset($fields[$field]);
        }
        foreach ($pending['changed'] ?? [] as $field => $change) {
            if (!isset($fields[$field]) || !is_array($change) || !is_string($change['to'] ?? null)) {
                throw new \InvalidArgumentException(sprintf('Pending type change "%s::%s" in "%s" is invalid.', $class, $field, $pendingFile));
            }
            $fields[$field] = $this->changedDefinition($change, $fields[$field]);
        }
        ksort($fields, SORT_STRING);

        return $fields;
    }

    /** @param array<string, mixed> $change @param array<string, mixed> $current @return array<string, mixed> */
    private function changedDefinition(array $change, array $current): array
    {
        $definition = ['type' => $change['to']];
        if (($change['keep'] ?? false) === true) {
            $definition['keep'] = true;
            return $definition;
        }

        $rule = $change['rule'] ?? null;
        if (isset($change['strategy'])) {
            $rule = $change;
        }
        if ($rule === null) {
            $definition['rule'] = null;
            return $definition;
        }
        if (is_string($rule)) {
            $definition['strategy'] = $rule;
            return $definition;
        }
        if (!is_array($rule)) {
            throw new \InvalidArgumentException('A reviewed pending rule must be a strategy name, rule map, keep: true, or null.');
        }
        if (isset($rule['strategy'])) {
            return array_replace($definition, $rule);
        }

        return array_replace($definition, $rule);
    }

    /** @param array<string, mixed> $tables @param array<string, mixed> $pending */
    private function mergeTables(array &$tables, array $pending, string $pendingFile): void
    {
        if (!is_array($pending['tables'] ?? null)) {
            throw new \InvalidArgumentException(sprintf('Pending table file "%s" must contain a tables mapping.', $pendingFile));
        }
        foreach ($pending['tables'] as $table => $changes) {
            if (!is_array($changes)) {
                throw new \InvalidArgumentException(sprintf('Pending changes for table "%s" in "%s" are invalid.', $table, $pendingFile));
            }
            $columns = $tables[$table] ?? [];
            foreach ($changes['added'] ?? [] as $column => $definition) {
                if (!is_array($definition) || !isset($definition['type'])) {
                    throw new \InvalidArgumentException(sprintf('Pending addition "%s.%s" in "%s" must include a type.', $table, $column, $pendingFile));
                }
                $columns[$column] = $definition;
            }
            foreach ($changes['removed'] ?? [] as $column) {
                unset($columns[$column]);
            }
            foreach ($changes['changed'] ?? [] as $column => $change) {
                if (!isset($columns[$column]) || !is_array($change) || !is_string($change['to'] ?? null)) {
                    throw new \InvalidArgumentException(sprintf('Pending type change "%s.%s" in "%s" is invalid.', $table, $column, $pendingFile));
                }
                $columns[$column] = $this->changedDefinition($change, $columns[$column]);
            }
            ksort($columns, SORT_STRING);
            $tables[$table] = $columns;
        }
        ksort($tables, SORT_STRING);
    }

    /** @param array<string, mixed> $document @return array<string, mixed> */
    private function readYamlMap(string $file, string $description): array
    {
        $document = Yaml::parseFile($file);
        if (!is_array($document) || ($document !== [] && array_is_list($document))) {
            throw new \InvalidArgumentException(sprintf('The %s "%s" must contain a YAML mapping.', $description, $file));
        }

        return $document;
    }

    /** @param array<string, mixed> $fields @return array<string, ProfileField> */
    private function profileFields(array $fields): array
    {
        $result = [];
        foreach ($fields as $name => $definition) {
            $result[$name] = ProfileField::fromConfig((string) $name, $definition);
        }

        return $result;
    }

    /** @param array<string, mixed> $tables @return array<string, array<string, ProfileField>> */
    private function tableProfiles(array $tables): array
    {
        $result = [];
        foreach ($tables as $table => $columns) {
            $result[$table] = $this->profileFields($columns);
        }

        return $result;
    }

    private function hasReviewMarkers(array $value): bool
    {
        foreach ($value as $key => $child) {
            if ($key === 'rule' && $child === null) {
                return true;
            }
            if (is_array($child) && $this->hasReviewMarkers($child)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{array<string, array<string, mixed>>, array<string, mixed>} */
    private function readConfigFile(string $file, string $profileName): array
    {
        if (!is_file($file)) {
            throw new \InvalidArgumentException(sprintf('Cannot merge profile "%s": owned config file "%s" does not exist.', $profileName, $file));
        }
        $data = $this->readYamlMap($file, 'anonymization config file');
        $otherConfig = $data['vagabit_subset'] ?? null;
        if (!is_array($otherConfig) || !is_array($otherConfig['anonymization_profiles'] ?? null)) {
            throw new \InvalidArgumentException(sprintf('Cannot merge profile "%s": "%s" does not define vagabit_subset.anonymization_profiles.', $profileName, $file));
        }
        $profiles = $otherConfig['anonymization_profiles'];
        if (!isset($profiles[$profileName]) || !is_array($profiles[$profileName])) {
            throw new \InvalidArgumentException(sprintf('Cannot merge profile "%s": it is not owned by "%s".', $profileName, $file));
        }
        unset($otherConfig['anonymization_profiles']);
        return [$profiles, $otherConfig];
    }

    private function findEntityPendingFile(string $profile, string $class, string $target): ?string
    {
        $directory = $this->fileLocator->pendingDirectory($profile, $target);
        if (!is_dir($directory)) {
            return null;
        }
        $matches = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.pending.yaml')) {
                continue;
            }
            $document = $this->readYamlMap($file->getPathname(), 'pending entity file');
            if (($document['entity'] ?? null) === $class) {
                $matches[] = $file->getPathname();
            }
        }
        if (count($matches) > 1) {
            throw new \InvalidArgumentException(sprintf('More than one pending file exists for entity "%s" in profile "%s": %s.', $class, $profile, implode(', ', $matches)));
        }

        return $matches[0] ?? null;
    }
}