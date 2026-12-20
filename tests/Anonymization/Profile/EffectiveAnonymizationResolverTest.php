<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization\Profile;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Profile\EffectiveAnonymizationResolver;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileCompiler;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Config\DumpConfig;

final class EffectiveAnonymizationResolverTest extends TestCase
{
    public function testResolvesDumpOverridesOverProfileOverGlobalRules(): void
    {
        $profiles = new ProfileRegistry([
            'gdpr' => [
                'secret' => 'profile-secret',
                'entities' => [
                    'App\\Entity\\Customer' => [
                        'email' => ['type' => 'string', 'strategy' => 'hmac'],
                        'name' => ['type' => 'string', 'keep' => true],
                        'phone' => ['type' => 'string', 'rule' => null],
                    ],
                ],
            ],
        ]);
        $resolver = new EffectiveAnonymizationResolver($profiles, new ProfileCompiler());
        $dump = new DumpConfig(
            'behat_base',
            entities: ['App\\Entity\\Customer'],
            anonymization: ['entities' => ['App\\Entity\\Customer' => ['email' => ['strategy' => 'null']]]],
            profile: 'gdpr',
            overrides: ['App\\Entity\\Customer' => ['email' => ['strategy' => 'fixed', 'value' => 'override@example.test']]],
        );

        $effective = $resolver->resolve($dump, new AnonymizationConfig(entities: [
            'App\\Entity\\Customer' => [
                'email' => \Vagabit\SubsetBundle\Anonymization\FieldRule::fromConfig(['strategy' => 'fixed', 'value' => 'global@example.test']),
                'name' => \Vagabit\SubsetBundle\Anonymization\FieldRule::fromConfig(['strategy' => 'fixed', 'value' => 'global-name']),
            ],
        ]));

        self::assertNotNull($effective);
        self::assertSame('override@example.test', $effective->entities['App\\Entity\\Customer']['email']->value);
        self::assertSame('global-name', $effective->entities['App\\Entity\\Customer']['name']->value);
        self::assertSame('profile-secret', $effective->secret);
        self::assertTrue($effective->suppressedFieldsFor(['App\\Entity\\Customer'])['name']);
        self::assertTrue($effective->suppressedFieldsFor(['App\\Entity\\Customer'])['phone']);

        $overriddenKeep = $resolver->resolve(new DumpConfig(
            'override_keep',
            entities: ['App\\Entity\\Customer'],
            profile: 'gdpr',
            overrides: ['App\\Entity\\Customer' => ['name' => ['strategy' => 'fixed', 'value' => 'explicit override']]],
        ), new AnonymizationConfig());

        self::assertNotNull($overriddenKeep);
        self::assertFalse($overriddenKeep->suppressedFieldsFor(['App\\Entity\\Customer'])['name']);
        self::assertSame('explicit override', $overriddenKeep->entities['App\\Entity\\Customer']['name']->value);
    }

    public function testProfileKeepsAndReviewMarkersDoNotCompileToRules(): void
    {
        $profile = (new ProfileRegistry([
            'gdpr' => [
                'entities' => [
                    'App\\Entity\\Customer' => [
                        'id' => ['type' => 'integer', 'keep' => true],
                        'phone' => ['type' => 'string', 'rule' => null],
                    ],
                ],
            ],
        ]))->get('gdpr');

        self::assertSame(FieldClassification::Keep, $profile->entities['App\\Entity\\Customer']->fields['id']->classification);
        self::assertSame(FieldClassification::Review, $profile->entities['App\\Entity\\Customer']->fields['phone']->classification);
        self::assertSame([], (new ProfileCompiler())->compile($profile)->entities);
    }

    public function testPlainProfileResolvesToNoAnonymizationRules(): void
    {
        $resolver = new EffectiveAnonymizationResolver(new ProfileRegistry(), new ProfileCompiler());

        self::assertNull($resolver->resolve(new DumpConfig('plain', entities: ['App\\Entity\\Customer'], profile: 'none'), new AnonymizationConfig()));
    }
}