<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scope;

use Doctrine\ORM\EntityManagerInterface;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Dumper\AssociationPolicy;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;

final class ScopeResolver
{
    public function __construct(
        private readonly MappingAccessor $mappingAccessor,
        private readonly AssociationPolicy $associationPolicy,
    ) {
    }

    public function resolve(DumpConfig $dump, EntityManagerInterface $entityManager): AnonymizationScope
    {
        $metadataFactory = $entityManager->getMetadataFactory();
        $metadataByClass = [];
        foreach ($metadataFactory->getAllMetadata() as $metadata) {
            $class = $this->mappingAccessor->className($metadata);
            if ($class !== '') {
                $metadataByClass[$class] = $metadata;
            }
        }

        $queue = [];
        $queuedDepths = [];
        $followAll = [];
        foreach ($dump->entities as $selection) {
            $this->enqueueMappedClass($selection->class, 0, false, $metadataFactory, $metadataByClass, $queue, $queuedDepths, $followAll);
            foreach ($selection->referencing as $referencing) {
                $this->enqueueMappedClass($referencing->class, 1, $referencing->followAssociation, $metadataFactory, $metadataByClass, $queue, $queuedDepths, $followAll);
            }
        }

        $referencingIndex = $dump->options->autodiscovery
            ? $this->associationPolicy->referencingIndex($entityManager, $dump->options->autodiscoveryExclude)
            : [];
        $scopeData = [];
        for ($position = 0; $position < count($queue); ++$position) {
            [$class, $reverseDepth] = $queue[$position];
            if (($queuedDepths[$class] ?? null) !== $reverseDepth) {
                continue;
            }
            $metadata = $metadataByClass[$class] ?? null;
            if ($metadata === null) {
                continue;
            }
            $this->addMetadataFields($class, $metadata, $metadataByClass, $scopeData);

            foreach ($this->associationPolicy->plan($metadata) as $plan) {
                $follow = ($plan['owning'] && $plan['toOne'])
                    || $this->associationPolicy->followsManyToMany($plan, $dump->options->followManyToManyMode)
                    || isset($followAll[$class]);
                if (!$follow || $plan['targetClass'] === '') {
                    continue;
                }

                $this->enqueueMappedClass($plan['targetClass'], $reverseDepth, false, $metadataFactory, $metadataByClass, $queue, $queuedDepths, $followAll);
            }

            if (!$dump->options->autodiscovery || ($dump->options->autodiscoveryDepth !== null && $reverseDepth >= $dump->options->autodiscoveryDepth)) {
                continue;
            }
            foreach ($referencingIndex as $targetClass => $associations) {
                if (!is_a($class, $targetClass, true)) {
                    continue;
                }
                foreach ($associations as $association) {
                    if ($this->associationPolicy->isExcluded($association['class'], $dump->options->autodiscoveryExclude)) {
                        continue;
                    }
                    $this->enqueueMappedClass($association['class'], $reverseDepth + 1, false, $metadataFactory, $metadataByClass, $queue, $queuedDepths, $followAll);
                }
            }
        }

        $entities = [];
        foreach ($scopeData as $class => $data) {
            $implicitKeep = array_keys($data['implicitKeep']);
            sort($implicitKeep, SORT_STRING);
            $entities[$class] = new ScopedEntity($class, $data['table'], $data['fields'], $implicitKeep, $data['declaringFor']);
        }
        ksort($entities, SORT_STRING);

        $unmappedColumns = $dump->options->dumpUnmappedColumns
            ? $this->unmappedColumns($entityManager, $scopeData, $metadataByClass)
            : [];

        return new AnonymizationScope($entities, $unmappedColumns);
    }

    /**
     * @param array<string, object> $metadataByClass
     * @param list<array{0: string, 1: int}> $queue
     * @param array<string, int> $queuedDepths
     * @param array<string, true> $followAll
     */
    private function enqueueMappedClass(
        string $class,
        int $depth,
        bool $followAllAssociations,
        object $metadataFactory,
        array $metadataByClass,
        array &$queue,
        array &$queuedDepths,
        array &$followAll,
    ): void {
        foreach ($this->mappedClassesFor($class, $metadataFactory, $metadataByClass) as $mappedClass) {
            foreach ($this->expandSubClasses($mappedClass, $metadataByClass) as $expandedClass) {
                $candidates = [$expandedClass];
                foreach ($this->mappingAccessor->parents($metadataByClass[$expandedClass]) as $parent) {
                    if (isset($metadataByClass[$parent]) && !$this->isMappedSuperclass($metadataByClass[$parent])) {
                        $candidates[] = $parent;
                    }
                }

                foreach ($candidates as $candidate) {
                    if ($followAllAssociations) {
                        $followAll[$candidate] = true;
                    }
                    if (isset($queuedDepths[$candidate]) && $queuedDepths[$candidate] <= $depth) {
                        continue;
                    }
                    $queuedDepths[$candidate] = $depth;
                    $queue[] = [$candidate, $depth];
                }
            }
        }
    }

