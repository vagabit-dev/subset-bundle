<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scan;

use Symfony\Component\Yaml\Yaml;
use Vagabit\SubsetBundle\Anonymization\Profile\AnonymizationProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;
use Vagabit\SubsetBundle\Anonymization\Validation\ValidationReport;

final class ProfileWriter
{
    public function __construct(
        private readonly ProfileFileLocator $fileLocator,
        private readonly YamlDumper $yamlDumper,
        private readonly PendingGenerator $pendingGenerator,
    ) {
    }

    public function generate(string $profileName, ?AnonymizationProfile $profile, AnonymizationScope $scope, string $target, ?ValidationReport $report = null): ScanResult
    {
        if (!in_array($target, ['config', 'dir'], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported profile write target "%s".', $target));
        }

        $files = [];
        $deleteFiles = [];
        $classes = array_values(array_unique(array_merge(array_keys($profile?->entities ?? []), array_keys($scope->entities))));
        sort($classes, SORT_STRING);
        $configEntities = [];

        foreach ($scope->entities as $class => $scopedEntity) {
            $entityProfile = $profile?->entities[$class] ?? null;
            $mainFile = $this->fileLocator->entityFile($profileName, $class, $classes);
            $pendingFile = $this->fileLocator->pendingFile($profileName, $class, $classes, $target);

            if ($profile === null || $entityProfile === null) {
                $fields = $this->completeEntityFields($scopedEntity->fields, $scopedEntity->implicitKeep);
                if ($target === 'dir') {
                    $files[$mainFile] = $this->yamlDumper->entityFile($class, $fields);
                } else {
                    $configEntities[$class] = $this->fieldDefinitions($fields);
                }
                if (is_file($pendingFile)) {
                    $deleteFiles[] = $pendingFile;
                }
                continue;
            }

            $changes = $this->pendingGenerator->entityChanges($scopedEntity, $entityProfile);
            if ($this->hasChanges($changes)) {
                $files[$pendingFile] = $this->yamlDumper->pendingEntityFile($class, $changes);
            } elseif (is_file($pendingFile)) {
                $deleteFiles[] = $pendingFile;
            }
        }

        $configTables = [];
        $directoryTables = [];
        $pendingTables = [];
        $tableNames = array_keys($scope->unmappedColumns);
        foreach ($profile?->tables ?? [] as $table => $_tableProfile) {
            if ($this->scopeTableName($scope, $table) === null) {
                $tableNames[] = $table;
            }
        }
        sort($tableNames, SORT_STRING);
        foreach ($tableNames as $table) {
            $tableProfile = $this->findTableProfile($profile, $table);
            $scopeColumns = $this->scopeTableColumns($scope, $table);
            if ($profile === null || $tableProfile === null) {
                if ($scopeColumns === []) {
                    continue;
                }
                $fields = $this->completeTableFields($scopeColumns);
                if ($target === 'dir') {
                    $directoryTables[$table] = $fields;
                } else {
                    $configTables[$table] = $this->fieldDefinitions($fields);
                }
                continue;
            }

            $changes = $this->pendingGenerator->tableChanges($scopeColumns, $tableProfile);
            if ($this->hasChanges($changes)) {
                $pendingTables[$table] = $changes;
            }
        }
        foreach ($profile?->tables ?? [] as $table => $tableProfile) {
            if ($this->scopeTableName($scope, $table) !== null) {
                continue;
            }
            $changes = $this->pendingGenerator->tableChanges([], $tableProfile);
            if ($this->hasChanges($changes)) {
                $pendingTables[$table] = $changes;
            }
        }

        if ($pendingTables !== []) {
            $pendingFile = $this->fileLocator->tablePendingFile($profileName, $target);
            $files[$pendingFile] = $this->yamlDumper->pendingTableFile($pendingTables);
        } else {
            $pendingFile = $this->fileLocator->tablePendingFile($profileName, $target);
            if (is_file($pendingFile)) {
                $deleteFiles[] = $pendingFile;
            }
        }

        if ($target === 'config' && ($configEntities !== [] || $configTables !== [])) {
            $configFile = $this->fileLocator->configProfileFile();
            [$profiles, $otherConfig] = $this->readConfigProfiles($configFile);
            $current = $profiles[$profileName] ?? [];
            $current['entities'] = array_replace($current['entities'] ?? [], $configEntities);
            $current['tables'] = array_replace($current['tables'] ?? [], $configTables);
            $profiles[$profileName] = $current;
            $files[$configFile] = $this->yamlDumper->configFile($profiles, $otherConfig);
        }

        if ($target === 'dir' && $directoryTables !== []) {
            foreach ($profile?->tables ?? [] as $table => $tableProfile) {
                if ($tableProfile->file !== null) {
                    $directoryTables[$table] = $tableProfile->columns;
                }
            }
            $files[$this->fileLocator->tableFile($profileName)] = $this->yamlDumper->tableFile($directoryTables);
        }

        $report ??= new ValidationReport(
            $profileName,
            '',
            count($scope->entities),
            [],
        );

        return new ScanResult($report, $files, array_values(array_unique($deleteFiles)));
    }

    public function write(ScanResult $result): void
    {
        foreach ($result->files as $path => $content) {
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Unable to create profile directory "%s".', $directory));
            }
            if (file_put_contents($path, $content) === false) {
                throw new \RuntimeException(sprintf('Unable to write profile file "%s".', $path));
            }
        }
        foreach ($result->deleteFiles as $path) {
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException(sprintf('Unable to remove stale pending file "%s".', $path));
            }
        }
    }

    /** @param array<string, string> $scopeFields @param list<string> $implicitKeep @return array<string, ProfileField> */
    private function completeEntityFields(array $scopeFields, array $implicitKeep): array
    {
        $fields = [];
        $keep = array_fill_keys($implicitKeep, true);
        foreach ($scopeFields as $name => $type) {
            $fields[$name] = new ProfileField(
                $name,
                $type,
                isset($keep[$name]) ? FieldClassification::Keep : FieldClassification::Review,
            );
        }

        return $fields;
    }

    /** @param array<string, array{type: string, notnull: bool, default: mixed}> $scopeColumns @return array<string, ProfileField> */
    private function completeTableFields(array $scopeColumns): array
    {
        $fields = [];
        foreach ($scopeColumns as $name => $metadata) {
            $fields[$name] = new ProfileField($name, $metadata['type'], FieldClassification::Review);
        }

        return $fields;
    }

    /** @param array<string, ProfileField> $fields @return array<string, array<string, mixed>> */
    private function fieldDefinitions(array $fields): array
    {
        ksort($fields, SORT_STRING);
        $definitions = [];
        foreach ($fields as $name => $field) {
            $definitions[$name] = $this->yamlDumper->fieldDefinition($field);
        }

        return $definitions;
    }

    private function findTableProfile(?AnonymizationProfile $profile, string $table): ?\Vagabit\SubsetBundle\Anonymization\Profile\TableProfile
    {
        foreach ($profile?->tables ?? [] as $name => $tableProfile) {
            if (strcasecmp($name, $table) === 0) {
                return $tableProfile;
            }
        }

        return null;
    }

    /** @return array<string, array{type: string, notnull: bool, default: mixed}> */
    private function scopeTableColumns(AnonymizationScope $scope, string $table): array
    {
        $name = $this->scopeTableName($scope, $table);

        return $name === null ? [] : $scope->unmappedColumns[$name];
    }

    private function scopeTableName(AnonymizationScope $scope, string $table): ?string
    {
        foreach (array_keys($scope->unmappedColumns) as $name) {
            if (strcasecmp($name, $table) === 0) {
                return $name;
            }
        }

        return null;
    }

    /** @param array{added: array<string, mixed>, removed: list<string>, changed: array<string, mixed>} $changes */
    private function hasChanges(array $changes): bool
    {
        return $changes['added'] !== [] || $changes['removed'] !== [] || $changes['changed'] !== [];
    }

    /** @return array{array<string, array<string, mixed>>, array<string, mixed>} */
    private function readConfigProfiles(string $file): array
    {
        if (!is_file($file)) {
            return [[], []];
        }
        $data = Yaml::parseFile($file);
        if (!is_array($data) || !is_array($data['vagabit_subset'] ?? null)) {
            throw new \InvalidArgumentException(sprintf('Configuration file "%s" must contain a vagabit_subset.anonymization_profiles mapping.', $file));
        }
        $otherConfig = $data['vagabit_subset'];
        $profiles = $otherConfig['anonymization_profiles'] ?? [];
        unset($otherConfig['anonymization_profiles']);
        if (!is_array($profiles)) {
            throw new \InvalidArgumentException(sprintf('Configuration file "%s" must contain a vagabit_subset.anonymization_profiles mapping.', $file));
        }

        return [$profiles, $otherConfig];
    }
}