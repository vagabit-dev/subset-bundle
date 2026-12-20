<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization\Scan;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Vagabit\SubsetBundle\Anonymization\Profile\AnonymizationProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\EntityProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;
use Vagabit\SubsetBundle\Anonymization\Profile\TableProfile;
use Vagabit\SubsetBundle\Anonymization\Scan\PendingMerger;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileFileLocator;
use Vagabit\SubsetBundle\Anonymization\Scan\YamlDumper;

final class PendingMergerTest extends TestCase
{
    private string $root;
    private string $configDirectory;
    private PendingMerger $merger;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/subset-pending-merge-'.bin2hex(random_bytes(6));
        $this->configDirectory = $this->root.'/config/subset';
        mkdir($this->configDirectory, 0777, true);
        $this->merger = new PendingMerger(new ProfileFileLocator($this->configDirectory, $this->root), new YamlDumper());
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testMergesReviewedEntityDeltasAndDeletesFullyReviewedPendingFile(): void
    {
        $directory = $this->configDirectory.'/anonymization/gdpr';
        mkdir($directory, 0777, true);
        $entityFile = $directory.'/Customer.yaml';
        $pendingFile = $directory.'/Customer.pending.yaml';
        file_put_contents($entityFile, <<<'YAML'
entity: App\Entity\Customer
fields:
  email: { type: string, strategy: hmac, length: 16 }
  fax: { type: string, keep: true }
  id: { type: integer, keep: true }
YAML);
        file_put_contents($pendingFile, <<<'YAML'
entity: App\Entity\Customer
added:
  phone: { type: string, keep: true }
removed: [fax]
changed:
  email: { from: string, to: json, rule: { strategy: hmac, length: 8 } }
YAML);
        $profile = $this->profile($entityFile);

        $result = $this->merger->merge('gdpr', $profile, 'dir');
        $merged = Yaml::parseFile($entityFile);

        self::assertSame(['type' => 'json', 'strategy' => 'hmac', 'algorithm' => 'sha256', 'length' => 8], $merged['fields']['email']);
        self::assertSame(['type' => 'string', 'keep' => true], $merged['fields']['phone']);
        self::assertArrayNotHasKey('fax', $merged['fields']);
        self::assertFileDoesNotExist($pendingFile);
        self::assertSame([$entityFile], $result->updatedFiles);
        self::assertSame([$pendingFile], $result->removedPendingFiles);
    }

    public function testKeepsPendingFileWhileReviewMarkersRemain(): void
    {
        $directory = $this->configDirectory.'/anonymization/gdpr';
        mkdir($directory, 0777, true);
        $entityFile = $directory.'/Customer.yaml';
        $pendingFile = $directory.'/Customer.pending.yaml';
        file_put_contents($entityFile, "entity: App\\Entity\\Customer\nfields:\n  id: { type: integer, keep: true }\n");
        file_put_contents($pendingFile, "entity: App\\Entity\\Customer\nadded:\n  phone: { type: string, rule: ~ }\n");
        $profile = $this->profile($entityFile);

        $result = $this->merger->merge('gdpr', $profile, 'dir');

        self::assertFileExists($pendingFile);
        self::assertSame([$pendingFile], $result->pendingFiles);
        self::assertSame(['type' => 'string', 'rule' => null], Yaml::parseFile($entityFile)['fields']['phone']);
    }

    public function testMergesTableDeltasAndKeepsUnreviewedTablePendingFile(): void
    {
        $directory = $this->configDirectory.'/anonymization/gdpr';
        mkdir($directory, 0777, true);
        $tableFile = $directory.'/tables.yaml';
        $pendingFile = $directory.'/tables.pending.yaml';
        file_put_contents($tableFile, <<<'YAML'
tables:
  legacy_records:
    old_column: { type: string, keep: true }
    tracked: { type: string, strategy: hmac }
YAML);
        file_put_contents($pendingFile, <<<'YAML'
tables:
  legacy_records:
    added:
      new_column: { type: integer, keep: true }
    removed: [old_column]
    changed:
      tracked: { from: string, to: json, rule: ~ }
YAML);
        $profile = new AnonymizationProfile('gdpr', null, null, [], [
            'legacy_records' => new TableProfile('legacy_records', [
                'old_column' => new ProfileField('old_column', 'string', FieldClassification::Keep),
                'tracked' => new ProfileField('tracked', 'string', FieldClassification::Review),
            ], $tableFile),
        ], 'dir', $directory);

        $result = $this->merger->merge('gdpr', $profile, 'dir');
        $tables = Yaml::parseFile($tableFile)['tables']['legacy_records'];

        self::assertSame(['type' => 'integer', 'keep' => true], $tables['new_column']);
        self::assertSame(['type' => 'json', 'rule' => null], $tables['tracked']);
        self::assertArrayNotHasKey('old_column', $tables);
        self::assertSame([$pendingFile], $result->pendingFiles);
    }

    public function testConfigTargetMergesOnlyDedicatedProfileFile(): void
    {
        $packageDirectory = $this->root.'/config/packages';
        mkdir($packageDirectory, 0777, true);
        file_put_contents($packageDirectory.'/subset.yaml', "vagabit_subset:\n  output_dir: /untouched\n");
        $configFile = $packageDirectory.'/subset_anonymization.yaml';
        file_put_contents($configFile, <<<'YAML'
vagabit_subset:
  anonymization_profiles:
    gdpr:
      entities:
        App\Entity\Customer:
          id: { type: integer, keep: true }
YAML);
        $pendingDirectory = $this->configDirectory.'/pending/gdpr';
        mkdir($pendingDirectory, 0777, true);
        $pendingFile = $pendingDirectory.'/Customer.pending.yaml';
        file_put_contents($pendingFile, "entity: App\\Entity\\Customer\nadded:\n  phone: { type: string, keep: true }\n");
        $profile = new AnonymizationProfile('gdpr', null, null, [
            'App\\Entity\\Customer' => new EntityProfile('App\\Entity\\Customer', null, [
                'id' => new ProfileField('id', 'integer', FieldClassification::Keep),
            ]),
        ], [], 'config');

        $result = $this->merger->merge('gdpr', $profile, 'config');
        $merged = Yaml::parseFile($configFile);

        self::assertSame(['type' => 'string', 'keep' => true], $merged['vagabit_subset']['anonymization_profiles']['gdpr']['entities']['App\\Entity\\Customer']['phone']);
        self::assertSame("vagabit_subset:\n  output_dir: /untouched\n", file_get_contents($packageDirectory.'/subset.yaml'));
        self::assertFileDoesNotExist($pendingFile);
        self::assertSame([$configFile], $result->updatedFiles);
    }

    private function profile(string $entityFile): AnonymizationProfile
    {
        return new AnonymizationProfile('gdpr', null, null, [
            'App\\Entity\\Customer' => new EntityProfile('App\\Entity\\Customer', $entityFile, []),
        ], [], 'dir', dirname($entityFile));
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