<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

final class ManifestEntry
{
    public function __construct(
        public readonly string $entity,
        public readonly ?string $fingerprint,
        public readonly ?string $version,
    ) {
        if ($entity === '') {
            throw new \InvalidArgumentException('A manifest entry entity cannot be empty.');
        }
    }
}