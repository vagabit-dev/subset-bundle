<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('vagabit_subset');
        $root = $treeBuilder->getRootNode();
        $root
            ->children()
                ->scalarNode('output_dir')->defaultNull()->cannotBeEmpty()->end()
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
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->scalarNode('secret')->defaultNull()->end()
                                    ->variableNode('default_strategy')->defaultNull()->end()
                                    ->arrayNode('entities')->variablePrototype()->end()->defaultValue([])->end()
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
        foreach ($config['dumps'] ?? [] as $dump) {
            $entities = $dump['entities'] ?? [];
            $tables = $dump['tables'] ?? [];
            $include = $dump['options']['include_unmapped_tables'] ?? $globalInclude;
            if ($entities === [] && $tables === [] && $include !== true) {
                return false;
            }
        }

        return true;
    }
}