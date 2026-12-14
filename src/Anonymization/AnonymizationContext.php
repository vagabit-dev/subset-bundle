<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization;

use Doctrine\ORM\EntityManagerInterface;

final class AnonymizationContext
{
    /** @param array<string, mixed> $identifier @param array<string, mixed> $options */
    public function __construct(
        public readonly EntityManagerInterface $entityManager,
        public readonly object $entity,
        public readonly string $entityClass,
        public readonly string $field,
        public readonly array $identifier,
        public readonly mixed $databaseValue,
        public readonly array $options = [],
    ) {
    }
}