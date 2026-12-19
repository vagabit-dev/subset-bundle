<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Incremental;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Incremental\DumpConfigHasher;

final class DumpConfigHasherTest extends TestCase
{
    public function testHeaderModeDoesNotAffectTheConfigurationHash(): void
    {
        $hasher = new DumpConfigHasher();
        $simple = new DumpConfig(
            'sample',
            entities: [new EntitySelection('App\\Entity\\Order')],
            options: new DumpOptions(header: DumpOptions::HEADER_SIMPLE),
        );
        $rich = new DumpConfig(
            'sample',
            entities: [new EntitySelection('App\\Entity\\Order')],
            options: new DumpOptions(header: DumpOptions::HEADER_RICH),
        );
        $unordered = new DumpConfig(
            'sample',
            entities: [new EntitySelection('App\\Entity\\Order')],
            options: new DumpOptions(header: DumpOptions::HEADER_SIMPLE, deterministicOrder: false),
        );

        self::assertSame($hasher->hash($simple), $hasher->hash($rich));
        self::assertNotSame($hasher->hash($simple), $hasher->hash($unordered));
    }

    public function testEquivalentConfigurationMapsHaveTheSameHash(): void
    {
        $hasher = new DumpConfigHasher();
        $first = new DumpConfig(
            'sample',
            entities: [new EntitySelection('App\\Entity\\Order', where: ['status' => 'ready', 'active' => true])],
            anonymization: [
                'secret' => 'secret',
                'entities' => ['App\\Entity\\Order' => [
                    'email' => ['strategy' => 'fixed', 'value' => 'masked@example.test'],
                    'name' => 'null',
                ]],
            ],
        );
        $second = new DumpConfig(
            'sample',
            entities: [new EntitySelection('App\\Entity\\Order', where: ['active' => true, 'status' => 'ready'])],
            anonymization: [
                'entities' => ['App\\Entity\\Order' => [
                    'name' => 'null',
                    'email' => ['value' => 'masked@example.test', 'strategy' => 'fixed'],
                ]],
                'secret' => 'secret',
            ],
        );

        self::assertSame($hasher->hash($first), $hasher->hash($second));
    }

    public function testSelectionFiltersAndAnonymizationAffectTheHash(): void
    {
        $hasher = new DumpConfigHasher();
        $base = new DumpConfig(
            'sample',
            entities: [new EntitySelection('App\\Entity\\Order', where: ['active' => true])],
            anonymization: ['entities' => ['App\\Entity\\Order' => ['email' => 'null']]],
        );
        $differentFilter = new DumpConfig(
            'sample',
            entities: [new EntitySelection('App\\Entity\\Order', where: ['active' => false])],
            anonymization: ['entities' => ['App\\Entity\\Order' => ['email' => 'null']]],
        );
        $differentAnonymization = new DumpConfig(
            'sample',
            entities: [new EntitySelection('App\\Entity\\Order', where: ['active' => true])],
            anonymization: ['entities' => ['App\\Entity\\Order' => ['email' => ['strategy' => 'fixed', 'value' => 'masked']]]],
        );

        self::assertNotSame($hasher->hash($base), $hasher->hash($differentFilter));
        self::assertNotSame($hasher->hash($base), $hasher->hash($differentAnonymization));
    }

    public function testGlobalAnonymizationIsIncludedWhenEffectiveConfigurationIsProvided(): void
    {
        $hasher = new DumpConfigHasher();
        $dump = new DumpConfig('sample', entities: ['App\\Entity\\Order']);
        $first = AnonymizationConfig::fromArray(['secret' => 'first-secret']);
        $second = AnonymizationConfig::fromArray(['secret' => 'second-secret']);

        self::assertNotSame($hasher->hash($dump, $first), $hasher->hash($dump, $second));
    }
}