<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Seed;

/**
 * Dataset sizes. A scale is the approximate total number of source rows; the customer count is derived from it so
 * that every customer brings about {@see self::ROWS_PER_CUSTOMER} rows (address, tags, orders, lines, audit log).
 *
 * @internal
 */
final class Scale
{
    public const TARGET_ROWS = ['100k' => 100_000, '300k' => 300_000, '1m' => 1_000_000, '3m' => 3_000_000, '10m' => 10_000_000];
    public const PRODUCTS = ['100k' => 1_000, '300k' => 3_000, '1m' => 10_000, '3m' => 25_000, '10m' => 50_000];
    public const COUNTRIES = 250;
    public const TAGS = 500;
    /** 1 customer + 1 address + 2 tags + ~5 orders + ~20 order lines + 3 audit log rows. */
    public const ROWS_PER_CUSTOMER = 32;

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::TARGET_ROWS);
    }

    public static function assertValid(string $scale): void
    {
        if (!isset(self::TARGET_ROWS[$scale])) {
            throw new \InvalidArgumentException(sprintf('Unknown scale "%s"; expected one of: %s.', $scale, implode(', ', self::names())));
        }
    }

    public static function customers(string $scale): int
    {
        self::assertValid($scale);

        return intdiv(self::TARGET_ROWS[$scale] - self::COUNTRIES - self::TAGS - self::PRODUCTS[$scale], self::ROWS_PER_CUSTOMER);
    }

    public static function products(string $scale): int
    {
        self::assertValid($scale);

        return self::PRODUCTS[$scale];
    }
}
