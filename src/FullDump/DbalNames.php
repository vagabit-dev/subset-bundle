<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Resolves platform and type names in a way compatible with both DBAL 3 and DBAL 4
 * (DBAL 4 removed AbstractPlatform::getName() and Type::getName()).
 *
 * @internal
 */
final class DbalNames
{
    /**
     * Returns a lowercase platform identifier containing "mysql", "postgres", "sqlite", ... .
     */
    public static function platform(AbstractPlatform $platform): string
    {
        if ($platform instanceof AbstractMySQLPlatform) {
            return 'mysql';
        }
        if (method_exists($platform, 'getName')) {
            return strtolower((string) $platform->getName());
        }
        $class = $platform::class;
        $short = substr($class, (int) strrpos($class, '\\') + 1);

        return strtolower(preg_replace('/Platform$/', '', $short) ?? $short);
    }

    public static function type(Type $type): string
    {
        return Type::getTypeRegistry()->lookupName($type);
    }
}