    /** @param array<string, object> $metadataByClass @return list<string> */
    private function mappedClassesFor(string $class, object $metadataFactory, array $metadataByClass): array
    {
        if (isset($metadataByClass[$class])
            && !$this->isMappedSuperclass($metadataByClass[$class])
            && !$metadataFactory->isTransient($class)
        ) {
            return [$class];
        }

        $candidates = [];
        foreach ($metadataByClass as $candidate => $metadata) {
            if ($metadataFactory->isTransient($candidate) || $this->isMappedSuperclass($metadata) || !is_subclass_of($candidate, $class)) {
                continue;
            }
            $candidates[$candidate] = true;
        }

        $classes = [];
        foreach (array_keys($candidates) as $candidate) {
            $hasMappedParent = false;
            foreach (class_parents($candidate) ?: [] as $parent) {
                if (isset($candidates[$parent])) {
                    $hasMappedParent = true;
                    break;
                }
            }
            if (!$hasMappedParent) {
                $classes[] = $candidate;
            }
        }

        if ($classes === []) {
            throw new \InvalidArgumentException(sprintf('No mapped entity classes were found below transient class "%s".', $class));
        }

        return $classes;
    }

    /** @param array<string, object> $metadataByClass @return list<string> */
    private function expandSubClasses(string $class, array $metadataByClass): array
    {
        $classes = [];
        $queue = [$class];
        for ($index = 0; $index < count($queue); ++$index) {
            $current = $queue[$index];
            if (isset($classes[$current]) || !isset($metadataByClass[$current]) || $this->isMappedSuperclass($metadataByClass[$current])) {
                continue;
            }
            $classes[$current] = true;
            foreach ((array) $this->mappingAccessor->value($metadataByClass[$current], 'subClasses', []) as $subClass) {
                if (is_string($subClass)) {
                    $queue[] = $subClass;
                }
            }
        }

        return array_keys($classes);
    }

    /** @param array<string, object> $metadataByClass @param array<string, array{table: string, fields: array<string, string>, implicitKeep: array<string, true>, declaringFor: array<string, string>}> $scopeData */
    private function addMetadataFields(string $class, object $metadata, array $metadataByClass, array &$scopeData): void
    {
        $this->ensureScopeEntity($class, $metadata, $scopeData);
        foreach ($this->mappingAccessor->fields($metadata) as $field => $mapping) {
            $owner = $this->declaringEntity($class, $mapping, $metadataByClass);
            $ownerMetadata = $metadataByClass[$owner] ?? $metadata;
            $this->ensureScopeEntity($owner, $ownerMetadata, $scopeData);
            $scopeData[$owner]['fields'][$field] = (string) $this->mappingAccessor->value($mapping, 'type', 'string');
            $scopeData[$owner]['declaringFor'][$field] = $owner;
        }

        foreach ($this->associationPolicy->plan($metadata) as $plan) {
            if (!$plan['owning'] || !$plan['toOne']) {
                continue;
            }
            $owner = (string) $this->mappingAccessor->value($plan['association'], 'sourceEntity', $class);
            if (!isset($metadataByClass[$owner]) || $this->isMappedSuperclass($metadataByClass[$owner])) {
                $owner = $class;
            }
            $ownerMetadata = $metadataByClass[$owner] ?? $metadata;
            $this->ensureScopeEntity($owner, $ownerMetadata, $scopeData);
            $scopeData[$owner]['fields'][$plan['field']] = $this->referencedIdentifierType($plan['targetClass'], $metadataByClass);
            $scopeData[$owner]['declaringFor'][$plan['field']] = $owner;
            $scopeData[$owner]['implicitKeep'][$plan['field']] = true;
        }

        foreach ($this->mappingAccessor->identifiers($metadata) as $identifier) {
            $scopeData[$class]['implicitKeep'][$identifier] = true;
        }
    }

