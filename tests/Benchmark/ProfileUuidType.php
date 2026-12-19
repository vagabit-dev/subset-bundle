<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Benchmark;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

final class ProfileUuidType extends Type
{
    public const NAME = 'profile_uuid';

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): mixed
    {
        return $value instanceof ProfileUuid ? $value->value : $value;
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): mixed
    {
        return $value === null || $value instanceof ProfileUuid ? $value : new ProfileUuid((string) $value);
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getStringTypeDeclarationSQL($column);
    }

    public function getName(): string
    {
        return self::NAME;
    }
}