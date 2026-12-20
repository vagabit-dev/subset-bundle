<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Command;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Profile\AnonymizationProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\EntityProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;
use Vagabit\SubsetBundle\Anonymization\Scan\PendingGenerator;
use Vagabit\SubsetBundle\Anonymization\Scan\PendingMerger;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileFileLocator;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileWriter;
use Vagabit\SubsetBundle\Anonymization\Scan\YamlDumper;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopeResolver;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidator;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\GithubReportRenderer;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\JsonReportRenderer;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\TextReportRenderer;
use Vagabit\SubsetBundle\Command\AnonymizationScanCommand;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpRegistry;
use Vagabit\SubsetBundle\Dumper\AssociationPolicy;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;

final class AnonymizationScanCommandTest extends TestCase
{
    private EntityManager $entityManager;
    private string $root;
    private string $configDirectory;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/subset-scan-command-'.bin2hex(random_bytes(6));
        $this->configDirectory = $this->root.'/config/subset';
        mkdir($this->configDirectory, 0777, true);
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Entity'], true);
        if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->entityManager = method_exists(EntityManager::class, 'create')
            ? EntityManager::create($connection, $configuration)
            : new EntityManager($connection, $configuration);
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        if ($this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
        $this->removeDirectory($this->root);
    }

    public function testCheckReturnsSuccessAndSupportsJsonAndGithubFormats(): void
    {
        $profile = [
            'entities' => [
                Country::class => [
                    'id' => ['type' => 'integer', 'keep' => true],
                    'name' => ['type' => 'string', 'keep' => true],
                ],
            ],
        ];
        $command = $this->createCommand(new ProfileRegistry(['gdpr' => $profile]), new DumpConfig('country', entities: [Country::class], profile: 'gdpr'));

        $json = new CommandTester($command);
        self::assertSame(0, $json->execute(['dumps' => ['country'], '--check' => true, '--format' => 'json']));
        self::assertStringContainsString('"issueCount": 0', $json->getDisplay());

        $github = new CommandTester($command);
        self::assertSame(0, $github->execute(['dumps' => ['country'], '--check' => true, '--format' => 'github']));
        self::assertStringContainsString('is valid for dump "country"', $github->getDisplay());
    }

    public function testCheckForMissingProfileFailsAndWriteCreatesCompleteEntityFile(): void
    {
        $command = $this->createCommand(new ProfileRegistry(), new DumpConfig('country', entities: [Country::class], profile: 'gdpr'));

        $check = new CommandTester($command);
        self::assertSame(1, $check->execute(['dumps' => ['country'], '--check' => true]));
        self::assertStringContainsString('no profile file', $check->getDisplay());

        $write = new CommandTester($command);
        self::assertSame(0, $write->execute(['dumps' => ['country'], '--write' => true, '--target' => 'dir']));
        $file = $this->configDirectory.'/anonymization/gdpr/Country.yaml';
        self::assertFileExists($file);
        $profile = Yaml::parseFile($file);
        self::assertSame(Country::class, $profile['entity']);
        self::assertSame(['type' => 'integer', 'keep' => true], $profile['fields']['id']);
        self::assertSame(['type' => 'string', 'rule' => null], $profile['fields']['name']);
    }

    public function testPreviewShowsCompleteYamlWithoutWritingFiles(): void
    {
        $command = $this->createCommand(new ProfileRegistry(), new DumpConfig('country', entities: [Country::class], profile: 'gdpr'));
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['dumps' => ['country'], '--target' => 'dir']));
        self::assertStringContainsString('Would write:', $tester->getDisplay());
        self::assertStringContainsString('rule: ~', $tester->getDisplay());
        self::assertFileDoesNotExist($this->configDirectory.'/anonymization/gdpr/Country.yaml');
    }

    public function testDirectoryWriteWarnsWhenConfigDirectoryLoadingIsDisabled(): void
    {
        $command = $this->createCommand(new ProfileRegistry(), new DumpConfig('country', entities: [Country::class], profile: 'gdpr'), false);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['dumps' => ['country'], '--write' => true, '--target' => 'dir']));
        // SymfonyStyle wraps notes at the terminal width, so the line breaks depend on the temp path length.
        $display = preg_replace('/ {2,}/', ' ', (string) preg_replace('/\s*\n\s*(?:!\s+)?/', ' ', $tester->getDisplay()));
        self::assertStringContainsString('Set vagabit_subset.config_dir to this directory to load them.', (string) $display);
    }

    public function testMergeOptionAppliesReviewedPendingEntityFile(): void
    {
        $profileDirectory = $this->configDirectory.'/anonymization/gdpr';
        mkdir($profileDirectory, 0777, true);
        $entityFile = $profileDirectory.'/Country.yaml';
        $pendingFile = $profileDirectory.'/Country.pending.yaml';
        file_put_contents($entityFile, "entity: ".Country::class."\nfields:\n  id: { type: integer, keep: true }\n");
        file_put_contents($pendingFile, "entity: ".Country::class."\nadded:\n  name: { type: string, keep: true }\n");
        $profile = new AnonymizationProfile('gdpr', null, null, [
            Country::class => new EntityProfile(Country::class, $entityFile, [
                'id' => new ProfileField('id', 'integer', FieldClassification::Keep),
            ]),
        ], [], 'dir', $profileDirectory);
        $command = $this->createCommand(new ProfileRegistry(['gdpr' => $profile]), new DumpConfig('country', entities: [Country::class], profile: 'gdpr'));
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['dumps' => ['country'], '--merge' => true, '--target' => 'dir']));
        self::assertStringContainsString('Merged: '.$entityFile, $tester->getDisplay());
        self::assertFileDoesNotExist($pendingFile);
        self::assertSame(['type' => 'string', 'keep' => true], Yaml::parseFile($entityFile)['fields']['name']);
    }

    private function createCommand(ProfileRegistry $profiles, DumpConfig $dump, bool $configDirectoryEnabled = true): AnonymizationScanCommand
    {
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getManager')->willReturn($this->entityManager);
        $mappingAccessor = new MappingAccessor();
        $scopeResolver = new ScopeResolver($mappingAccessor, new AssociationPolicy($mappingAccessor));
        $profileValidator = new ProfileValidator($profiles);
        $yamlDumper = new YamlDumper();
        $profileWriter = new ProfileWriter(
            new ProfileFileLocator($this->configDirectory, $this->root),
            $yamlDumper,
            new PendingGenerator($yamlDumper),
        );

        return new AnonymizationScanCommand(
            new DumpRegistry([$dump->name => $dump]),
            $managerRegistry,
            $profiles,
            $scopeResolver,
            $profileValidator,
            $profileWriter,
            new PendingMerger(new ProfileFileLocator($this->configDirectory, $this->root), $yamlDumper),
            new TextReportRenderer(),
            new JsonReportRenderer(),
            new GithubReportRenderer(),
            $this->configDirectory,
            $configDirectoryEnabled,
        );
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