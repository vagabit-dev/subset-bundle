<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Profile;

use Vagabit\SubsetBundle\Anonymization\FieldRule;

final class AnonymizationProfile
{
    /** @param array<string, EntityProfile> $entities @param array<string, TableProfile> $tables */
    public function __construct(
        public readonly string $name,
        public readonly ?string $secret,
        public readonly ?FieldRule $defaultRule,
        public readonly array $entities,
        public readonly array $tables,
        public readonly string $source = 'config',
        public readonly ?string $directory = null,
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(string $name, array $config): self
    {
        $entities = [];
        foreach ($config['entities'] ?? [] as $class => $entityConfig) {
            $file = null;
            if (isset($entityConfig['__profile_fields'], $entityConfig['__profile_file'])) {
                $fieldsConfig = $entityConfig['__profile_fields'];
                $file = $entityConfig['__profile_file'];
            } else {
                $fieldsConfig = $entityConfig;
            }
            $fields = [];
            foreach ($fieldsConfig as $field => $fieldConfig) {
                $fields[$field] = ProfileField::fromConfig((string) $field, $fieldConfig);
            }
            $entities[$class] = new EntityProfile((string) $class, $file, $fields);
        }

        $tables = [];
        foreach ($config['tables'] ?? [] as $table => $columnsConfig) {
            $file = null;
            if (isset($columnsConfig['__profile_columns'], $columnsConfig['__profile_file'])) {
                $file = $columnsConfig['__profile_file'];
                $columnsConfig = $columnsConfig['__profile_columns'];
            }
            $columns = [];
            foreach ($columnsConfig as $column => $columnConfig) {
                $columns[$column] = ProfileField::fromConfig((string) $column, $columnConfig);
            }
            $tables[$table] = new TableProfile((string) $table, $columns, $file);
        }

        $default = $config['default_strategy'] ?? null;
        if ($default !== null && !$default instanceof FieldRule) {
            $default = FieldRule::fromConfig($default);
        }

        return new self(
            $name,
            isset($config['secret']) ? (string) $config['secret'] : null,
            $default,
            $entities,
            $tables,
            $config['source'] ?? 'config',
            $config['directory'] ?? null,
        );
    }
}