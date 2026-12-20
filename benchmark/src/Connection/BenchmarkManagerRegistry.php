<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Connection;

use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;

/**
 * Minimal single-manager registry, so benchmarks can call the bundle services without a Symfony kernel.
 * Return types match doctrine/persistence 4 and remain compatible with the untyped persistence 3 interface.
 *
 * @internal
 */
final class BenchmarkManagerRegistry implements ManagerRegistry
{
    public function __construct(private readonly EntityManager $entityManager)
    {
    }

    public function getDefaultConnectionName(): string
    {
        return 'default';
    }

    public function getConnection($name = null): object
    {
        return $this->entityManager->getConnection();
    }

    public function getConnections(): array
    {
        return ['default' => $this->entityManager->getConnection()];
    }

    public function getConnectionNames(): array
    {
        return ['default' => 'default'];
    }

    public function getDefaultManagerName(): string
    {
        return 'default';
    }

    public function getManager($name = null): ObjectManager
    {
        return $this->entityManager;
    }

    public function getManagers(): array
    {
        return ['default' => $this->entityManager];
    }

    public function resetManager($name = null): ObjectManager
    {
        return $this->entityManager;
    }

    public function getAliasNamespace($alias): string
    {
        throw new \LogicException('Benchmark aliases are not configured.');
    }

    public function getManagerNames(): array
    {
        return ['default' => EntityManager::class];
    }

    public function getRepository($persistentObject, $persistentManagerName = null): ObjectRepository
    {
        return $this->entityManager->getRepository($persistentObject);
    }

    public function getManagerForClass($class): ?ObjectManager
    {
        try {
            return $this->entityManager->getMetadataFactory()->isTransient($class) ? null : $this->entityManager;
        } catch (\Throwable) {
            return null;
        }
    }
}
