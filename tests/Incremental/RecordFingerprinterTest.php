<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Incremental;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Incremental\RecordFingerprinter;

final class RecordFingerprinterTest extends TestCase
{
    public function testAssociativeKeysAreSortedBeforeHashing(): void
    {
        $fingerprinter = new RecordFingerprinter();

        self::assertSame(
            $fingerprinter->fingerprint(['id' => 1, 'name' => 'example']),
            $fingerprinter->fingerprint(['name' => 'example', 'id' => 1]),
        );
    }

    public function testDifferentValuesProduceDifferentFingerprints(): void
    {
        $fingerprinter = new RecordFingerprinter();

        self::assertNotSame(
            $fingerprinter->fingerprint(['value' => 'before']),
            $fingerprinter->fingerprint(['value' => 'after']),
        );
        self::assertNotSame(
            $fingerprinter->fingerprint(['value' => 1]),
            $fingerprinter->fingerprint(['value' => 1.0]),
        );
    }

    public function testBinaryStringsAndStreamsUseTheirContentsAndStreamsKeepTheirPosition(): void
    {
        $fingerprinter = new RecordFingerprinter();
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, "\x00\xFF\x10");
        fseek($stream, 1);

        $streamFingerprint = $fingerprinter->fingerprint(['payload' => $stream]);

        self::assertSame(1, ftell($stream));
        self::assertSame(
            $fingerprinter->fingerprint(['payload' => "\x00\xFF\x10"]),
            $streamFingerprint,
        );

        fclose($stream);
    }

    public function testDateTimeValuesAreNormalized(): void
    {
        $fingerprinter = new RecordFingerprinter();

        self::assertSame(
            $fingerprinter->fingerprint(['updated_at' => new \DateTimeImmutable('2024-05-01T10:00:00.123456+00:00')]),
            $fingerprinter->fingerprint(['updated_at' => new \DateTimeImmutable('2024-05-01T10:00:00.123456+00:00')]),
        );
    }
}