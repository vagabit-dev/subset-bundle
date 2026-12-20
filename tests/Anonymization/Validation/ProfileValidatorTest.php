<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization\Validation;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\FieldRule;
use Vagabit\SubsetBundle\Anonymization\Profile\AnonymizationProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\EntityProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopedEntity;
use Vagabit\SubsetBundle\Anonymization\Validation\IssueType;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidator;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\TextReportRenderer;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;

final class ProfileValidatorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/subset-validation-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testReportsAllFieldIssuesAndPendingFilesGroupedByEntity(): void
    {
        $entityFile = $this->directory.'/anonymization/gdpr/Country.yaml';
        $pendingFile = $this->directory.'/anonymization/gdpr/Country.pending.yaml';
        mkdir(dirname($entityFile), 0777, true);
        file_put_contents($entityFile, 'entity: '.Country::class."\nfields: {}\n");
        file_put_contents($pendingFile, 'entity: '.Country::class."\n");

        $profile = new AnonymizationProfile(
            'gdpr',
            null,
            null,
            [
                Country::class => new EntityProfile(Country::class, $entityFile, [
                    'email' => $this->profileField('email', 'string', FieldClassification::Rule),
                    'phone' => $this->profileField('phone', 'string', FieldClassification::Review),
                    'notes' => $this->profileField('notes', 'string', FieldClassification::Rule),
                    'fax' => $this->profileField('fax', 'string', FieldClassification::Rule),
                ]),
            ],
            [],
            'dir',
        );
        $scope = new AnonymizationScope([
            Country::class => new ScopedEntity(
                Country::class,
                'customers',
                ['id' => 'integer', 'email' => 'string', 'phone' => 'string', 'notes' => 'json', 'account' => 'integer'],
                ['id', 'account'],
                ['id' => Country::class, 'email' => Country::class],
            ),
            'App\\Entity\\Missing' => new ScopedEntity(
                'App\\Entity\\Missing',
                'missing_entities',
                ['id' => 'integer', 'secret' => 'string'],
                ['id'],
                ['id' => 'App\\Entity\\Missing', 'secret' => 'App\\Entity\\Missing'],
            ),
        ]);
        $validator = new ProfileValidator(new ProfileRegistry(['gdpr' => $profile]));

        $report = $validator->validate(new DumpConfig('base', entities: [Country::class]), 'gdpr', $scope, $this->directory);
        $rendered = (new TextReportRenderer())->render($report);
        $types = array_map(static fn ($issue): string => $issue->type->value, $report->issues);

        self::assertCount(6, $report->issues);
        self::assertContains(IssueType::Added->value, $types);
        self::assertContains(IssueType::TypeChanged->value, $types);
        self::assertContains(IssueType::Removed->value, $types);
        self::assertContains(IssueType::Unreviewed->value, $types);
        self::assertContains(IssueType::MissingProfile->value, $types);
        self::assertContains(IssueType::PendingFile->value, $types);
        self::assertStringContainsString('6 issues', $rendered);
        self::assertStringContainsString($entityFile, $rendered);
        self::assertStringContainsString($pendingFile, $rendered);
        self::assertStringContainsString('Fix: run  bin/console vagabit:subset:anonymization:scan base --write', $rendered);
    }

    public function testProfileCompilerSuppressesImplicitAndMissingFields(): void
    {
        $profile = new AnonymizationProfile(
            'gdpr',
            null,
            null,
            [
                'App\\Entity\\Customer' => new EntityProfile('App\\Entity\\Customer', null, [
                    'id' => $this->profileField('id', 'integer', FieldClassification::Rule, FieldRule::fromConfig(['strategy' => 'fixed', 'value' => 'bad-id'])),
                    'email' => $this->profileField('email', 'string', FieldClassification::Rule, FieldRule::fromConfig(['strategy' => 'hmac'])),
                ]),
            ],
            [],
        );
        $scope = new AnonymizationScope([
            'App\\Entity\\Customer' => new ScopedEntity(
                'App\\Entity\\Customer',
                'customers',
                ['id' => 'integer', 'email' => 'string', 'phone' => 'string'],
                ['id'],
                ['id' => 'App\\Entity\\Customer', 'email' => 'App\\Entity\\Customer', 'phone' => 'App\\Entity\\Customer'],
            ),
        ]);
        $resolver = new \Vagabit\SubsetBundle\Anonymization\Profile\EffectiveAnonymizationResolver(
            new ProfileRegistry(['gdpr' => $profile]),
            new \Vagabit\SubsetBundle\Anonymization\Profile\ProfileCompiler(),
        );
        $effective = $resolver->resolve(new DumpConfig('base', entities: ['App\\Entity\\Customer'], profile: 'gdpr'), new \Vagabit\SubsetBundle\Anonymization\AnonymizationConfig(), $scope);

        self::assertNotNull($effective);
        self::assertTrue($effective->suppressedFieldsFor(['App\\Entity\\Customer'])['id']);
        self::assertFalse($effective->suppressedFieldsFor(['App\\Entity\\Customer'])['email']);
        self::assertTrue($effective->suppressedFieldsFor(['App\\Entity\\Customer'])['phone']);
        self::assertArrayNotHasKey('id', $effective->entities['App\\Entity\\Customer'] ?? []);
    }

    public function testUnknownEntityClassIsReportedWithItsSourceFile(): void
    {
        $file = $this->directory.'/anonymization/gdpr/Unknown.yaml';
        $profile = new AnonymizationProfile(
            'gdpr',
            null,
            null,
            ['App\\Unknown\\Entity' => new EntityProfile('App\\Unknown\\Entity', $file, [])],
            [],
            'dir',
        );
        $validator = new ProfileValidator(new ProfileRegistry(['gdpr' => $profile]));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($file);
        $validator->validate(
            new DumpConfig('base', entities: ['App\\Entity\\Customer']),
            'gdpr',
            new AnonymizationScope([]),
            $this->directory,
        );
    }

    public function testTableColumnTypeChangesAndNotNullWithoutDefaultAreReported(): void
    {
        $profile = new AnonymizationProfile(
            'gdpr',
            null,
            null,
            [],
            [
                'legacy_records' => new \Vagabit\SubsetBundle\Anonymization\Profile\TableProfile('legacy_records', [
                    'external_id' => $this->profileField('external_id', 'integer', FieldClassification::Keep),
                ]),
            ],
        );
        $scope = new AnonymizationScope([], [
            'legacy_records' => [
                'external_id' => ['type' => 'string', 'notnull' => true, 'default' => null],
            ],
        ]);
        $validator = new ProfileValidator(new ProfileRegistry(['gdpr' => $profile]));

        $report = $validator->validate(
            new DumpConfig('unmapped', entities: ['App\\Entity\\Customer'], options: new \Vagabit\SubsetBundle\Config\DumpOptions(dumpUnmappedColumns: true)),
            'gdpr',
            $scope,
            $this->directory,
        );
        $types = array_map(static fn ($issue): string => $issue->type->value, $report->issues);

        self::assertSame([IssueType::TypeChanged->value, IssueType::UnmappedColumn->value], $types);
        self::assertStringContainsString('NOT NULL unmapped column has no database default', (new TextReportRenderer())->render($report));
    }

    private function profileField(string $name, string $type, FieldClassification $classification, ?FieldRule $rule = null): ProfileField
    {
        return new ProfileField($name, $type, $classification, $rule);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}