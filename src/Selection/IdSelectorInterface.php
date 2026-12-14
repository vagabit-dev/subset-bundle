<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Selection;

use Doctrine\ORM\EntityManagerInterface;

interface IdSelectorInterface
{
    /** @param array<string, mixed> $options @return iterable<mixed> */
    public function selectIds(EntityManagerInterface $entityManager, string $entityClass, array $options = []): iterable;
}