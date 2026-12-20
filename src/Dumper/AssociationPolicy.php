<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\ORM\EntityManagerInterface;
use Vagabit\SubsetBundle\Config\DumpOptions;

final class AssociationPolicy
{
    /** @var \WeakMap<object, list<array<string, mixed>>> */
    private \WeakMap $associationPlans;

    public function __construct(private readonly MappingAccessor $mappingAccessor)
    {
        $this->associationPlans = new \WeakMap();
    }

    /** @return list<array<string, mixed>> */
    public function plan(object $metadata): array
    {
        if (isset($this->associationPlans[$metadata])) {
            return $this->associationPlans[$metadata];
        }

        $plans = [];
        foreach ($this->mappingAccessor->associations($metadata) as $field => $association) {
            $owning = $this->mappingAccessor->isOwning($association);
            $toOne = $this->mappingAccessor->isToOne($association);
            $joinColumns = [];
            if ($owning && $toOne) {
                $isIdentifier = (bool) $this->mappingAccessor->value($association, 'id', false);
                foreach ($this->mappingAccessor->associationJoinColumns($association) as $joinColumn) {
                    $joinColumns[] = [
                        (string) $this->mappingAccessor->value($joinColumn, 'name', ''),
                        (string) $this->mappingAccessor->value($joinColumn, 'referencedColumnName', ''),
                        $this->mappingAccessor->value($joinColumn, 'nullable', true) !== false && !$isIdentifier,
                    ];
                }
            }

            $plans[] = [
                'field' => (string) $field,
                'association' => $association,
                'owning' => $owning,
                'toOne' => $toOne,
                'toMany' => !$toOne,
                'manyToMany' => $this->mappingAccessor->isManyToMany($association),
                'targetClass' => (string) $this->mappingAccessor->value($association, 'targetEntity', ''),
                'joinColumns' => $joinColumns,
            ];
        }

        return $this->associationPlans[$metadata] = $plans;
    }

    /** @param array<string, mixed> $plan */
    public function followsManyToMany(array $plan, string $mode): bool
    {
        return $plan['manyToMany'] && ($plan['owning']
            ? $mode !== DumpOptions::FOLLOW_MANY_TO_MANY_NONE
            : $mode === DumpOptions::FOLLOW_MANY_TO_MANY_BOTH);
    }

    /** @param list<string> $excludedClasses */
    public function isExcluded(string $class, array $excludedClasses): bool
    {
        foreach ($excludedClasses as $excludedClass) {
            if ($class === $excludedClass || is_a($class, $excludedClass, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $excludedClasses @return array<string, list<array{class: string, field: string, target: string, nullable: bool}>> */
    public function referencingIndex(EntityManagerInterface $entityManager, array $excludedClasses): array
    {
        $index = [];
        $metadataFactory = $entityManager->getMetadataFactory();
        foreach ($metadataFactory->getAllMetadata() as $metadata) {
            $class = $this->mappingAccessor->className($metadata);
            $mappedSuperclass = method_exists($metadata, 'isMappedSuperclass')
                ? $metadata->isMappedSuperclass()
                : (bool) $this->mappingAccessor->value($metadata, 'isMappedSuperclass', false);
            if ($class === '' || $mappedSuperclass || $this->isExcluded($class, $excludedClasses)) {
                continue;
            }

            foreach ($this->mappingAccessor->associations($metadata) as $field => $association) {
                if (!$this->mappingAccessor->isOwning($association) || !$this->mappingAccessor->isToOne($association)) {
                    continue;
                }

                $target = (string) $this->mappingAccessor->value($association, 'targetEntity', '');
                if ($target === '') {
                    continue;
                }

                $associationClass = (string) $this->mappingAccessor->value($association, 'sourceEntity', $class);
                if ($associationClass === '' || $metadataFactory->isTransient($associationClass)) {
                    $associationClass = $class;
                }
                if ($this->isExcluded($associationClass, $excludedClasses)) {
                    continue;
                }

                $nullable = !(bool) $this->mappingAccessor->value($association, 'id', false);
                foreach ($this->mappingAccessor->associationJoinColumns($association) as $joinColumn) {
                    if ($this->mappingAccessor->value($joinColumn, 'nullable', true) === false) {
                        $nullable = false;
                        break;
                    }
                }

                $index[$target][$associationClass."\0".$field] = [
                    'class' => $associationClass,
                    'field' => (string) $field,
                    'target' => $target,
                    'nullable' => $nullable,
                ];
            }
        }

        foreach ($index as $target => $associations) {
            $index[$target] = array_values($associations);
        }

        return $index;
    }
}