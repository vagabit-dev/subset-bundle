<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Selection;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Vagabit\SubsetBundle\Config\EntitySelection;

final class IdResolver
{
    public function __construct(
        private readonly IdFileReader $fileReader,
        private readonly ?ContainerInterface $selectorServices = null,
    ) {
    }

    /** @return list<mixed> */
    public function resolve(EntitySelection $selection, EntityManagerInterface $entityManager): array
    {
        $ids = $selection->ids ?? [];
        if ($selection->idsFile !== null) {
            array_push($ids, ...$this->fileReader->read($selection->idsFile));
        }
        if ($selection->selector !== null) {
            $selector = $this->getSelector($selection->selector);
            foreach ($selector->selectIds($entityManager, $selection->class, $selection->selectorOptions) as $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function getSelector(string $selector): IdSelectorInterface
    {
        if ($this->selectorServices !== null && $this->selectorServices->has($selector)) {
            $service = $this->selectorServices->get($selector);
            if ($service instanceof IdSelectorInterface) {
                return $service;
            }
            throw new \InvalidArgumentException(sprintf('ID selector service "%s" must implement %s.', $selector, IdSelectorInterface::class));
        }

        if (class_exists($selector) && is_subclass_of($selector, IdSelectorInterface::class)) {
            return new $selector();
        }

        throw new \InvalidArgumentException(sprintf('ID selector "%s" is neither a registered selector service nor an instantiable %s class.', $selector, IdSelectorInterface::class));
    }
}