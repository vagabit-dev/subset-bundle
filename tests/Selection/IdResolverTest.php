<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Selection;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Selection\IdFileReader;
use Vagabit\SubsetBundle\Selection\IdResolver;
use Vagabit\SubsetBundle\Selection\IdSelectorInterface;

final class IdResolverTest extends TestCase
{
    public function testResolvesNoArgumentSelectorClass(): void
    {
        $resolver = new IdResolver(new IdFileReader());
        $ids = $resolver->resolve(new EntitySelection(
            'App\\Entity\\Example',
            selector: TestIdSelector::class,
            selectorOptions: ['id' => 42],
        ), $this->createMock(EntityManagerInterface::class));

        self::assertSame([42], $ids);
    }

    public function testResolvesSelectorFromServiceContainer(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $selector = $this->createMock(IdSelectorInterface::class);
        $selector->expects(self::once())
            ->method('selectIds')
            ->with($entityManager, 'App\\Entity\\Example', ['source' => 'service'])
            ->willReturn(['service-id']);
        $services = $this->createMock(ContainerInterface::class);
        $services->expects(self::once())->method('has')->with('example_selector')->willReturn(true);
        $services->expects(self::once())->method('get')->with('example_selector')->willReturn($selector);

        $ids = (new IdResolver(new IdFileReader(), $services))->resolve(new EntitySelection(
            'App\\Entity\\Example',
            selector: 'example_selector',
            selectorOptions: ['source' => 'service'],
        ), $entityManager);

        self::assertSame(['service-id'], $ids);
    }
}

final class TestIdSelector implements IdSelectorInterface
{
    public function selectIds(EntityManagerInterface $entityManager, string $entityClass, array $options = []): iterable
    {
        return [$options['id']];
    }
}