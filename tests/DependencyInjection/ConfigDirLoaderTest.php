<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\DependencyInjection\ConfigDirLoader;
use Vagabit\SubsetBundle\DependencyInjection\Configuration;
use Vagabit\SubsetBundle\DependencyInjection\VagabitSubsetExtension;

final class ConfigDirLoaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/subset-config-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testLoadsDumpAndProfileFilesAndRegistersDirectoryResource(): void
    {
        $this->write('dumps/behat_base.yaml', "entities:\n  - App\\Entity\\Customer\n");
        $this->write('anonymization/gdpr/Customer.yaml', <<<'YAML'
entity: App\Entity\Customer
fields:
  id: { type: integer, keep: true }
  email: { type: string, strategy: hmac, length: 16 }
  phone: { type: string, rule: ~ }
YAML);
        $this->write('anonymization/gdpr/pending/ignored.yaml', "not: a profile field\n");
        $this->write('anonymization/gdpr/Customer.pending.yaml', "not: a profile field\n");
        $this->write('anonymization/gdpr/tables.yaml', <<<'YAML'
tables:
  legacy_table:
    raw_data: { type: string, strategy: hmac, length: 16 }
    source: { type: string, keep: true }
YAML);

        $container = new ContainerBuilder();
        $loaded = (new ConfigDirLoader())->load($this->directory, [], [], $container);
        $registry = new ProfileRegistry($loaded['profiles']);
        $profile = $registry->get('gdpr');

        self::assertArrayHasKey('behat_base', $loaded['dumps']);
        self::assertArrayHasKey('App\\Entity\\Customer', $profile->entities);
        self::assertSame($this->directory.'/anonymization/gdpr/Customer.yaml', $profile->entities['App\\Entity\\Customer']->file);
        self::assertCount(1, $profile->entities);
        self::assertSame('hmac', $profile->tables['legacy_table']->columns['raw_data']->rule->strategy);
        self::assertSame('keep', $profile->tables['legacy_table']->columns['source']->classification->value);
        self::assertCount(1, $container->getResources());
    }

    public function testRejectsDuplicateDumpNamesAcrossConfigSources(): void
    {
        $file = $this->write('dumps/behat_base.yaml', "entities:\n  - App\\Entity\\Customer\n");

        try {
            (new ConfigDirLoader())->load($this->directory, ['behat_base' => []], [], new ContainerBuilder());
            self::fail('Expected duplicate dump configuration to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('behat_base', $exception->getMessage());
            self::assertStringContainsString($file, $exception->getMessage());
        }
    }

    public function testRejectsDuplicateEntityClassAndNamesBothFiles(): void
    {
        $first = $this->write('anonymization/gdpr/Customer.yaml', "entity: App\\Entity\\Customer\nfields: { email: { type: string, keep: true } }\n");
        $second = $this->write('anonymization/gdpr/CustomerCopy.yaml', "entity: App\\Entity\\Customer\nfields: { email: { type: string, keep: true } }\n");

        try {
            (new ConfigDirLoader())->load($this->directory, [], [], new ContainerBuilder());
            self::fail('Expected duplicate entity classes to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString($first, $exception->getMessage());
            self::assertStringContainsString($second, $exception->getMessage());
        }
    }

    public function testStringProfileFormIsNormalizedAndValidated(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'anonymization_profiles' => [
                'gdpr' => [
                    'entities' => [
                        'App\\Entity\\Customer' => [
                            'email' => ['type' => 'string', 'strategy' => 'hmac'],
                        ],
                    ],
                ],
            ],
            'dumps' => [
                'behat_base' => [
                    'entities' => ['App\\Entity\\Customer'],
                    'anonymization' => 'gdpr',
                ],
            ],
        ]]);

        self::assertSame('gdpr', $config['dumps']['behat_base']['anonymization']['profile']);
        self::assertFalse($config['dumps']['behat_base']['allow_plain']);
    }

    public function testSimpleProfilesAcceptValidatedTableRules(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'anonymization_profiles' => [
                'gdpr' => [
                    'tables' => [
                        'legacy_records' => [
                            'external_id' => ['type' => 'string', 'strategy' => 'hmac', 'length' => 16],
                            'source' => ['type' => 'string', 'keep' => true],
                        ],
                    ],
                ],
            ],
        ]]);

        self::assertSame('hmac', $config['anonymization_profiles']['gdpr']['tables']['legacy_records']['external_id']['strategy']);
        self::assertTrue($config['anonymization_profiles']['gdpr']['tables']['legacy_records']['source']['keep']);
    }

    public function testBareNullProfileFieldIsRejectedWithRuleHint(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('rule: ~');

        Configuration::processEntityProfileFile([
            'entity' => 'App\\Entity\\Customer',
            'fields' => ['phone' => null],
        ]);
    }

    public function testTableProfileRulesRejectContextDependentStrategies(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('fixed/null/hmac');

        Configuration::processTableProfileFile([
            'tables' => [
                'legacy_records' => [
                    'external_id' => ['type' => 'string', 'strategy' => 'field', 'field' => 'id'],
                ],
            ],
        ]);
    }

    public function testExtensionLoadsDirectoryProfilesAndBindsDumpReferences(): void
    {
        $this->write('dumps/behat_base.yaml', <<<'YAML'
entities:
  - App\Entity\Customer
anonymization: gdpr
YAML);
        $this->write('anonymization/gdpr/Customer.yaml', <<<'YAML'
entity: App\Entity\Customer
fields:
  email: { type: string, strategy: hmac }
YAML);

        $container = new ContainerBuilder();
        (new VagabitSubsetExtension())->load([['config_dir' => $this->directory]], $container);

        self::assertSame('gdpr', $container->getParameter('vagabit_subset.dumps')['behat_base']['profile']);
        self::assertArrayHasKey('gdpr', $container->getParameter('vagabit_subset.anonymization_profiles'));
        self::assertNotEmpty(array_filter(
            $container->getResources(),
            static fn (mixed $resource): bool => $resource instanceof DirectoryResource,
        ));
    }

    public function testDirectoryLoadingIsOptInByDefault(): void
    {
        $projectDirectory = $this->directory.'/project';
        $this->write('project/config/subset/dumps/unrelated.yaml', "not: [valid\n");
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $projectDirectory);

        (new VagabitSubsetExtension())->load([], $container);

        self::assertNull((new Processor())->processConfiguration(new Configuration(), [])['config_dir']);
        self::assertFalse($container->getParameter('vagabit_subset.config_dir_enabled'));
        self::assertSame($projectDirectory.'/config/subset', $container->getParameter('vagabit_subset.config_dir'));
        self::assertSame([], $container->getParameter('vagabit_subset.dumps'));
    }

    public function testExtensionRejectsDumpWithUnknownProfile(): void
    {
        $this->write('dumps/behat_base.yaml', <<<'YAML'
entities:
  - App\Entity\Customer
anonymization: missing
YAML);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown anonymization profile "missing"');
        (new VagabitSubsetExtension())->load([['config_dir' => $this->directory]], new ContainerBuilder());
    }

    private function write(string $relativePath, string $contents): string
    {
        $path = $this->directory.'/'.$relativePath;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);

        return $path;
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