<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Profile;

final class TableProfile
{
    /** @param array<string, ProfileField> $columns */
    public function __construct(
        public readonly string $table,
        public readonly array $columns,
        public readonly ?string $file = null,
    ) {
    }
}