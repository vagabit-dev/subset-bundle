<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization\Scan;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Vagabit\SubsetBundle\Anonymization\Profile\AnonymizationProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\EntityProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;
use Vagabit\SubsetBundle\Anonymization\Scan\PendingGenerator;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileFileLocator;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileWriter;
use Vagabit\SubsetBundle\Anonymization\Scan\YamlDumper;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopedEntity;

final class ProfileWriterTest extends TestCase
{
    private string $root;
    private string $configDirectory;
    private string $projectDirectory;
    private ProfileWriter $writer;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/subset-profile-writer-'.bin2hex(random_bytes(6));
        $this->configDirectory = $this->root.'/config/subset';
        $this->projectDirectory = $this->root;
        mkdir($this->configDirectory, 0777, true);
        $yamlDumper = new YamlDumper();
        $this->writer = new ProfileWriter(
            new ProfileFileLocator($this->configDirectory, $this->projectDirectory),
            $yamlDumper,
            new PendingGenerator($yamlDumper),
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testNewProfileWritesCompleteEntityFileWithImplicitKeeps(): void
    {
        $scope = new AnonymizationScope([
            'App\\Entity\\Customer' => new ScopedEntity(
                'App\\Entity\\Customer',
                'customers',
                ['id' => 'integer', 'email' => 'string'],
                ['id'],
                ['id' => 'App\\Entity\\Customer', 'email' => 'App\\Entity\\Customer'],
            ),
        ]);

        $result = $this->writer->generate('gdpr', null, $scope, 'dir');
        $path = $this->configDirectory.'/anonymization/gdpr/Customer.yaml';
        self::assertArrayHasKey($path, $result->files);

        $parsed = Yaml::parse($result->files[$path]);
        self::assertSame(['type' => 'integer', 'keep' => true], $parsed['fields']['id']);
        self::assertSame(['type' => 'string', 'rule' => null], $parsed['fields']['email']);
        $this->writer->write($result);
        self::assertFileExists($path);
    }

    public function testExistingProfileGeneratesOnlyIdempotentPendingDifferences(): void
    {
        $entityFile = $this->configDirectory.'/anonymization/gdpr/Customer.yaml';
        mkdir(dirname($entityFile), 0777, true);
        $original = "entity: App\\Entity\\Customer\nfields: {}\n";
        file_put_contents($entityFile, $original);
        $profile = new AnonymizationProfile('gdpr', null, null, [
            'App\\Entity\\Customer' => new EntityProfile('App\\Entity\\Customer', $entityFile, [
                'id' => new ProfileField('id', 'integer', FieldClassification::Keep),
                'email' => new ProfileField('email', 'string', FieldClassification::Review),
                'fax' => new ProfileField('fax', 'string', FieldClassification::Keep),
            ]),
        ], [], 'dir', dirname($entityFile));
        $scope = new AnonymizationScope([
            'App\\Entity\\Customer' => new ScopedEntity(
                'App\\Entity\\Customer',
                'customers',
                ['id' => 'integer', 'email' => 'json', 'phone' => 'string'],
                ['id'],
                ['id' => 'App\\Entity\\Customer', 'email' => 'App\\Entity\\Customer', 'phone' => 'App\\Entity\\Customer'],
            ),
        ]);

        $first = $this->writer->generate('gdpr', $profile, $scope, 'dir');
        $pending = $this->configDirectory.'/anonymization/gdpr/Customer.pending.yaml';
        self::assertSame([$pending], array_keys($first->files));
        $parsed = Yaml::parse($first->files[$pending]);
        self::assertSame(['phone' => ['type' => 'string', 'rule' => null]], $parsed['added']);
        self::assertSame(['fax'], $parsed['removed']);
        self::assertSame(['from' => 'string', 'to' => 'json', 'rule' => null], $parsed['changed']['email']);
        self::assertSame($original, file_get_contents($entityFile));

        $this->writer->write($first);
        $second = $this->writer->generate('gdpr', $profile, $scope, 'dir');
        self::assertSame($first->files[$pending], $second->files[$pending]);
        self::assertSame([], $second->deleteFiles);
    }

    public function testConfigTargetWritesDedicatedPackageFileAndPreservesExistingSettings(): void
    {
        $packageDirectory = $this->projectDirectory.'/config/packages';
        mkdir($packageDirectory, 0777, true);
        file_put_contents($packageDirectory.'/subset.yaml', "vagabit_subset:\n  output_dir: /old\n");
        $ownedFile = $packageDirectory.'/subset_anonymization.yaml';
        file_put_contents($ownedFile, "vagabit_subset:\n  output_dir: /owned\n");
        $scope = new AnonymizationScope([
            'App\\Entity\\Customer' => new ScopedEntity(
                'App\\Entity\\Customer',
                'customers',
                ['id' => 'integer'],
                ['id'],
                ['id' => 'App\\Entity\\Customer'],
            ),
        ]);

        $result = $this->writer->generate('gdpr', null, $scope, 'config');
        self::assertArrayHasKey($ownedFile, $result->files);
        $this->writer->write($result);
        $owned = Yaml::parseFile($ownedFile);

        self::assertSame('/owned', $owned['vagabit_subset']['output_dir']);
        self::assertSame(['type' => 'integer', 'keep' => true], $owned['vagabit_subset']['anonymization_profiles']['gdpr']['entities']['App\\Entity\\Customer']['id']);
        self::assertSame("vagabit_subset:\n  output_dir: /old\n", file_get_contents($packageDirectory.'/subset.yaml'));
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