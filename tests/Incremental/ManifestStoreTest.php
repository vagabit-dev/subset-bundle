<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Incremental;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Incremental\JsonFileManifestStore;
use Vagabit\SubsetBundle\Incremental\Manifest;
use Vagabit\SubsetBundle\Incremental\ManifestEntry;

final class ManifestStoreTest extends TestCase
{
    private string $directory;

    private JsonFileManifestStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/vagabit-subset-manifest-'.bin2hex(random_bytes(6));
        $this->store = new JsonFileManifestStore($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (['sample', 'broken', 'future'] as $dump) {
            $path = $this->directory.'/'.$dump.'.manifest.json';
            if (file_exists($path)) {
                unlink($path);
            }
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testRoundTripsManifestAndUsesAtomicReplacement(): void
    {
        $manifest = new Manifest(
            'sample',
            new \DateTimeImmutable('2024-05-01T10:00:00.123456+00:00'),
            str_repeat('a', 64),
            ['App\\Entity\\Order:42@orders' => new ManifestEntry('App\\Entity\\Order', str_repeat('b', 64), '2024-05-01')],
        );

        $this->store->save($manifest);
        $loaded = $this->store->load('sample');

        self::assertNotNull($loaded);
        self::assertSame($manifest->dump, $loaded->dump);
        self::assertSame($manifest->createdAt->format('Y-m-d\TH:i:s.uP'), $loaded->createdAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame($manifest->configHash, $loaded->configHash);
        self::assertSame('App\\Entity\\Order', $loaded->entries['App\\Entity\\Order:42@orders']->entity);
        self::assertSame(str_repeat('b', 64), $loaded->entries['App\\Entity\\Order:42@orders']->fingerprint);
        self::assertSame('2024-05-01', $loaded->entries['App\\Entity\\Order:42@orders']->version);
        self::assertSame([], glob($this->directory.'/.manifest-*'));
    }

    public function testMissingManifestReturnsNull(): void
    {
        self::assertNull($this->store->load('sample'));
    }

    public function testCorruptManifestHasClearError(): void
    {
        mkdir($this->directory, 0775, true);
        file_put_contents($this->directory.'/broken.manifest.json', '{invalid');

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('contains invalid JSON');
        $this->store->load('broken');
    }

    public function testUnknownManifestFormatVersionIsRejected(): void
    {
        mkdir($this->directory, 0775, true);
        file_put_contents($this->directory.'/future.manifest.json', json_encode([
            'format' => Manifest::FORMAT_VERSION + 1,
            'dump' => 'future',
            'created_at' => '2024-05-01T10:00:00+00:00',
            'config_hash' => str_repeat('a', 64),
            'entries' => new \stdClass(),
        ], JSON_THROW_ON_ERROR));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('unsupported format version');
        $this->store->load('future');
    }

    public function testDumpNameCannotEscapeManifestDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store->load('../outside');
    }
}