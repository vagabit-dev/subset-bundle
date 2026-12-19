<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

final class Manifest
{
    public const FORMAT_VERSION = 1;

    /** @param array<string, ManifestEntry> $entries */
    public function __construct(
        public readonly string $dump,
        public readonly \DateTimeImmutable $createdAt,
        public readonly string $configHash,
        public readonly array $entries,
    ) {
        if ($dump === '') {
            throw new \InvalidArgumentException('A manifest dump name cannot be empty.');
        }
        if ($configHash === '') {
            throw new \InvalidArgumentException('A manifest configuration hash cannot be empty.');
        }
        foreach ($entries as $key => $entry) {
            if (!is_string($key) || $key === '' || !$entry instanceof ManifestEntry) {
                throw new \InvalidArgumentException('Manifest entries must map non-empty record keys to ManifestEntry values.');
            }
        }
    }
}