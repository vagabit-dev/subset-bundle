<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Validation;

use Vagabit\SubsetBundle\Anonymization\Profile\AnonymizationProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileFileLocator;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;
use Vagabit\SubsetBundle\Config\DumpConfig;

final class ProfileValidator
{
    public function __construct(
        private readonly ProfileRegistry $profiles,
        private readonly ?ProfileFileLocator $fileLocator = null,
    ) {
    }

    public function validate(
        DumpConfig $dump,
        string $profileName,
        AnonymizationScope $scope,
        string $configDirectory,
        bool $requireUnmappedDefaults = true,
    ): ValidationReport {
        $profile = $this->profiles->get($profileName);
        return $this->validateProfile($dump, $profileName, $profile, $scope, $configDirectory, $requireUnmappedDefaults);
    }

    public function validateProfile(
        DumpConfig $dump,
        string $profileName,
        AnonymizationProfile $profile,
        AnonymizationScope $scope,
        string $configDirectory,
        bool $requireUnmappedDefaults = true,
    ): ValidationReport {
        $issues = [];

        foreach ($profile->entities as $class => $entityProfile) {
            if (!class_exists($class)) {
                throw new \InvalidArgumentException(sprintf(
                    'Anonymization profile "%s" references unknown entity class "%s" in "%s".',
                    $profileName,
                    $class,
                    $entityProfile->file ?? 'simple configuration',
                ));
            }
        }

        $profileClasses = array_values(array_unique(array_merge(array_keys($profile->entities), array_keys($scope->entities))));
        foreach ($scope->entities as $class => $scopedEntity) {
            $entityProfile = $profile->entities[$class] ?? null;
            $profileFile = $this->profileFile($profile, $class, $configDirectory, $entityProfile?->file, $profileClasses);
            if ($entityProfile === null) {
                $issues[] = new ValidationIssue(
                    IssueType::MissingProfile,
                    $class,
                    null,
                    $profileFile,
                    null,
                    null,
                    null,
                    'entity is in scope but has no profile file',
                );
            }

            $implicitKeep = array_fill_keys($scopedEntity->implicitKeep, true);
            foreach ($scopedEntity->fields as $field => $type) {
                if (isset($implicitKeep[$field])) {
                    continue;
                }
                $profileField = $entityProfile?->fields[$field] ?? null;
                if ($profileField === null) {
                    $issues[] = new ValidationIssue(IssueType::Added, $class, $field, $profileFile, null, null, $type, 'new field, not classified');
                    continue;
                }
                if ($profileField->type !== $type) {
                    $issues[] = new ValidationIssue(IssueType::TypeChanged, $class, $field, $profileFile, $profileField->line, $profileField->type, $type, 'type changed, review rule');
                }
                if ($profileField->classification === FieldClassification::Review) {
                    $issues[] = new ValidationIssue(IssueType::Unreviewed, $class, $field, $profileFile, $profileField->line, null, $type, 'field is still marked for review');
                }
            }

            foreach ($entityProfile?->fields ?? [] as $field => $profileField) {
                if (array_key_exists($field, $scopedEntity->fields) || isset($implicitKeep[$field])) {
                    continue;
                }
                $issues[] = new ValidationIssue(IssueType::Removed, $class, $field, $profileFile, $profileField->line, $profileField->type, null, 'no longer mapped, remove from profile');
            }

            foreach ($this->pendingFiles($profile, $class, $configDirectory, $entityProfile?->file, $profileClasses) as $pendingFile) {
                if (is_file($pendingFile)) {
                    $issues[] = new ValidationIssue(IssueType::PendingFile, $class, null, $pendingFile, null, null, null, 'pending file is present; review and merge it');
                }
            }
        }

        if ($dump->options->dumpUnmappedColumns) {
            foreach ($scope->unmappedColumns as $table => $columns) {
                $tableProfile = $this->tableProfile($profile, $table);
                foreach ($columns as $column => $metadata) {
                    $profileField = $tableProfile === null ? null : $this->tableColumn($tableProfile, $column);
                    $tableFile = $this->tableProfileFile($profile, $configDirectory, $tableProfile);
                    if ($profileField === null) {
                        $issues[] = new ValidationIssue(IssueType::Added, $table, $column, $tableFile, null, null, $metadata['type'], 'unmapped column, not classified');
                    } else {
                        if ($profileField->type !== $metadata['type']) {
                            $issues[] = new ValidationIssue(IssueType::TypeChanged, $table, $column, $tableFile, $profileField->line, $profileField->type, $metadata['type'], 'type changed, review rule');
                        }
                        if ($profileField->classification === FieldClassification::Review) {
                            $issues[] = new ValidationIssue(IssueType::Unreviewed, $table, $column, $tableFile, $profileField->line, null, $metadata['type'], 'column is still marked for review');
                        }
                    }
                    if ($requireUnmappedDefaults && $metadata['notnull'] && $metadata['default'] === null) {
                        $issues[] = new ValidationIssue(IssueType::UnmappedColumn, $table, $column, $tableFile, $profileField?->line, null, $metadata['type'], 'NOT NULL unmapped column has no database default');
                    }
                }
            }

            foreach ($profile->tables as $table => $tableProfile) {
                $columns = $this->scopeTableColumns($scope, $table);
                foreach ($tableProfile->columns as $column => $profileField) {
                    if (!$this->hasColumn($columns, $column)) {
                        $issues[] = new ValidationIssue(IssueType::Removed, $table, $column, $this->tableProfileFile($profile, $configDirectory, $tableProfile), $profileField->line, $profileField->type, null, 'no longer an unmapped column, remove from profile');
                    }
                }
            }
        }

        $tablePendingFiles = [];
        if ($profile->source === 'dir') {
            $tablePendingFiles[] = rtrim($profile->directory ?? '', DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'tables.pending.yaml';
        }
        $tablePendingFiles[] = rtrim($configDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'pending'.DIRECTORY_SEPARATOR.$profileName.DIRECTORY_SEPARATOR.'tables.pending.yaml';
        foreach (array_unique($tablePendingFiles) as $pendingFile) {
            if (is_file($pendingFile)) {
                $issues[] = new ValidationIssue(IssueType::PendingFile, 'tables', null, $pendingFile, null, null, null, 'pending table file is present; review and merge it');
            }
        }

        return new ValidationReport($profileName, $dump->name, count($scope->entities), $issues);
    }

    private function tableProfile(AnonymizationProfile $profile, string $table): ?\Vagabit\SubsetBundle\Anonymization\Profile\TableProfile
    {
        foreach ($profile->tables as $name => $tableProfile) {
            if (strcasecmp($name, $table) === 0) {
                return $tableProfile;
            }
        }

        return null;
    }

    private function tableColumn(\Vagabit\SubsetBundle\Anonymization\Profile\TableProfile $tableProfile, string $column): ?\Vagabit\SubsetBundle\Anonymization\Profile\ProfileField
    {
        foreach ($tableProfile->columns as $name => $profileField) {
            if (strcasecmp($name, $column) === 0) {
                return $profileField;
            }
        }

        return null;
    }

    /** @return array<string, array{type: string, notnull: bool, default: mixed}> */
    private function scopeTableColumns(AnonymizationScope $scope, string $table): array
    {
        foreach ($scope->unmappedColumns as $name => $columns) {
            if (strcasecmp($name, $table) === 0) {
                return $columns;
            }
        }

        return [];
    }

    /** @param array<string, mixed> $columns */
    private function hasColumn(array $columns, string $column): bool
    {
        foreach (array_keys($columns) as $name) {
            if (strcasecmp((string) $name, $column) === 0) {
                return true;
            }
        }

        return false;
    }

    private function tableProfileFile(AnonymizationProfile $profile, string $configDirectory, ?\Vagabit\SubsetBundle\Anonymization\Profile\TableProfile $tableProfile = null): string
    {
        if ($tableProfile?->file !== null) {
            return $tableProfile->file;
        }
        if ($profile->source === 'dir') {
            return rtrim($profile->directory ?? ($configDirectory.DIRECTORY_SEPARATOR.'anonymization'.DIRECTORY_SEPARATOR.$profile->name), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'tables.yaml';
        }

        return 'config/packages/subset.yaml#vagabit_subset.anonymization_profiles.'.$profile->name.'.tables';
    }

    /** @param list<string> $classes */
    private function profileFile(AnonymizationProfile $profile, string $class, string $configDirectory, ?string $file, array $classes): string
    {
        if ($file !== null) {
            return $file;
        }
        if ($profile->source === 'dir') {
            if ($this->fileLocator !== null) {
                return $this->fileLocator->entityFile($profile->name, $class, $classes);
            }
            return rtrim($configDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'anonymization'.DIRECTORY_SEPARATOR.$profile->name.DIRECTORY_SEPARATOR.$this->shortName($class).'.yaml';
        }

        return 'config/packages/subset.yaml#vagabit_subset.anonymization_profiles.'.$profile->name.'.entities.'.$class;
    }

    /** @param list<string> $classes @return list<string> */
    private function pendingFiles(AnonymizationProfile $profile, string $class, string $configDirectory, ?string $file, array $classes): array
    {
        $files = [];
        if ($file !== null) {
            $files[] = dirname($file).DIRECTORY_SEPARATOR.pathinfo($file, PATHINFO_FILENAME).'.pending.yaml';
        }
        if ($this->fileLocator !== null) {
            $files[] = $this->fileLocator->pendingFile($profile->name, $class, $classes, 'dir');
            $files[] = $this->fileLocator->pendingFile($profile->name, $class, $classes, 'config');
        } elseif ($file === null) {
            $files[] = rtrim($configDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'pending'.DIRECTORY_SEPARATOR.$profile->name.DIRECTORY_SEPARATOR.$this->shortName($class).'.pending.yaml';
        }

        return array_values(array_unique($files));
    }

    private function shortName(string $class): string
    {
        $segments = explode('\\', $class);

        return (string) end($segments);
    }
}