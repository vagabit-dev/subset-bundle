<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Profile;

final class EntityProfile
{
    /** @param array<string, ProfileField> $fields */
    public function __construct(
        public readonly string $class,
        public readonly ?string $file,
        public readonly array $fields,
    ) {
    }
}