    /** @param array<string, object> $metadataByClass @param array<string, array{table: string, fields: array<string, string>, implicitKeep: array<string, true>, declaringFor: array<string, string>}> $scopeData */
    private function ensureScopeEntity(string $class, object $metadata, array &$scopeData): void
    {
        $scopeData[$class] ??= [
            'table' => $this->mappingAccessor->tableName($metadata),
            'fields' => [],
            'implicitKeep' => [],
            'declaringFor' => [],
        ];
    }

    /**
     * @param array<string, array{table: string, fields: array<string, string>, implicitKeep: array<string, true>, declaringFor: array<string, string>}> $scopeData
     * @param array<string, object> $metadataByClass
     * @return array<string, array<string, array{type: string, notnull: bool, default: mixed}>>
     */
    private function unmappedColumns(EntityManagerInterface $entityManager, array $scopeData, array $metadataByClass): array
    {
        $mappedColumns = [];
        foreach (array_keys($scopeData) as $class) {
            $metadata = $metadataByClass[$class] ?? null;
            if ($metadata === null) {
                continue;
            }
            $table = $this->mappingAccessor->tableName($metadata);
            foreach ($this->mappingAccessor->fields($metadata) as $field => $mapping) {
                $column = $this->mappingAccessor->columnName($mapping, (string) $field);
                $mappedColumns[strtolower($table)][strtolower($column)] = true;
            }
            foreach ($this->mappingAccessor->associations($metadata) as $association) {
                foreach ($this->mappingAccessor->associationJoinColumns($association) as $joinColumn) {
                    $column = (string) $this->mappingAccessor->value($joinColumn, 'name', '');
                    if ($column !== '') {
                        $mappedColumns[strtolower($table)][strtolower($column)] = true;
                    }
                }
            }
            $discriminator = $this->mappingAccessor->value($metadata, 'discriminatorColumn');
            $discriminatorName = (string) $this->mappingAccessor->value($discriminator, 'name', '');
            if ($discriminatorName !== '') {
                $mappedColumns[strtolower($table)][strtolower($discriminatorName)] = true;
            }
        }

        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        $unmapped = [];
        $tables = [];
        foreach ($scopeData as $data) {
            if ($data['table'] !== '') {
                $tables[strtolower($data['table'])] = $data['table'];
            }
        }
        foreach ($tables as $table) {
            foreach ($schemaManager->introspectTable($table)->getColumns() as $column) {
                $name = $column->getName();
                if (isset($mappedColumns[strtolower($table)][strtolower($name)])) {
                    continue;
                }
                $unmapped[$table][$name] = [
                    'type' => method_exists($column, 'getTypeName')
                        ? $column->getTypeName()
                        : $column->getType()->getName(),
                    'notnull' => $column->getNotnull(),
                    'default' => $column->getDefault(),
                ];
            }
            if (isset($unmapped[$table])) {
                ksort($unmapped[$table], SORT_STRING);
            }
        }
        ksort($unmapped, SORT_STRING);

        return $unmapped;
    }

    /** @param array<string, object> $metadataByClass */
    private function declaringEntity(string $class, mixed $mapping, array $metadataByClass): string
    {
        $declared = $this->mappingAccessor->value($mapping, 'declared')
            ?? $this->mappingAccessor->value($mapping, 'inherited');
        if (is_string($declared) && isset($metadataByClass[$declared]) && !$this->isMappedSuperclass($metadataByClass[$declared])) {
            return $declared;
        }

        return $class;
    }

    /** @param array<string, object> $metadataByClass */
    private function referencedIdentifierType(string $targetClass, array $metadataByClass): string
    {
        $targetMetadata = $metadataByClass[$targetClass] ?? null;
        if ($targetMetadata === null) {
            return 'association';
        }

        $identifier = $this->mappingAccessor->identifiers($targetMetadata)[0] ?? null;
        if ($identifier === null) {
            return 'association';
        }

        $mapping = $this->mappingAccessor->fields($targetMetadata)[$identifier] ?? null;
        return (string) $this->mappingAccessor->value($mapping, 'type', 'association');
    }

    private function isMappedSuperclass(object $metadata): bool
    {
        return method_exists($metadata, 'isMappedSuperclass')
            ? $metadata->isMappedSuperclass()
            : (bool) $this->mappingAccessor->value($metadata, 'isMappedSuperclass', false);
    }
}