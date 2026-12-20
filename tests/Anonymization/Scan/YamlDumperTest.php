<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization\Scan;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Vagabit\SubsetBundle\Anonymization\FieldRule;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;
use Vagabit\SubsetBundle\Anonymization\Scan\YamlDumper;

final class YamlDumperTest extends TestCase
{
    public function testEntityYamlIsStableAndUsesTheRuleReviewMarker(): void
    {
        $dumper = new YamlDumper();
        $fields = [
            'phone' => new ProfileField('phone', 'string', FieldClassification::Review),
            'email' => new ProfileField('email', 'string', FieldClassification::Rule, FieldRule::fromConfig(['strategy' => 'hmac', 'length' => 16])),
            'id' => new ProfileField('id', 'integer', FieldClassification::Keep),
        ];

        $first = $dumper->entityFile('App\\Entity\\Customer', $fields);
        $second = $dumper->entityFile('App\\Entity\\Customer', array_reverse($fields, true));

        self::assertSame($first, $second);
        self::assertStringContainsString('rule: ~', $first);
        self::assertSame([
            'entity' => 'App\\Entity\\Customer',
            'fields' => [
                'email' => ['type' => 'string', 'strategy' => 'hmac', 'algorithm' => 'sha256', 'length' => 16],
                'id' => ['type' => 'integer', 'keep' => true],
                'phone' => ['type' => 'string', 'rule' => null],
            ],
        ], Yaml::parse($first));
    }

    public function testPendingYamlContainsOnlyFieldDifferences(): void
    {
        $yaml = (new YamlDumper())->pendingEntityFile('App\\Entity\\Customer', [
            'added' => ['phone' => ['type' => 'string', 'rule' => null]],
            'removed' => ['fax'],
            'changed' => ['notes' => ['from' => 'string', 'to' => 'json', 'rule' => null]],
        ]);

        self::assertSame([
            'entity' => 'App\\Entity\\Customer',
            'added' => ['phone' => ['type' => 'string', 'rule' => null]],
            'removed' => ['fax'],
            'changed' => ['notes' => ['from' => 'string', 'to' => 'json', 'rule' => null]],
        ], Yaml::parse($yaml));
        self::assertStringContainsString('rule: ~', $yaml);
    }
}