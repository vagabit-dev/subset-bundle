<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\FieldRule;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('vagabit_subset');
        $root = $treeBuilder->getRootNode();
        $root
            ->children()
                ->scalarNode('output_dir')->defaultNull()->cannotBeEmpty()->end()
                ->scalarNode('config_dir')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $value): bool => $value !== null && (!is_string($value) || trim($value) === ''))
                        ->thenInvalid('The config_dir option must be null or a non-empty directory path.')
                    ->end()
                ->end()
                ->variableNode('format')
                    ->defaultValue(['sql'])
                    ->validate()
                        ->ifTrue(static fn (mixed $value): bool => !self::isValidFormats($value))
                        ->thenInvalid('The format option must be a non-empty format name or a non-empty list of format names.')
                    ->end()
                ->end()
                ->scalarNode('csv_null_value')->defaultValue('')->end()
                ->arrayNode('options')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('header')->values(['none', 'simple', 'rich'])->defaultValue('simple')->end()
                        ->booleanNode('deterministic_order')->defaultTrue()->end()
                        ->booleanNode('strict')->defaultFalse()->end()
                        ->booleanNode('full')->defaultFalse()->end()
                        ->booleanNode('disable_foreign_keys')->defaultTrue()->end()
                        ->scalarNode('follow_many_to_many')
                            ->defaultTrue()
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => !is_bool($value) && !in_array($value, ['owning', 'both', 'none'], true))
                                ->thenInvalid('The follow_many_to_many option must be a boolean or one of "owning", "both", or "none".')
                            ->end()
                        ->end()
                        ->integerNode('max_records')->min(1)->defaultNull()->end()
                        ->booleanNode('reset_sequences')->defaultFalse()->end()
                        ->booleanNode('transaction')->defaultFalse()->end()
                        ->booleanNode('dump_unmapped_columns')->defaultTrue()->end()
                        ->booleanNode('include_unmapped_tables')->defaultFalse()->end()
                        ->arrayNode('unmapped_tables_exclude')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => !self::isValidUnmappedTablesExclude($value))
                                ->thenInvalid('The unmapped_tables_exclude option must be a list of non-empty table names.')
                            ->end()
                        ->end()
                        ->integerNode('insert_batch_size')->min(1)->defaultValue(1)->end()
                        ->booleanNode('autodiscovery')->defaultFalse()->end()
                        ->variableNode('autodiscovery_depth')
                            ->defaultValue(1)
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => $value !== null && (!is_int($value) || $value < 1))
                                ->thenInvalid('The autodiscovery_depth option must be null or an integer greater than or equal to one.')
                            ->end()
                        ->end()
                        ->arrayNode('autodiscovery_exclude')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => !self::isValidAutodiscoveryExclude($value))
                                ->thenInvalid('The autodiscovery_exclude option must be a list of non-empty class names.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('anonymization')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('secret')->defaultNull()->end()
                        ->variableNode('default_strategy')->defaultNull()->end()
                        ->arrayNode('entities')->variablePrototype()->end()->defaultValue([])->end()
                    ->end()
                ->end()
                ->arrayNode('anonymization_profiles')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('secret')->defaultNull()->end()
                            ->variableNode('default_strategy')
                                ->defaultNull()
                                ->validate()
                                    ->ifTrue(static fn (mixed $value): bool => !self::isValidStrategy($value))
                                    ->thenInvalid('A profile default_strategy must be a strategy name, a rule map, or null.')
                                ->end()
                            ->end()
                            ->variableNode('entities')
                                ->defaultValue([])
                                ->validate()
                                    ->ifTrue(static fn (mixed $value): bool => !self::isValidProfileFieldMap($value))
                                    ->thenInvalid('Profile entities must map class names to field maps, and every field must have a type and exactly one of strategy, keep: true, or rule: ~.')
                                ->end()
                            ->end()
                            ->variableNode('tables')
                                ->defaultValue([])
                                ->validate()
                                    ->ifTrue(static fn (mixed $value): bool => !self::isValidTableFieldMap($value))
                                    ->thenInvalid('Profile tables must map table names to column maps, and every column must have a type and exactly one of strategy, keep: true, or rule: ~.')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('incremental')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->scalarNode('manifest_dir')->defaultValue('%kernel.project_dir%/var/subset')->cannotBeEmpty()->end()
                    ->end()
                ->end()
                ->arrayNode('dumps')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->validate()
                            ->ifTrue(static fn (array $dump): bool => isset($dump['output_dir'], $dump['output_file']))
                            ->thenInvalid('A dump cannot configure both output_dir and output_file.')
                        ->end()
                        ->children()
                            ->scalarNode('entity_manager')->defaultValue('default')->end()
                            ->variableNode('format')
                                ->defaultNull()
                                ->validate()
                                    ->ifTrue(static fn (mixed $value): bool => $value !== null && !self::isValidFormats($value))
                                    ->thenInvalid('The dump format must be a non-empty format name or a non-empty list of format names.')
                                ->end()
                            ->end()
                            ->scalarNode('output_dir')->defaultNull()->cannotBeEmpty()->end()
                            ->scalarNode('output_file')->defaultNull()->cannotBeEmpty()->end()
                            ->arrayNode('options')
                                ->children()
                                    ->enumNode('header')->values(['none', 'simple', 'rich'])->end()
                                    ->booleanNode('deterministic_order')->end()
                                    ->booleanNode('strict')->end()
                                    ->booleanNode('full')->end()
                                    ->booleanNode('disable_foreign_keys')->end()
                                    ->scalarNode('follow_many_to_many')
                                        ->validate()
                                            ->ifTrue(static fn (mixed $value): bool => !is_bool($value) && !in_array($value, ['owning', 'both', 'none'], true))
                                            ->thenInvalid('The follow_many_to_many option must be a boolean or one of "owning", "both", or "none".')
                                        ->end()
                                    ->end()
                                    ->integerNode('max_records')->min(1)->end()
                                    ->booleanNode('reset_sequences')->end()
                                    ->booleanNode('transaction')->end()
                                    ->booleanNode('dump_unmapped_columns')->end()
                                    ->booleanNode('include_unmapped_tables')->end()
                                    ->arrayNode('unmapped_tables_exclude')
                                        ->scalarPrototype()->end()
                                        ->validate()
                                            ->ifTrue(static fn (mixed $value): bool => !self::isValidUnmappedTablesExclude($value))
                                            ->thenInvalid('The unmapped_tables_exclude option must be a list of non-empty table names.')
                                        ->end()
                                    ->end()
                                    ->integerNode('insert_batch_size')->min(1)->end()
                                    ->booleanNode('autodiscovery')->end()
                                    ->variableNode('autodiscovery_depth')
                                        ->validate()
                                            ->ifTrue(static fn (mixed $value): bool => $value !== null && (!is_int($value) || $value < 1))
                                            ->thenInvalid('The autodiscovery_depth option must be null or an integer greater than or equal to one.')
                                        ->end()
                                    ->end()
                                    ->arrayNode('autodiscovery_exclude')
                                        ->scalarPrototype()->end()
                                        ->validate()
                                            ->ifTrue(static fn (mixed $value): bool => !self::isValidAutodiscoveryExclude($value))
                                            ->thenInvalid('The autodiscovery_exclude option must be a list of non-empty class names.')
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                            ->arrayNode('anonymization')
                                ->beforeNormalization()
                                    ->ifString()
                                    ->then(static fn (string $profile): array => ['profile' => $profile])
                                ->end()
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->scalarNode('profile')->defaultNull()->cannotBeEmpty()->end()
                                    ->scalarNode('secret')->defaultNull()->end()
                                    ->variableNode('default_strategy')->defaultNull()->end()
                                    ->arrayNode('entities')->variablePrototype()->end()->defaultValue([])->end()
                                ->end()
                            ->end()
                            ->booleanNode('allow_plain')->defaultFalse()->end()
                            ->variableNode('anonymization_overrides')
                                ->defaultValue([])
                                ->validate()
                                    ->ifTrue(static fn (mixed $value): bool => !self::isValidAnonymizationOverrides($value))
                                    ->thenInvalid('anonymization_overrides must map entity class names to valid field-rule maps.')
                                ->end()
                            ->end()
                            ->arrayNode('incremental')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->scalarNode('default_mode')
                                        ->defaultNull()
                                        ->validate()
                                            ->ifTrue(static fn (mixed $value): bool => $value !== null && !in_array($value, ['new', 'changes', 'report'], true))
                                            ->thenInvalid('The incremental.default_mode option must be "new", "changes", or "report".')
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                            ->arrayNode('entities')
                                ->arrayPrototype()
                                    ->beforeNormalization()
                                        ->ifString()
                                        ->then(static fn (string $class): array => ['class' => $class])
                                    ->end()
                                    ->validate()
                                        ->ifTrue(static fn (array $entity): bool => in_array($entity['change_detection'] ?? 'hash', ['timestamp', 'both'], true) && !isset($entity['version_field']))
                                        ->thenInvalid('The timestamp and both change-detection strategies require a version_field.')
                                    ->end()
                                    ->children()
                                        ->scalarNode('class')->isRequired()->cannotBeEmpty()->end()
                                        ->variableNode('ids')->defaultNull()->end()
                                        ->scalarNode('ids_file')->defaultNull()->cannotBeEmpty()->end()
                                        ->scalarNode('selector')->defaultNull()->cannotBeEmpty()->end()
                                        ->arrayNode('selector_options')->variablePrototype()->end()->defaultValue([])->end()
                                        ->scalarNode('change_detection')
                                            ->defaultValue('hash')
                                            ->validate()
                                                ->ifTrue(static fn (mixed $value): bool => !in_array($value, ['hash', 'timestamp', 'both'], true))
                                                ->thenInvalid('The change_detection option must be "hash", "timestamp", or "both".')
                                            ->end()
                                        ->end()
                                        ->scalarNode('version_field')->defaultNull()->cannotBeEmpty()->end()
                                        ->arrayNode('referencing')
                                            ->beforeNormalization()
                                                ->ifString()
                                                ->then(static fn (string $class): array => [['class' => $class]])
                                            ->end()
                                            ->arrayPrototype()
                                                ->beforeNormalization()
                                                    ->ifString()
                                                    ->then(static fn (string $class): array => ['class' => $class])
                                                ->end()
                                                ->children()
                                                    ->scalarNode('class')->isRequired()->cannotBeEmpty()->end()
                                                    ->scalarNode('referenced')->defaultNull()->cannotBeEmpty()->end()
                                                    ->scalarNode('property')->defaultNull()->cannotBeEmpty()->end()
                                                    ->booleanNode('follow_association')->defaultFalse()->end()
                                                ->end()
                                            ->end()
                                            ->defaultValue([])
                                        ->end()
                                        ->arrayNode('where')->variablePrototype()->end()->defaultValue([])->end()
                                        ->integerNode('limit')->min(1)->defaultNull()->end()
                                    ->end()
                                ->end()
                                ->defaultValue([])
                            ->end()
                            ->arrayNode('tables')
                                ->arrayPrototype()
                                    ->beforeNormalization()
                                        ->ifString()
                                        ->then(static fn (string $table): array => ['table' => $table])
                                    ->end()
                                    ->children()
                                        ->scalarNode('table')
                                            ->isRequired()
                                            ->cannotBeEmpty()
                                            ->validate()
                                                ->ifTrue(static fn (mixed $value): bool => !is_string($value))
                                                ->thenInvalid('A table selection name must be a string.')
                                            ->end()
                                        ->end()
                                        ->variableNode('ids')
                                            ->defaultValue([])
                                            ->validate()
                                                ->ifTrue(static fn (mixed $value): bool => !self::isValidTableIds($value))
                                                ->thenInvalid('Table IDs must be a list of scalar values or primary-key maps.')
                                            ->end()
                                        ->end()
                                        ->scalarNode('ids_file')
                                            ->defaultNull()
                                            ->cannotBeEmpty()
                                            ->validate()
                                                ->ifTrue(static fn (mixed $value): bool => $value !== null && !is_string($value))
                                                ->thenInvalid('A table IDs file path must be a string.')
                                            ->end()
                                        ->end()
                                        ->scalarNode('where')
                                            ->defaultNull()
                                            ->cannotBeEmpty()
                                            ->validate()
                                                ->ifTrue(static fn (mixed $value): bool => $value !== null && !is_string($value))
                                                ->thenInvalid('A table where condition must be a string.')
                                            ->end()
                                        ->end()
                                        ->integerNode('limit')->min(1)->defaultNull()->end()
                                        ->variableNode('linked')
                                            ->defaultValue(false)
                                            ->validate()
                                                ->ifTrue(static fn (mixed $value): bool => !self::isValidLinkedTables($value))
                                                ->thenInvalid('The linked option must be a boolean or a list of non-empty table names.')
                                            ->end()
                                        ->end()
                                    ->end()
                                ->end()
                                ->defaultValue([])
                            ->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
            ->end();

        $root
            ->validate()
                ->ifTrue(static fn (array $config): bool => !self::hasValidDumpSelections($config))
                ->thenInvalid('Each dump must configure at least one entity selection, table selection, or enable include_unmapped_tables.')
            ->end();

        return $treeBuilder;
    }

    /** @param array<string, mixed> $dump @return array<string, mixed> */
    public function processDumpFile(string $name, array $dump): array
    {
        $config = (new Processor())->processConfiguration($this, [['dumps' => [$name => $dump]]]);

        return $config['dumps'][$name];
    }

    public static function processEntityProfileFile(array $config): array
    {
        $treeBuilder = new TreeBuilder('entity_profile');
        $root = $treeBuilder->getRootNode();
        $root
            ->children()
                ->scalarNode('entity')->isRequired()->cannotBeEmpty()->end()
                ->variableNode('fields')
                    ->isRequired()
                    ->validate()
                        ->ifTrue(static fn (mixed $value): bool => !self::isValidFieldDefinitions($value))
                        ->thenInvalid('Every profile field must be a map with a non-empty type and exactly one of strategy, keep: true, or rule: ~; use "rule: ~" for fields that are not yet reviewed.')
                    ->end()
                ->end()
            ->end();

        try {
            return (new Processor())->process($treeBuilder->buildTree(), [$config]);
        } catch (InvalidConfigurationException $exception) {
            throw $exception;
        }
    }

    /** @param array<string, mixed> $config @return array<string, mixed> */
    public static function processTableProfileFile(array $config): array
    {
        $treeBuilder = new TreeBuilder('table_profile');
        $root = $treeBuilder->getRootNode();
        $root
            ->children()
                ->variableNode('tables')
                    ->isRequired()
                    ->validate()
                        ->ifTrue(static fn (mixed $value): bool => !self::isValidTableFieldMap($value))
                        ->thenInvalid('Every table column must have a non-empty type and exactly one of fixed/null/hmac strategy, keep: true, or rule: ~.')
                    ->end()
                ->end()
            ->end();

        return (new Processor())->process($treeBuilder->buildTree(), [$config]);
    }

    private static function isValidFormats(mixed $formats): bool
    {
        if (is_string($formats)) {
            return $formats !== '';
        }
        if (!is_array($formats) || !array_is_list($formats) || $formats === []) {
            return false;
        }

        foreach ($formats as $format) {
            if (!is_string($format) || $format === '') {
                return false;
            }
        }

        return true;
    }

    private static function isValidAutodiscoveryExclude(mixed $classes): bool
    {
        if (!is_array($classes) || !array_is_list($classes)) {
            return false;
        }

        foreach ($classes as $class) {
            if (!is_string($class) || trim($class) === '') {
                return false;
            }
        }

        return true;
    }

    private static function isValidUnmappedTablesExclude(mixed $tables): bool
    {
        if (!is_array($tables) || !array_is_list($tables)) {
            return false;
        }
        foreach ($tables as $table) {
            if (!is_string($table) || trim($table) === '') {
                return false;
            }
        }

        return true;
    }

    private static function isValidTableIds(mixed $ids): bool
    {
        if (!is_array($ids) || !array_is_list($ids)) {
            return false;
        }
        foreach ($ids as $id) {
            if (is_scalar($id)) {
                continue;
            }
            if (!is_array($id) || $id === [] || array_is_list($id)) {
                return false;
            }
            foreach ($id as $column => $value) {
                if (!is_string($column) || trim($column) === '' || !is_scalar($value)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isValidLinkedTables(mixed $linked): bool
    {
        if (is_bool($linked)) {
            return true;
        }
        if (!is_array($linked) || !array_is_list($linked)) {
            return false;
        }
        foreach ($linked as $table) {
            if (!is_string($table) || trim($table) === '') {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $config */
    private static function hasValidDumpSelections(array $config): bool
    {
        $globalInclude = ($config['options']['include_unmapped_tables'] ?? false) === true;
        $globalFull = ($config['options']['full'] ?? false) === true;
        foreach ($config['dumps'] ?? [] as $dump) {
            $entities = $dump['entities'] ?? [];
            $tables = $dump['tables'] ?? [];
            $include = $dump['options']['include_unmapped_tables'] ?? $globalInclude;
            $full = $dump['options']['full'] ?? $globalFull;
            if ($entities === [] && $tables === [] && $include !== true && $full !== true) {
                return false;
            }
        }

        return true;
    }

    private static function isValidProfileFieldMap(mixed $profiles): bool
    {
        if (!is_array($profiles)) {
            return false;
        }

        foreach ($profiles as $name => $fields) {
            if (!is_string($name) || trim($name) === '' || !self::isValidFieldDefinitions($fields)) {
                return false;
            }
        }

        return true;
    }

    private static function isValidTableFieldMap(mixed $tables): bool
    {
        if (!is_array($tables)) {
            return false;
        }

        foreach ($tables as $table => $columns) {
            if (!is_string($table) || trim($table) === '' || !self::isValidFieldDefinitions($columns)) {
                return false;
            }
            foreach ($columns as $definition) {
                if (array_key_exists('keep', $definition) || array_key_exists('rule', $definition)) {
                    continue;
                }

                $strategy = $definition['strategy'] ?? null;
                if (is_array($strategy)) {
                    $strategy = $strategy['strategy'] ?? null;
                }
                if (!is_string($strategy) || !in_array($strategy, ['fixed', 'null', 'hmac'], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isValidFieldDefinitions(mixed $fields): bool
    {
        if (!is_array($fields)) {
            return false;
        }

        foreach ($fields as $field => $definition) {
            if (!is_string($field) || trim($field) === '' || !is_array($definition) || $definition === []) {
                return false;
            }

            $type = $definition['type'] ?? null;
            if (!is_string($type) || trim($type) === '') {
                return false;
            }

            $classifications = array_intersect(['strategy', 'keep', 'rule'], array_keys($definition));
            if (count($classifications) !== 1) {
                return false;
            }

            if (array_key_exists('keep', $definition)) {
                if ($definition['keep'] !== true || count($definition) !== 2) {
                    return false;
                }
                continue;
            }

            if (array_key_exists('rule', $definition)) {
                if ($definition['rule'] !== null || count($definition) !== 2) {
                    return false;
                }
                continue;
            }

            $allowed = ['type', 'strategy', 'value', 'field', 'template', 'secret', 'algorithm', 'length', 'anonymizer', 'options'];
            if (array_diff(array_keys($definition), $allowed) !== []) {
                return false;
            }

            $rule = $definition;
            unset($rule['type']);
            if (is_array($rule['strategy'] ?? null)) {
                $nested = $rule['strategy'];
                unset($rule['strategy']);
                if (!is_array($nested) || array_is_list($nested) || !isset($nested['strategy'])) {
                    return false;
                }
                $rule = array_replace($nested, $rule);
            }

            try {
                FieldRule::fromConfig($rule);
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    private static function isValidStrategy(mixed $strategy): bool
    {
        if ($strategy === null) {
            return true;
        }
        if (!is_string($strategy) && !is_array($strategy)) {
            return false;
        }

        try {
            FieldRule::fromConfig($strategy);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private static function isValidAnonymizationOverrides(mixed $overrides): bool
    {
        if (!is_array($overrides)) {
            return false;
        }

        try {
            AnonymizationConfig::fromArray(['entities' => $overrides]);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }
}