<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Selection;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Selection\IdListParser;

final class IdListParserTest extends TestCase
{
    public function testParsesScalarAndCompositeIdentifiers(): void
    {
        $parser = new IdListParser();

        self::assertSame([
            '42',
            '-7',
            '550e8400-e29b-41d4-a716-446655440000',
            ['order' => '1', 'line' => '2'],
            ['order' => '1', 'line' => '3'],
        ], $parser->parse(' 42, -7, 550e8400-e29b-41d4-a716-446655440000, order=1;line=2,order=1;line=3 '));
    }

    public function testRejectsEmptyItemsAndMalformedCompositeIdentifiers(): void
    {
        $parser = new IdListParser();
        foreach (['', '1,,2', ',1', '1, ', 'a=1;b', '=1', 'a=', 'a=1;a=2', 'a=1;'] as $input) {
            try {
                $parser->parse($input);
                self::fail(sprintf('Expected "%s" to be rejected.', $input));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}