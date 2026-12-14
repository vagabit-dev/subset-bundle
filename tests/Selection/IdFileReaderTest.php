<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Selection;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Selection\IdFileReader;

final class IdFileReaderTest extends TestCase
{
    public function testReadsTextJsonAndCsvIdentifierLists(): void
    {
        $reader = new IdFileReader();
        $fixtureDirectory = __DIR__.'/../Fixtures/Ids';

        self::assertSame(['1001', '1002'], $reader->read($fixtureDirectory.'/ids.txt'));
        self::assertSame([1001, 1002], $reader->read($fixtureDirectory.'/ids.json'));
        self::assertSame(['1001', '1002'], $reader->read($fixtureDirectory.'/scalar.csv'));
        self::assertSame([['locale' => 'en', 'messageKey' => 'from-csv']], $reader->read($fixtureDirectory.'/composite.csv'));
        self::assertSame([['locale' => 'en', 'messageKey' => 'from-file']], $reader->read($fixtureDirectory.'/composite.json'));
    }

    public function testIgnoresHashComments(): void
    {
        $reader = new IdFileReader();
        $fixtureDirectory = __DIR__.'/../Fixtures/Ids';

        self::assertSame(['1001', '1002', 'ref#7'], $reader->read($fixtureDirectory.'/commented.txt'));
        self::assertSame([1001, 'ref#7'], $reader->read($fixtureDirectory.'/commented.json'));
        self::assertSame(
            [['locale' => 'en', 'messageKey' => 'from-csv'], ['locale' => 'it', 'messageKey' => '#tagged']],
            $reader->read($fixtureDirectory.'/commented.csv'),
        );
    }

    public function testRejectsMissingFiles(): void
    {
        $this->expectException(\RuntimeException::class);
        (new IdFileReader())->read(__DIR__.'/../Fixtures/Ids/not-found.txt');
    }
}