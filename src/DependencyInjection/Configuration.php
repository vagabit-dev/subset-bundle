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
                            ->arrayNode('entities')
                                ->isRequired()
                                ->requiresAtLeastOneElement()
                                ->arrayPrototype()
                                    ->beforeNormalization()
                                        ->ifString()
                                        ->then(static fn (string $class): array => ['class' => $class])
                                    ->end()
                                    ->children()
                                        ->scalarNode('class')->isRequired()->cannotBeEmpty()->end()
                                        ->variableNode('ids')->defaultNull()->end()
                                        ->scalarNode('ids_file')->defaultNull()->cannotBeEmpty()->end()
                                        ->scalarNode('selector')->defaultNull()->cannotBeEmpty()->end()
                                        ->arrayNode('selector_options')->variablePrototype()->end()->defaultValue([])->end()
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
                            ->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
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
}