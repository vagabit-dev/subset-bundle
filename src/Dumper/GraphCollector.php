<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Doctrine\Persistence\Proxy;
use Psr\Log\LoggerInterface;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Anonymizer;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;
use Vagabit\SubsetBundle\Selection\IdFileReader;
use Vagabit\SubsetBundle\Selection\IdResolver;

/**
 * Collects the records of a dump by walking the association graph breadth-first.
 *
 * Performance design:
 *  - Database round-trips are batched. Newly discovered entities are buffered in $pendingRows and their rows are
 *    fetched with one `WHERE id IN (...)` query per table and batch (flushPendingRows()); uninitialized proxies are
 *    loaded with one DQL query per entity class and batch (initializeProxies()); lazy collections that are about to
 *    be walked are loaded with one fetch-join query per association and batch (initializeCollections()); join-table
 *    rows are fetched with one query per association and batch (flushJoinRows()).
 *  - Because rows are fetched after entities are discovered, links (foreign-key dependencies and join-table rows) are
 *    buffered until both of their ends have records (flushPendingLinks()).
 *  - Everything that only depends on the mapping (tables, quoted names, identifier and binary columns, column layouts,
 *    association kinds...) is computed once per class or table and cached for the duration of collect().
 *  - Column lookups are O(1) through lowercase indexes instead of linear strcasecmp() scans.
 *  - The breadth-first discovery order is preserved: within a level, rows are added in the order in which their
 *    entities were discovered, exactly as when each entity was fetched on discovery.
 */
final class GraphCollector
{
    /** Maximum number of entities, proxies or join-table pairs resolved by a single query. */
    private const BATCH_SIZE = 500;

    /** Maximum number of bound parameters per query (SQLite < 3.32 accepts 999, Oracle IN lists accept 1000). */
    private const MAX_PARAMETERS = 900;

    /** Seeds are registered in chunks so that the graphs reachable from several seeds share their batches. */
    private const SEED_BATCH_SIZE = 100;

    private EntityManagerInterface $entityManager;
    private DumpGraph $graph;

    /**
     * Per-entity table index. It replaces the former full copy of every row (entityRows) and the record map
     * (entityRecords), and the linear scans over them:
     * entity key => lowercase table name => [record key, lowercase column => actual column, original values].
     * The column map is shared by every row with the same layout, values are read from the graph record, and only
     * the original values of anonymized columns are kept per entity, so the memory cost per row is a few pointers.
     *
     * @var array<string, array<string, array{0: string, 1: array<string, string>, 2: array<string, mixed>}>>
     */
    private array $entityTables = [];

    /** @var array<string, int> */
    private array $visited = [];

    /** @var array<int, true> */
    private array $followAssociationEntities = [];

    /** @var array<string, int> */
    private array $reverseDepth = [];

    /** @var array<string, int> */
    private array $seedDepthByEntityKey = [];

    /** @var array<string, array{0: object, 1: int}> */
    private array $pendingReverse = [];

    /** @var array<string, int> */
    private array $reverseExpandedDepth = [];

    /** @var array<string, object> */
    private array $entityObjectsByKey = [];

    /** @var array<string, string> */
    private array $entityClassesByKey = [];

    /** @var array<string, array{class: string, field: string, target: string, nullable: bool, rows: array<string, true>}> */
    private array $discoveredAssociations = [];

    /** @var array<string, list<array{class: string, field: string, target: string, nullable: bool}>> */
    private array $referencingIndex = [];

    /**
     * Entities that were discovered but whose rows have not been fetched yet.
     *
     * @var list<array{0: object, 1: object, 2: array<string, mixed>, 3: string}>
     */
    private array $pendingRows = [];

    /** Entities whose rows are collected and whose associations still have to be walked. */
    private \SplQueue $queue;

    /**
     * To-one foreign-key dependencies waiting for both records: owner key, target key, target class, join columns.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: list<array{0: string, 1: string, 2: bool}>}>
     */
    private array $pendingDependencies = [];

    /** @var list<array{0: string, 1: string, 2: string}> owner key, target key, join-table plan key */
    private array $pendingJoinRows = [];

    /**
     * Join-table lookups already requested. In "both" mode the same pair is reached from both sides; the rows (and
     * their dependencies) only depend on the pair, so they are fetched once.
     *
     * @var array<string, true>
     */
    private array $requestedJoinRows = [];

    /**
     * Fast path of registerEntity(): an entity reached through many associations is resolved (identifier, ksort,
     * hash) only once. A WeakMap avoids the stale entries that reused spl_object_id() values could produce.
     *
     * @var \WeakMap<object, string>
     */
    private \WeakMap $entityKeys;

    /** @var array<string, object> entity class (including proxy classes) => mapped metadata */
    private array $metadataByClass = [];

    /** @var array<string, array{tables: list<array<string, mixed>>, fallbackIdentifiers: list<array{0: string, 1: string}>}> */
    private array $entityPlans = [];

    /** @var array<string, list<array<string, mixed>>> class => association plans */
    private array $associationPlans = [];

    /** @var array<string, array<string, mixed>> */
    private array $joinTablePlans = [];

    /** @var array<string, string> class => lowercase table name */
    private array $tableKeysByClass = [];

    /** @var array<string, array<string, mixed>> row signature => column layout shared by identical rows */
    private array $rowLayouts = [];

    private ?object $platform = null;

    private ?object $quoteStrategy = null;

    private ?int $maxRecords = null;

    private string $followManyToManyMode = DumpOptions::FOLLOW_MANY_TO_MANY_BOTH;

    private bool $dumpUnmappedColumns = true;

    private bool $autodiscovery = false;

    private ?int $autodiscoveryDepth = 1;

    /** @var list<string> */
    private array $autodiscoveryExclude = [];

    private bool $countCutOffs = false;

    private readonly IdResolver $idResolver;
    private readonly Anonymizer $anonymizer;
    private AnonymizationConfig $anonymization;

    public function __construct(
        private readonly MappingAccessor $mappingAccessor,
        ?IdResolver $idResolver = null,
        private readonly ?LoggerInterface $logger = null,
        ?Anonymizer $anonymizer = null,
        private readonly ?SubsetProfiler $profiler = null,
    ) {
        $this->idResolver = $idResolver ?? new IdResolver(new IdFileReader());
        $this->anonymizer = $anonymizer ?? new Anonymizer($mappingAccessor, $logger);
    }

    public function collect(
        EntityManagerInterface $entityManager,
        DumpConfig $dump,
        ?DumpProgressListenerInterface $progress = null,
        ?AnonymizationConfig $anonymization = null,
        bool $countCutOffs = false,
    ): DumpGraph {
        return $this->profiled('collect', fn (): DumpGraph => $this->collectGraph($entityManager, $dump, $progress, $anonymization, $countCutOffs));
    }

    private function collectGraph(
        EntityManagerInterface $entityManager,
        DumpConfig $dump,
        ?DumpProgressListenerInterface $progress,
        ?AnonymizationConfig $anonymization,
        bool $countCutOffs,
    ): DumpGraph {
        $this->entityManager = $entityManager;
        $this->graph = new DumpGraph($this->logger);
        $this->entityTables = [];
        $this->visited = [];
        $this->followAssociationEntities = [];
        $this->reverseDepth = [];
        $this->seedDepthByEntityKey = [];
        $this->pendingReverse = [];
        $this->reverseExpandedDepth = [];
        $this->entityObjectsByKey = [];
        $this->entityClassesByKey = [];
        $this->discoveredAssociations = [];
        $this->referencingIndex = [];
        $this->pendingRows = [];
        $this->queue = new \SplQueue();
        $this->pendingDependencies = [];
        $this->pendingJoinRows = [];
        $this->requestedJoinRows = [];
        // Every cache depends on the entity manager, which may change between calls.
        $this->entityKeys = new \WeakMap();
        $this->metadataByClass = [];
        $this->entityPlans = [];
        $this->associationPlans = [];
        $this->joinTablePlans = [];
        $this->tableKeysByClass = [];
        $this->rowLayouts = [];
        $this->platform = null;
        $this->quoteStrategy = null;
        $this->followManyToManyMode = $dump->options->followManyToManyMode;
        $this->dumpUnmappedColumns = $dump->options->dumpUnmappedColumns;
        $this->maxRecords = $dump->options->maxRecords;
        $this->autodiscovery = $dump->options->autodiscovery;
        $this->autodiscoveryDepth = $dump->options->autodiscoveryDepth;
        $this->autodiscoveryExclude = $dump->options->autodiscoveryExclude;
        $this->countCutOffs = $countCutOffs;
        $this->anonymization = $anonymization ?? $dump->anonymization;
        if ($this->autodiscovery) {
            $this->buildReferencingIndex();
        }

        $seeds = $this->profiled('collect.seed_selection', function () use ($dump): array {
            $seeds = [];
            foreach ($dump->entities as $selection) {
                $selectionSeeds = [];
                foreach ($this->selectEntities($selection) as $entity) {
                    $selectionSeeds[] = $entity;
                    $this->recordSeedDepth($entity, 0);
                }
                $seen = [];
                foreach ($selectionSeeds as $entity) {
                    $seeds[] = $entity;
                    $seen[spl_object_id($entity)] = true;
                }
                foreach ($this->selectReferencingEntities($selection, $selectionSeeds) as $entity) {
                    $id = spl_object_id($entity);
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $seeds[] = $entity;
                    $this->recordSeedDepth($entity, 1);
                }
            }

            return $seeds;
        });

        $this->profiled('collect.walk', function () use ($seeds, $progress): void {
            $progress?->start(count($seeds));
            try {
                // Seeds are processed in chunks rather than one by one, so that the rows, proxies and join rows reachable
                // from different seeds are fetched in shared batches. Progress still advances once per seed.
                foreach (array_chunk($seeds, self::SEED_BATCH_SIZE) as $seedBatch) {
                    foreach ($seedBatch as $entity) {
                        $this->logger?->debug('Collecting selected entity for SQL dump.', ['entity_class' => $entity::class]);
                        $entityKey = $this->registerEntity($entity);
                        if ($this->autodiscovery) {
                            $this->trackReverseEntity($entity, $entityKey, $this->seedDepthByEntityKey[$entityKey] ?? 0);
                        } else {
                            $this->reverseDepth[$entityKey] = $this->seedDepthByEntityKey[$entityKey] ?? 0;
                        }
                    }
                    $followed = array_values(array_filter(
                        $seedBatch,
                        fn (object $entity): bool => isset($this->followAssociationEntities[spl_object_id($entity)]),
                    ));
                    $this->profiled('collect.proxies', fn () => $this->initializeProxies($followed));
                    $this->profiled('collect.collections', fn () => $this->initializeCollections($followed, true));
                    $this->profiled('collect.association_expansion', function () use ($followed): void {
                        foreach ($followed as $entity) {
                            $this->followAllAssociations($entity);
                        }
                    });
                    $this->drainQueue($this->autodiscovery);
                    foreach ($seedBatch as $_) {
                        $progress?->advance();
                    }
                }
                if ($this->autodiscovery) {
                    $this->drainQueue();
                }
            } finally {
                $progress?->finish();
            }
            $this->profiler?->addRows('collect.walk', $this->graph->count());
        });

        $this->profiler?->addRows('collect', $this->graph->count());
        $this->logger?->debug('Collected SQL dump graph.', ['dump' => $dump->name, 'record_count' => $this->graph->count()]);
        $this->graph->setDiscoveryReport($this->profiled('collect.discovery_report', fn (): DiscoveryReport => $this->createDiscoveryReport()));
        $this->profiled('collect.ordering', fn () => $this->graph->orderedRecords());

        return $this->graph;
    }

    private function profiled(string $phase, callable $operation): mixed
    {
        return $this->profiler === null ? $operation() : $this->profiler->measure($phase, $operation);
    }

    /** @return iterable<object> */
    private function selectEntities(EntitySelection $selection): iterable
    {
        $classes = $this->mappedClassesFor($selection->class);
        if (count($classes) === 1 && $classes[0] === $selection->class) {
            return $this->selectEntitiesOf($selection->class, $selection);
        }
        if ($classes === []) {
            throw new \InvalidArgumentException(sprintf('No mapped entity classes were found below transient class "%s".', $selection->class));
        }

        $matches = [];
        $seen = [];
        foreach ($classes as $class) {
            $limit = $selection->limit === null ? null : $selection->limit - count($matches);
            if ($limit === 0) {
                break;
            }
            $classSelection = new EntitySelection(
                $class,
                $selection->ids,
                $selection->where,
                $limit,
                $selection->idsFile,
                $selection->selector,
                $selection->selectorOptions,
            );
            foreach ($this->selectEntitiesOf($class, $classSelection) as $entity) {
                $id = spl_object_id($entity);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $matches[] = $entity;
                if ($selection->limit !== null && count($matches) >= $selection->limit) {
                    break 2;
                }
            }
        }

        return $matches;
    }

    /** @param list<object> $seeds @return list<object> */
    private function selectReferencingEntities(EntitySelection $selection, array $seeds): array
    {
        if ($selection->referencing === [] || $seeds === []) {
            return [];
        }

        $matches = [];
        $seen = [];
        foreach ($selection->referencing as $referencingSelection) {
            $targets = $referencingSelection->referenced === null
                ? $seeds
                : $this->resolveReferencedEntities($seeds, $referencingSelection->referenced);
            if ($targets === []) {
                continue;
            }

            $referencingClass = $referencingSelection->class;
            $mappedClasses = $this->mappedClassesFor($referencingClass);
            if ($mappedClasses === []) {
                throw new \InvalidArgumentException(sprintf('No mapped entity classes were found below transient class "%s".', $referencingClass));
            }

            $hasMatchingAssociation = false;
            $hasValidPropertyAssociation = false;
            $propertyError = null;
            foreach ($mappedClasses as $class) {
                $joins = [];
                if ($referencingSelection->property === null) {
                    $metadata = $this->entityManager->getClassMetadata($class);
                    foreach ($this->mappingAccessor->associations($metadata) as $field => $association) {
                        if ($this->isOwningReference($association)) {
                            $joins[] = [
                                sprintf('JOIN r.%s t', $field),
                                (string) $this->mappingAccessor->value($association, 'targetEntity', ''),
                            ];
                        }
                    }
                } else {
                    $resolved = $this->resolveReferencingProperty($class, $referencingSelection->property);
                    if (is_string($resolved)) {
                        $propertyError ??= $resolved;
                        continue;
                    }
                    $joins[] = $resolved;
                }

                foreach ($joins as [$join, $targetClass]) {
                    $hasValidPropertyAssociation = true;
                    if ($targetClass === '') {
                        continue;
                    }
                    $targetSeeds = array_values(array_filter(
                        $targets,
                        static fn (object $seed): bool => $seed instanceof $targetClass,
                    ));
                    if ($targetSeeds === []) {
                        continue;
                    }

                    $hasMatchingAssociation = true;
                    foreach ($this->queryReferencingEntities($class, $join, $targetSeeds) as $entity) {
                        $id = spl_object_id($entity);
                        if ($referencingSelection->followAssociation) {
                            $this->followAssociationEntities[$id] = true;
                        }
                        if (isset($seen[$id])) {
                            continue;
                        }
                        $seen[$id] = true;
                        $matches[] = $entity;
                    }
                }
            }

            if ($referencingSelection->property !== null && !$hasValidPropertyAssociation && $propertyError !== null) {
                throw new \InvalidArgumentException($propertyError);
            }

            if (!$hasMatchingAssociation) {
                throw new \InvalidArgumentException(sprintf(
                    'Referencing entity class "%s"%s does not reference any selected seed class.',
                    $referencingClass,
                    $referencingSelection->property === null ? '' : sprintf(' through property "%s"', $referencingSelection->property),
                ));
            }
        }

        return $matches;
    }

    /** @param list<object> $targets @return list<object> */
    private function queryReferencingEntities(string $class, string $join, array $targets): array
    {
        if ($targets === []) {
            return [];
        }

        $targetMetadata = $this->metadataForEntity($targets[0]);
        $identifiers = $this->mappingAccessor->identifiers($targetMetadata);
        $targetAssociations = $this->mappingAccessor->associations($targetMetadata);
        $hasSingleColumnIdentifier = count($identifiers) === 1 && !isset($targetAssociations[$identifiers[0]]);
        $matches = [];

        if (!$hasSingleColumnIdentifier) {
            foreach ($targets as $target) {
                $query = $this->entityManager->createQuery(sprintf(
                    'SELECT DISTINCT r FROM %s r %s WHERE t = :seed',
                    $class,
                    $join,
                ));
                foreach ($query->setParameter('seed', $target)->getResult() as $entity) {
                    $matches[] = $entity;
                }
            }

            return $matches;
        }

        foreach (array_chunk($targets, self::BATCH_SIZE) as $batch) {
            $query = $this->entityManager->createQuery(sprintf(
                'SELECT DISTINCT r FROM %s r %s WHERE t IN (:seeds)',
                $class,
                $join,
            ));
            foreach ($query->setParameter('seeds', $batch)->getResult() as $entity) {
                $matches[] = $entity;
            }
        }

        return $matches;
    }

    private function recordSeedDepth(object $entity, int $depth): void
    {
        $metadata = $this->metadataForEntity($entity);
        $entityKey = $this->entityKey($metadata, $this->identifierValues($metadata, $entity));
        if (!isset($this->seedDepthByEntityKey[$entityKey]) || $depth < $this->seedDepthByEntityKey[$entityKey]) {
            $this->seedDepthByEntityKey[$entityKey] = $depth;
        }
    }

    private function buildReferencingIndex(): void
    {
        $metadataFactory = $this->entityManager->getMetadataFactory();
        foreach ($metadataFactory->getAllMetadata() as $metadata) {
            $class = $this->mappingAccessor->className($metadata);
            $mappedSuperclass = method_exists($metadata, 'isMappedSuperclass')
                ? $metadata->isMappedSuperclass()
                : (bool) $this->mappingAccessor->value($metadata, 'isMappedSuperclass', false);
            if ($class === '' || $mappedSuperclass || $this->isAutodiscoveryExcluded($class)) {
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
                if ($this->isAutodiscoveryExcluded($associationClass)) {
                    continue;
                }

                $nullable = !(bool) $this->mappingAccessor->value($association, 'id', false);
                foreach ($this->mappingAccessor->associationJoinColumns($association) as $joinColumn) {
                    if ($this->mappingAccessor->value($joinColumn, 'nullable', true) === false) {
                        $nullable = false;
                        break;
                    }
                }

                $this->referencingIndex[$target][$associationClass."\0".$field] = [
                    'class' => $associationClass,
                    'field' => (string) $field,
                    'target' => $target,
                    'nullable' => $nullable,
                ];
            }
        }
        foreach ($this->referencingIndex as $target => $associations) {
            $this->referencingIndex[$target] = array_values($associations);
        }
    }

    /** @param list<array{0: object, 1: int}> $batch */
    private function discoverReferencing(array $batch): void
    {
        $groups = [];
        foreach ($batch as [$entity, $depth]) {
            if ($this->autodiscoveryDepth !== null && $depth >= $this->autodiscoveryDepth) {
                continue;
            }

            $metadata = $this->metadataForEntity($entity);
            $entityClass = $this->mappingAccessor->className($metadata);
            $entityKey = $this->entityKey($metadata, $this->identifierValues($metadata, $entity));
            foreach ($this->referencingIndex as $targetClass => $associations) {
                if (!is_a($entityClass, $targetClass, true)) {
                    continue;
                }

                foreach ($associations as $association) {
                    $groupKey = $association['class']."\0".$association['field']."\0".($depth + 1);
                    $groups[$groupKey]['association'] = $association;
                    $groups[$groupKey]['depth'] = $depth + 1;
                    $groups[$groupKey]['targets'][$entityKey] = $entity;
                }
            }
        }

        foreach ($groups as $group) {
            $association = $group['association'];
            foreach ($this->queryReferencingEntities(
                $association['class'],
                sprintf('JOIN r.%s t', $association['field']),
                array_values($group['targets']),
            ) as $entity) {
                $metadata = $this->metadataForEntity($entity);
                if ($this->isAutodiscoveryExcluded($this->mappingAccessor->className($metadata))) {
                    continue;
                }

                $entityKey = $this->entityKey($metadata, $this->identifierValues($metadata, $entity));
                $associationKey = $this->associationKey($association['class'], $association['field'], $association['target']);
                $this->discoveredAssociations[$associationKey] ??= $association + ['rows' => []];
                $this->discoveredAssociations[$associationKey]['rows'][$entityKey] = true;
                $entityKey = $this->registerEntity($entity);
                $this->trackReverseEntity($entity, $entityKey, $group['depth']);
            }
        }
    }

    private function associationKey(string $class, string $field, string $target): string
    {
        return $class."\0".$field."\0".$target;
    }

    /** @param array{class: string, field: string, target: string, nullable: bool} $association @param list<object> $targets */
    private function countCutOffRows(array $association, array $targets): int
    {
        if ($targets === []) {
            return 0;
        }

        $metadata = $this->entityManager->getClassMetadata($association['class']);
        $identifiers = $this->mappingAccessor->identifiers($metadata);
        $identifierAssociations = $this->mappingAccessor->associations($metadata);
        $join = sprintf('JOIN r.%s t', $association['field']);
        if (count($identifiers) === 1 && !isset($identifierAssociations[$identifiers[0]])) {
            $count = 0;
            foreach (array_chunk($targets, self::BATCH_SIZE) as $batch) {
                $query = $this->entityManager->createQuery(sprintf(
                    'SELECT COUNT(DISTINCT r.%s) FROM %s r %s WHERE t IN (:targets)',
                    $identifiers[0],
                    $association['class'],
                    $join,
                ));
                $count += (int) $query->setParameter('targets', $batch)->getSingleScalarResult();
            }

            return max(0, $count - $this->countIncludedCutOffRows($association, $targets));
        }

        $matching = [];
        foreach ($targets as $target) {
            $query = $this->entityManager->createQuery(sprintf(
                'SELECT DISTINCT r FROM %s r %s WHERE t = :target',
                $association['class'],
                $join,
            ));
            foreach ($query->setParameter('target', $target)->getResult() as $entity) {
                $entityMetadata = $this->metadataForEntity($entity);
                $entityKey = $this->entityKey($entityMetadata, $this->identifierValues($entityMetadata, $entity));
                if (!isset($this->visited[$entityKey])) {
                    $matching[$entityKey] = true;
                }
            }
        }

        return count($matching);
    }

    /** @param array{class: string, field: string, target: string, nullable: bool} $association @param list<object> $targets */
    private function countIncludedCutOffRows(array $association, array $targets): int
    {
        $targetKeys = [];
        foreach ($targets as $target) {
            $metadata = $this->metadataForEntity($target);
            $targetKeys[$this->entityKey($metadata, $this->identifierValues($metadata, $target))] = true;
        }

        $included = [];
        foreach ($this->entityObjectsByKey as $entityKey => $entity) {
            $metadata = $this->metadataForEntity($entity);
            if (!is_a($this->mappingAccessor->className($metadata), $association['class'], true)) {
                continue;
            }
            $target = $this->mappingAccessor->fieldValue($metadata, $entity, $association['field']);
            if (!is_object($target)) {
                continue;
            }
            $targetMetadata = $this->metadataForEntity($target);
            $targetKey = $this->entityKey($targetMetadata, $this->identifierValues($targetMetadata, $target));
            if (isset($targetKeys[$targetKey])) {
                $included[$entityKey] = true;
            }
        }

        return count($included);
    }

    /** @return list<array{class: string, field: string, target: string, rows: int, nullable: bool}> */
    private function cutOffAssociations(): array
    {
        if (!$this->autodiscovery || !$this->countCutOffs || $this->autodiscoveryDepth === null) {
            return [];
        }

        $groups = [];
        foreach ($this->reverseDepth as $entityKey => $depth) {
            if ($depth !== $this->autodiscoveryDepth || !isset($this->entityObjectsByKey[$entityKey])) {
                continue;
            }

            $entity = $this->entityObjectsByKey[$entityKey];
            $metadata = $this->metadataForEntity($entity);
            $entityClass = $this->mappingAccessor->className($metadata);
            foreach ($this->referencingIndex as $targetClass => $associations) {
                if (!is_a($entityClass, $targetClass, true)) {
                    continue;
                }

                foreach ($associations as $association) {
                    $key = $this->associationKey($association['class'], $association['field'], $association['target']);
                    $groups[$key]['association'] = $association;
                    $groups[$key]['targets'][$entityKey] = $entity;
                }
            }
        }

        $cutOffs = [];
        foreach ($groups as $group) {
            $association = $group['association'];
            $rows = $this->countCutOffRows($association, array_values($group['targets']));
            if ($rows === 0) {
                continue;
            }

            $cutOffs[] = $association + ['rows' => $rows];
        }

        usort($cutOffs, static fn (array $left, array $right): int => [$left['class'], $left['field']] <=> [$right['class'], $right['field']]);

        return $cutOffs;
    }

    private function createDiscoveryReport(): DiscoveryReport
    {
        $countsByEntity = [];
        foreach ($this->entityClassesByKey as $class) {
            $countsByEntity[$class] = ($countsByEntity[$class] ?? 0) + 1;
        }
        ksort($countsByEntity);

        $countsByDepth = [];
        foreach ($this->reverseDepth as $entityKey => $depth) {
            if (!isset($this->entityClassesByKey[$entityKey])) {
                continue;
            }
            $class = $this->entityClassesByKey[$entityKey];
            $countsByDepth[$depth][$class] = ($countsByDepth[$depth][$class] ?? 0) + 1;
        }
        ksort($countsByDepth);
        foreach ($countsByDepth as &$counts) {
            ksort($counts);
        }
        unset($counts);

        $associations = [];
        foreach ($this->discoveredAssociations as $association) {
            $associations[] = [
                'class' => $association['class'],
                'field' => $association['field'],
                'target' => $association['target'],
                'rows' => count($association['rows']),
                'nullable' => $association['nullable'],
            ];
        }
        usort($associations, static fn (array $left, array $right): int => [$left['class'], $left['field']] <=> [$right['class'], $right['field']]);

        $depths = array_values($this->reverseDepth);
        $maxDepth = $depths === [] ? 0 : max($depths);

        return new DiscoveryReport(
            $this->graph->count(),
            $maxDepth,
            $depths === [] ? 0 : $maxDepth + 1,
            $countsByEntity,
            $countsByDepth,
            $associations,
            $this->cutOffAssociations(),
        );
    }

    private function trackReverseEntity(object $entity, string $entityKey, int $depth): void
    {
        $depth = min($depth, $this->seedDepthByEntityKey[$entityKey] ?? $depth);
        if (isset($this->reverseDepth[$entityKey]) && $this->reverseDepth[$entityKey] < $depth) {
            $depth = $this->reverseDepth[$entityKey];
        } else {
            $this->reverseDepth[$entityKey] = $depth;
        }

        if (($this->autodiscoveryDepth !== null && $depth >= $this->autodiscoveryDepth)
            || (isset($this->reverseExpandedDepth[$entityKey]) && $this->reverseExpandedDepth[$entityKey] <= $depth)
        ) {
            return;
        }

        $this->pendingReverse[$entityKey] = [$entity, $depth];
    }

    private function expandPendingReverse(): void
    {
        if ($this->pendingReverse === []) {
            return;
        }

        $depth = min(array_map(static fn (array $item): int => $item[1], $this->pendingReverse));
        $batch = [];
        foreach ($this->pendingReverse as $entityKey => [$entity, $entityDepth]) {
            if ($entityDepth !== $depth) {
                continue;
            }
            unset($this->pendingReverse[$entityKey]);
            $this->reverseExpandedDepth[$entityKey] = $depth;
            $batch[] = [$entity, $depth];
        }

        $this->discoverReferencing($batch);
    }

    private function isAutodiscoveryExcluded(string $class): bool
    {
        foreach ($this->autodiscoveryExclude as $excludedClass) {
            if ($class === $excludedClass || is_a($class, $excludedClass, true)) {
                return true;
            }
        }

        return false;
    }

    private function followAllAssociations(object $entity): void
    {
        $metadata = $this->metadataForEntity($entity);
        $entityKey = $this->registerEntity($entity);
        $this->entityManager->initializeObject($entity);

        foreach ($this->associationPlan($metadata) as $plan) {
            $association = $plan['association'];
            $related = $this->mappingAccessor->fieldValue($metadata, $entity, $plan['field']);
            $relatedEntities = is_iterable($related) ? $related : (is_object($related) ? [$related] : []);
            foreach ($relatedEntities as $relatedEntity) {
                if (!is_object($relatedEntity)) {
                    continue;
                }

                $relatedKey = $this->registerEntity($relatedEntity);
                if (!$plan['manyToMany']) {
                    continue;
                }

                if ($plan['owning']) {
                    $this->requestJoinRows($entityKey, $relatedKey, $association, $metadata);
                    continue;
                }

                $mappedBy = $this->mappingAccessor->value($association, 'mappedBy');
                $relatedMetadata = $this->metadataForEntity($relatedEntity);
                $owningAssociation = is_string($mappedBy)
                    ? ($this->mappingAccessor->associations($relatedMetadata)[$mappedBy] ?? null)
                    : null;
                if ($owningAssociation !== null) {
                    $this->requestJoinRows($relatedKey, $entityKey, $owningAssociation, $relatedMetadata);
                }
            }
        }
    }

    private function isOwningReference(mixed $association): bool
    {
        return $this->mappingAccessor->isOwning($association)
            && ($this->mappingAccessor->isToOne($association) || $this->mappingAccessor->isManyToMany($association));
    }

    /**
     * Resolves a dot-separated association path on the referencing class.
     *
     * @return array{0: string, 1: string}|string DQL join clause and final target class, or an error message
     */
    private function resolveReferencingProperty(string $class, string $path): array|string
    {
        $segments = explode('.', $path);
        $currentClass = $class;
        $alias = 'r';
        $joins = [];
        foreach ($segments as $index => $segment) {
            if ($segment === '') {
                return sprintf('Referencing entity property path "%s" contains an empty association name.', $path);
            }
            $metadata = $this->entityManager->getClassMetadata($currentClass);
            $associations = $this->mappingAccessor->associations($metadata);
            $isLast = $index === count($segments) - 1;
            if (!array_key_exists($segment, $associations)) {
                if ($isLast && count($segments) === 1) {
                    return sprintf(
                        'Referencing entity property "%s" is not an owning to-one or many-to-many association of "%s".',
                        $path,
                        $class,
                    );
                }

                return sprintf(
                    'Referencing entity property path "%s" contains "%s", which is not an association of "%s".',
                    $path,
                    $segment,
                    $this->mappingAccessor->className($metadata),
                );
            }

            $association = $associations[$segment];
            $nextAlias = $isLast ? 't' : 'p'.$index;
            $joins[] = sprintf('JOIN %s.%s %s', $alias, $segment, $nextAlias);
            $alias = $nextAlias;
            $currentClass = (string) $this->mappingAccessor->value($association, 'targetEntity', '');

            if ($isLast) {
                if (!$this->isOwningReference($association)) {
                    return sprintf(
                        'Referencing entity property "%s" is not an owning to-one or many-to-many association%s of "%s".',
                        $path,
                        count($segments) === 1 ? '' : sprintf(' (last segment "%s" of "%s")', $segment, $this->mappingAccessor->className($metadata)),
                        $class,
                    );
                }
            } elseif ($currentClass === '') {
                return sprintf('Referencing entity property path "%s" cannot resolve the target of "%s".', $path, $segment);
            }
        }

        return [implode(' ', $joins), $currentClass];
    }

    /** @param list<object> $seeds @return list<object> */
    private function resolveReferencedEntities(array $seeds, string $path): array
    {
        $segments = explode('.', $path);
        $entities = $seeds;
        foreach ($segments as $segment) {
            if ($segment === '') {
                throw new \InvalidArgumentException(sprintf('Referenced entity path "%s" contains an empty association name.', $path));
            }

            $nextEntities = [];
            $seen = [];
            foreach ($entities as $entity) {
                $metadata = $this->entityManager->getClassMetadata($entity::class);
                $associations = $this->mappingAccessor->associations($metadata);
                if (!array_key_exists($segment, $associations)) {
                    throw new \InvalidArgumentException(sprintf(
                        'Referenced entity path "%s" contains "%s", which is not an association of "%s".',
                        $path,
                        $segment,
                        $this->mappingAccessor->className($metadata),
                    ));
                }

                $this->entityManager->initializeObject($entity);
                $association = $associations[$segment];
                $value = $this->mappingAccessor->fieldValue($metadata, $entity, $segment);
                if ($value === null) {
                    continue;
                }

                $relatedEntities = [];
                if ($this->mappingAccessor->isToOne($association)) {
                    if (is_object($value)) {
                        $relatedEntities[] = $value;
                    }
                } elseif (is_iterable($value)) {
                    foreach ($value as $relatedEntity) {
                        if (is_object($relatedEntity)) {
                            $relatedEntities[] = $relatedEntity;
                        }
                    }
                } elseif (is_object($value)) {
                    $relatedEntities[] = $value;
                }

                foreach ($relatedEntities as $relatedEntity) {
                    $id = spl_object_id($relatedEntity);
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $nextEntities[] = $relatedEntity;
                }
            }
            $entities = $nextEntities;
            if ($entities === []) {
                break;
            }
        }

        return $entities;
    }

    /** @return list<string> */
    private function mappedClassesFor(string $class): array
    {
        $metadataFactory = $this->entityManager->getMetadataFactory();
        if (!$metadataFactory->isTransient($class)) {
            return [$class];
        }

        $candidateClasses = [];
        foreach ($metadataFactory->getAllMetadata() as $metadata) {
            $candidate = $this->mappingAccessor->className($metadata);
            if ($candidate === ''
                || $this->mappingAccessor->value($metadata, 'isMappedSuperclass', false)
                || !is_subclass_of($candidate, $class)
            ) {
                continue;
            }
            $candidateClasses[$candidate] = true;
        }

        $classes = [];
        foreach (array_keys($candidateClasses) as $candidate) {
            $hasMappedParent = false;
            foreach (class_parents($candidate) ?: [] as $parent) {
                if (isset($candidateClasses[$parent])) {
                    $hasMappedParent = true;
                    break;
                }
            }
            if (!$hasMappedParent) {
                $classes[] = $candidate;
            }
        }

        return $classes;
    }

    /** @return iterable<object> */
    private function selectEntitiesOf(string $class, EntitySelection $selection): iterable
    {
        $repository = $this->entityManager->getRepository($class);
        $metadata = $this->entityManager->getClassMetadata($class);
        $identifiers = $this->mappingAccessor->identifiers($metadata);

        if ($selection->ids === null && $selection->idsFile === null && $selection->selector === null) {
            return $repository->findBy($selection->where, null, $selection->limit);
        }

        $ids = $this->idResolver->resolve($selection, $this->entityManager);
        if ($ids === []) {
            return [];
        }

        if (count($identifiers) === 1 && count(array_filter($ids, 'is_array')) === 0) {
            $matches = [];
            foreach (array_chunk($ids, 500) as $batch) {
                $criteria = array_replace([$identifiers[0] => $batch], $selection->where);
                foreach ($repository->findBy($criteria, null, $selection->limit === null ? null : $selection->limit - count($matches)) as $entity) {
                    $matches[] = $entity;
                }
                if ($selection->limit !== null && count($matches) >= $selection->limit) {
                    break;
                }
            }

            return $matches;
        }

        // Composite identifiers used to be loaded with one findOneBy() per identifier. They are now loaded in chunks
        // with one DQL query per chunk; results are mapped back to the requested identifiers so that the order of
        // the identifiers and the limit keep their meaning. findOneBy() remains the fallback for identifiers that
        // cannot be resolved in bulk.
        $matches = [];
        $chunkSize = max(1, min(self::BATCH_SIZE, intdiv(self::MAX_PARAMETERS, max(1, count($identifiers)))));
        foreach (array_chunk($ids, $chunkSize) as $chunk) {
            $criteriaList = [];
            foreach ($chunk as $id) {
                if (is_array($id)) {
                    $criteriaList[] = $id;
                } elseif (count($identifiers) === 1) {
                    $criteriaList[] = [$identifiers[0] => $id];
                } else {
                    throw new \InvalidArgumentException(sprintf('Composite identifier for "%s" must be an associative array.', $selection->class));
                }
            }

            $found = $this->findByIdentifierCriteria($class, $metadata, $identifiers, $criteriaList, $selection->where);
            foreach ($criteriaList as $index => $criteria) {
                $entity = array_key_exists($index, $found)
                    ? $found[$index]
                    : $repository->findOneBy(array_replace($criteria, $selection->where));
                if ($entity !== null) {
                    $matches[] = $entity;
                }
                if ($selection->limit !== null && count($matches) >= $selection->limit) {
                    return $matches;
                }
            }
        }

        return $matches;
    }

    /**
     * Loads the entities of several (composite) identifiers with a single DQL query.
     *
     * Returns, for each criteria index that could be resolved, the entity or null when it is known not to exist.
     * Indexes that are missing from the result must be loaded individually by the caller. This happens when the
     * criteria cannot be expressed as plain identifier tuples, when `where` constrains an identifier field, or when
     * some loaded entity could not be mapped back to its criteria (e.g. the database compares values differently).
     *
     * @param list<string> $identifiers
     * @param list<array<string, mixed>> $criteriaList
     * @param array<string, mixed> $where
     * @return array<int, object|null>
     */
    private function findByIdentifierCriteria(string $class, object $metadata, array $identifiers, array $criteriaList, array $where): array
    {
        $fields = $this->mappingAccessor->fields($metadata);
        $associations = $this->mappingAccessor->associations($metadata);
        $identifierSet = array_fill_keys($identifiers, true);
        foreach (array_keys($where) as $field) {
            // Unknown fields are left to findOneBy(), which reports them as before.
            if (isset($identifierSet[$field]) || (!isset($fields[$field]) && !isset($associations[$field]))) {
                return [];
            }
        }

        $tuples = [];
        $tupleKeys = [];
        foreach ($criteriaList as $index => $criteria) {
            if (count($criteria) !== count($identifiers)) {
                continue;
            }
            $values = [];
            foreach ($identifiers as $field) {
                if (!array_key_exists($field, $criteria)) {
                    continue 2;
                }
                $values[] = $criteria[$field];
            }
            $key = $this->lookupKey($values);
            if ($key === null) {
                continue;
            }
            $tupleKeys[$index] = $key;
            $tuples[$key] = $values;
        }
        if ($tuples === []) {
            return [];
        }

        // Parameters are bound with the mapped field types, exactly as findOneBy() does.
        $parameters = [];
        $conditions = [];
        $tupleIndex = 0;
        foreach ($tuples as $values) {
            $parts = [];
            foreach ($identifiers as $position => $field) {
                $name = sprintf('id_%d_%d', $tupleIndex, $position);
                $parts[] = sprintf('e.%s = :%s', $field, $name);
                $parameters[$name] = [$values[$position], $this->mappingAccessor->value($fields[$field] ?? null, 'type')];
            }
            $conditions[] = '('.implode(' AND ', $parts).')';
            ++$tupleIndex;
        }
        $dql = sprintf('SELECT e FROM %s e WHERE (%s)', $class, implode(' OR ', $conditions));
        $whereIndex = 0;
        foreach ($where as $field => $value) {
            if ($value === null) {
                $dql .= sprintf(' AND e.%s IS NULL', $field);
                continue;
            }
            $name = 'where_'.$whereIndex++;
            $dql .= sprintf(is_array($value) ? ' AND e.%s IN (:%s)' : ' AND e.%s = :%s', $field, $name);
            $parameters[$name] = [$value, is_array($value) ? null : $this->mappingAccessor->value($fields[$field] ?? null, 'type')];
        }

        $query = $this->entityManager->createQuery($dql);
        foreach ($parameters as $name => [$value, $type]) {
            if (is_string($type) && $type !== '') {
                $query->setParameter($name, $value, $type);
            } else {
                $query->setParameter($name, $value);
            }
        }

        $unitOfWork = $this->entityManager->getUnitOfWork();
        $entitiesByKey = [];
        $hasUnmatchedEntity = false;
        foreach ($query->getResult() as $entity) {
            $identifier = $unitOfWork->getEntityIdentifier($entity);
            $values = [];
            foreach ($identifiers as $field) {
                $values[] = $identifier[$field] ?? null;
            }
            $key = $this->lookupKey($values);
            if ($key === null || !isset($tuples[$key])) {
                $hasUnmatchedEntity = true;
                continue;
            }
            $entitiesByKey[$key] = $entity;
        }

        $resolved = [];
        foreach ($tupleKeys as $index => $key) {
            if (isset($entitiesByKey[$key])) {
                $resolved[$index] = $entitiesByKey[$key];
            } elseif (!$hasUnmatchedEntity) {
                // Every loaded entity was mapped back, so this identifier simply does not exist.
                $resolved[$index] = null;
            }
        }

        return $resolved;
    }

    private function registerEntity(object $entity): string
    {
        // Fast path: the entity was already resolved through another association.
        if (isset($this->entityKeys[$entity])) {
            return $this->entityKeys[$entity];
        }

        $metadata = $this->metadataForEntity($entity);
        $identifier = $this->identifierValues($metadata, $entity);
        $entityKey = $this->entityKey($metadata, $identifier);
        $this->entityKeys[$entity] = $entityKey;
        $this->entityClassesByKey[$entityKey] ??= $this->mappingAccessor->className($metadata);
        if ($this->autodiscovery && $this->countCutOffs) {
            $this->entityObjectsByKey[$entityKey] ??= $entity;
        }
        if (isset($this->visited[$entityKey])) {
            return $entityKey;
        }

        // Mark before walking associations so cycles terminate. The rows are not fetched here anymore: the entity
        // waits in $pendingRows so that all entities discovered at the same level are fetched together.
        $this->visited[$entityKey] = 1;
        $this->pendingRows[] = [$entity, $metadata, $identifier, $entityKey];

        return $entityKey;
    }

    /**
     * Breadth-first walk, one level at a time:
     *  1. fetch the rows of every entity discovered so far (batched per table),
     *  2. resolve the links whose both ends now have records (batched join-table queries),
     *  3. load the uninitialized proxies of the next level (batched per class) and walk their associations, which
     *     discovers the entities of the following level.
     * The loop is iterative, so long association chains do not grow the call stack.
     */
    private function drainQueue(bool $deferReverseDiscovery = false): void
    {
        while (true) {
            if ($this->pendingRows !== []) {
                $this->profiled('collect.rows', function (): void {
                    $recordCount = $this->graph->count();
                    $this->flushPendingRows();
                    $this->profiler?->addRows('collect.rows', $this->graph->count() - $recordCount);
                });
            }
            $this->profiled('collect.links', fn () => $this->flushPendingLinks());

            if ($this->queue->isEmpty()) {
                if ($this->pendingRows !== []) {
                    continue;
                }

                if ($this->pendingReverse !== [] && !$deferReverseDiscovery) {
                    $this->expandPendingReverse();
                    continue;
                }

                return;
            }

            $batch = [];
            while (!$this->queue->isEmpty()) {
                $batch[] = $this->queue->dequeue();
            }
            $entities = array_map(static fn (array $item): object => $item[0], $batch);
            $this->profiled('collect.proxies', fn () => $this->initializeProxies($entities));
            $this->profiled('collect.collections', fn () => $this->initializeCollections($entities, false));
            $this->profiled('collect.association_expansion', function () use ($batch): void {
                foreach ($batch as [$entity, $metadata, $entityKey]) {
                    $this->expandEntity($entity, $metadata, $entityKey);
                }
            });
            if (!$deferReverseDiscovery) {
                $this->profiled('collect.reverse_discovery', fn () => $this->expandPendingReverse());
            }
        }
    }

    private function expandEntity(object $entity, object $metadata, string $entityKey): void
    {
        // Doctrine reads raw values from uninitialized proxies, which would hide their associations. Most proxies
        // were already loaded in bulk by initializeProxies(); this is a no-op for them and the fallback for others.
        $this->entityManager->initializeObject($entity);
        foreach ($this->associationPlan($metadata) as $plan) {
            if (!$plan['owning']) {
                if ($this->followManyToManyMode === DumpOptions::FOLLOW_MANY_TO_MANY_BOTH && $plan['manyToMany']) {
                    $relatedEntities = $this->mappingAccessor->fieldValue($metadata, $entity, $plan['field']);
                    if (is_iterable($relatedEntities)) {
                        foreach ($relatedEntities as $relatedEntity) {
                            if (is_object($relatedEntity)) {
                                $this->registerEntity($relatedEntity);
                            }
                        }
                    }
                }
                continue;
            }

            if ($plan['toOne']) {
                $target = $this->mappingAccessor->fieldValue($metadata, $entity, $plan['field']);
                if (!is_object($target)) {
                    continue;
                }

                $targetKey = $this->registerEntity($target);
                if ($plan['joinColumns'] !== []) {
                    // The target's rows may not be fetched yet: the dependency is resolved by flushPendingLinks().
                    $this->pendingDependencies[] = [
                        $entityKey,
                        $targetKey,
                        $plan['targetClass'] !== '' ? $plan['targetClass'] : $target::class,
                        $plan['joinColumns'],
                    ];
                }
            } elseif ($plan['manyToMany']) {
                if ($this->followManyToManyMode === DumpOptions::FOLLOW_MANY_TO_MANY_NONE) {
                    continue;
                }
                $targets = $this->mappingAccessor->fieldValue($metadata, $entity, $plan['field']);
                if (!is_iterable($targets)) {
                    continue;
                }
                foreach ($targets as $target) {
                    if (is_object($target)) {
                        $targetKey = $this->registerEntity($target);
                        $this->requestJoinRows($entityKey, $targetKey, $plan['association'], $metadata);
                    }
                }
            }
        }
    }

    /**
     * Fetches the rows of every pending entity. Requests are grouped by table and identifier columns, and each group
     * is fetched with one query per batch instead of one query per entity and table. Records are then added in the
     * order in which the entities were discovered, so the breadth-first order is unchanged.
     */
    private function flushPendingRows(): void
    {
        $pending = $this->pendingRows;
        $this->pendingRows = [];

        $groups = [];
        $criteriaByRequest = [];
        foreach ($pending as $index => [, $metadata, $identifier]) {
            $plan = $this->entityPlan($metadata);
            foreach ($plan['tables'] as $tableIndex => $table) {
                $criteria = $this->identifierCriteria($table, $plan, $identifier);
                if ($criteria === []) {
                    continue;
                }

                $requestKey = $index.':'.$tableIndex;
                $columns = array_map('strval', array_keys($criteria));
                $groupKey = $table['tableKey']."\0".implode("\0", $columns);
                $groups[$groupKey]['table'] = $table['fetchTable'];
                $groups[$groupKey]['columns'] = $columns;
                $groups[$groupKey]['valueSets'][$requestKey] = array_values($criteria);
                $criteriaByRequest[$requestKey] = $criteria;
            }
        }

        $rows = [];
        foreach ($groups as $group) {
            $rows += $this->fetchMatchingRows($group['table'], $group['columns'], $group['valueSets']);
        }

        foreach ($pending as $index => [$entity, $metadata, $identifier, $entityKey]) {
            $previousRecordKey = null;
            foreach ($this->entityPlan($metadata)['tables'] as $tableIndex => $table) {
                $requestKey = $index.':'.$tableIndex;
                if (!isset($rows[$requestKey][0])) {
                    continue;
                }

                $recordKey = $this->addEntityRecord(
                    $entity,
                    $metadata,
                    $identifier,
                    $entityKey,
                    $table,
                    array_map('strval', array_keys($criteriaByRequest[$requestKey])),
                    $rows[$requestKey][0],
                );
                // Joined inheritance: a child table row depends on its parent table row.
                if ($previousRecordKey !== null) {
                    $this->graph->addDependency($recordKey, $previousRecordKey);
                }
                $previousRecordKey = $recordKey;
            }
            $this->queue->enqueue([$entity, $metadata, $entityKey]);
        }
    }

    /**
     * Builds the record of one entity table row. The mapping-dependent work (column matching, quoted names, columns
     * to drop) is cached per row layout by rowLayout(), so this is a few array operations per row.
     *
     * @param array<string, mixed> $table
     * @param array<string, mixed> $identifier
     * @param list<string> $identifierColumns
     * @param array<string, mixed> $row
     */
    private function addEntityRecord(
        object $entity,
        object $metadata,
        array $identifier,
        string $entityKey,
        array $table,
        array $identifierColumns,
        array $row,
    ): string {
        $layout = $this->rowLayout($table, $row, $identifierColumns);
        foreach ($layout['unmappedColumns'] as $column) {
            unset($row[$column]);
        }

        $columns = $this->anonymizer->anonymize(
            $this->entityManager,
            $metadata,
            $entity,
            $identifier,
            $table['metadata'],
            $row,
            $this->anonymization,
        );

        // Links must use the original values (e.g. an anonymized column referenced by a join table), but the record
        // holds the anonymized ones. Only the values that differ are kept; the others are read from the record.
        $originalValues = [];
        if ($columns !== $row) {
            foreach ($row as $column => $value) {
                if (!array_key_exists($column, $columns) || $columns[$column] !== $value) {
                    $originalValues[$column] = $value;
                }
            }
        }

        $recordKey = $entityKey.'@'.$table['tableKey'];
        $this->graph->add(new Record(
            $recordKey,
            $table['table'],
            $columns,
            [],
            $identifierColumns,
            $table['autoIncrement'],
            $table['binaryColumns'],
            $table['sqlTableName'],
            $layout['sqlColumnNames'],
        ));
        $this->assertMaxRecords();
        $this->entityTables[$entityKey][$table['tableKey']] = [$recordKey, $layout['columnsByLowerName'], $originalValues];

        return $recordKey;
    }

    /**
     * Matches the row columns against the mapping of a table. All rows of a table returned by the same query have the
     * same columns, so the result is cached by row signature and computed once per table instead of once per row.
     *
     * @param array<string, mixed> $table
     * @param array<string, mixed> $row
     * @param list<string> $identifierColumns
     * @return array{unmappedColumns: list<string>, sqlColumnNames: array<string, string>, columnsByLowerName: array<string, string>}
     */
    private function rowLayout(array $table, array $row, array $identifierColumns): array
    {
        $rowColumns = array_keys($row);
        $signature = $table['tableKey']."\0".implode("\0", $rowColumns)."\0\0".implode("\0", $identifierColumns);
        if (isset($this->rowLayouts[$signature])) {
            return $this->rowLayouts[$signature];
        }

        $columnsByLowerName = $this->columnsByLowerName($rowColumns);
        $mappedColumns = [];
        $sqlColumnNames = [];
        foreach ($identifierColumns as $column) {
            $rowColumn = $columnsByLowerName[strtolower($column)] ?? null;
            if ($rowColumn !== null) {
                $mappedColumns[strtolower($rowColumn)] = true;
            }
        }
        // Same order as the former per-row loops: fields, join columns, discriminator.
        foreach ($table['columns'] as [$physicalName, $sqlName]) {
            $rowColumn = $columnsByLowerName[strtolower($physicalName)] ?? null;
            if ($rowColumn === null) {
                continue;
            }
            $mappedColumns[strtolower($rowColumn)] = true;
            if ($sqlName !== null) {
                $sqlColumnNames[$rowColumn] = $sqlName;
            }
        }

        $unmappedColumns = [];
        if (!$this->dumpUnmappedColumns) {
            foreach ($rowColumns as $column) {
                if (!isset($mappedColumns[strtolower((string) $column)])) {
                    $unmappedColumns[] = (string) $column;
                }
            }
            if ($unmappedColumns !== []) {
                $columnsByLowerName = $this->columnsByLowerName(array_values(array_diff(
                    array_map('strval', $rowColumns),
                    $unmappedColumns,
                )));
            }
        }

        return $this->rowLayouts[$signature] = [
            'unmappedColumns' => $unmappedColumns,
            'sqlColumnNames' => $sqlColumnNames,
            'columnsByLowerName' => $columnsByLowerName,
        ];
    }

    /**
     * Mapping-only information about the tables of an entity class, computed once per class instead of once per row
     * (hierarchy sorting, field maps, quoted names, binary columns, generator type...).
     *
     * @return array{tables: list<array<string, mixed>>, fallbackIdentifiers: list<array{0: string, 1: string, 2: string}>}
     */
    private function entityPlan(object $metadata): array
    {
        $class = $this->mappingAccessor->className($metadata);
        if (isset($this->entityPlans[$class])) {
            return $this->entityPlans[$class];
        }

        $hierarchy = [];
        foreach ($this->mappingAccessor->parents($metadata) as $parent) {
            if ($this->entityManager->getMetadataFactory()->isTransient($parent)) {
                continue;
            }
            $hierarchy[] = $this->entityManager->getClassMetadata($parent);
        }
        $hierarchy[] = $metadata;
        usort($hierarchy, fn (object $left, object $right): int => count(class_parents($this->mappingAccessor->className($left)) ?: []) <=> count(class_parents($this->mappingAccessor->className($right)) ?: []));

        $platform = $this->platform();
        $quoteStrategy = $this->quoteStrategy();
        $identityType = defined(\Doctrine\ORM\Mapping\ClassMetadata::class.'::GENERATOR_TYPE_IDENTITY')
            ? constant(\Doctrine\ORM\Mapping\ClassMetadata::class.'::GENERATOR_TYPE_IDENTITY')
            : 4;

        $tables = [];
        $seenTables = [];
        foreach ($hierarchy as $tableMetadata) {
            $table = $this->mappingAccessor->tableName($tableMetadata);
            $tableKey = strtolower($table);
            if ($table === '' || isset($seenTables[$tableKey])) {
                continue;
            }
            $seenTables[$tableKey] = true;

            $fields = $this->mappingAccessor->fields($tableMetadata);
            $identifiers = [];
            foreach ($this->mappingAccessor->identifiers($tableMetadata) as $field) {
                $fieldMapping = $fields[$field] ?? null;
                $identifiers[] = [
                    $field,
                    $this->mappingAccessor->columnName($fieldMapping, $field),
                    (string) $this->mappingAccessor->value($fieldMapping, 'type', ''),
                ];
            }

            $binaryColumns = [];
            $columns = [];
            foreach ($fields as $field => $fieldMapping) {
                $physicalName = $this->mappingAccessor->columnName($fieldMapping, (string) $field);
                $type = strtolower((string) $this->mappingAccessor->value($fieldMapping, 'type', ''));
                if (in_array($type, ['binary', 'blob', 'varbinary', 'longblob', 'bytea'], true)) {
                    $binaryColumns[] = $physicalName;
                }
                $columns[] = [
                    $physicalName,
                    method_exists($quoteStrategy, 'getColumnName')
                        ? $quoteStrategy->getColumnName((string) $field, $tableMetadata, $platform)
                        : $physicalName,
                ];
            }
            foreach ($this->mappingAccessor->associations($tableMetadata) as $association) {
                foreach ($this->mappingAccessor->associationJoinColumns($association) as $joinColumn) {
                    $physicalName = (string) $this->mappingAccessor->value($joinColumn, 'name', '');
                    if ($physicalName === '') {
                        continue;
                    }
                    $columns[] = [
                        $physicalName,
                        method_exists($quoteStrategy, 'getJoinColumnName')
                            ? $quoteStrategy->getJoinColumnName($joinColumn, $tableMetadata, $platform)
                            : $physicalName,
                    ];
                }
            }
            $discriminator = $this->mappingAccessor->value($tableMetadata, 'discriminatorColumn');
            $discriminatorName = (string) $this->mappingAccessor->value($discriminator, 'name', '');
            if ($discriminatorName !== '') {
                $columns[] = [
                    $discriminatorName,
                    method_exists($quoteStrategy, 'getDiscriminatorColumnName')
                        ? $quoteStrategy->getDiscriminatorColumnName($tableMetadata, $platform)
                        : null,
                ];
            }

            $generatorType = method_exists($tableMetadata, 'getGeneratorType')
                ? $tableMetadata->getGeneratorType()
                : ($tableMetadata->generatorType ?? null);

            $tables[] = [
                'metadata' => $tableMetadata,
                'table' => $table,
                'tableKey' => $tableKey,
                'fetchTable' => $this->quoteTable($table, $platform),
                'sqlTableName' => method_exists($quoteStrategy, 'getTableName') ? $quoteStrategy->getTableName($tableMetadata, $platform) : null,
                'identifiers' => $identifiers,
                'binaryColumns' => $binaryColumns,
                'columns' => $columns,
                'autoIncrement' => $generatorType === $identityType,
            ];
        }

        // Inherited metadata may not expose identifier fields; the concrete class mapping is the fallback.
        $fallbackIdentifiers = [];
        $concreteFields = $this->mappingAccessor->fields($metadata);
        foreach ($this->mappingAccessor->identifiers($metadata) as $field) {
            $fieldMapping = $concreteFields[$field] ?? null;
            $fallbackIdentifiers[] = [
                $field,
                $this->mappingAccessor->columnName($fieldMapping, $field),
                (string) $this->mappingAccessor->value($fieldMapping, 'type', ''),
            ];
        }

        return $this->entityPlans[$class] = ['tables' => $tables, 'fallbackIdentifiers' => $fallbackIdentifiers];
    }

    /**
     * @param array<string, mixed> $table
     * @param array{fallbackIdentifiers: list<array{0: string, 1: string, 2: string}>} $plan
     * @param array<string, mixed> $identifier
     * @return array<string, mixed>
     */
    private function identifierCriteria(array $table, array $plan, array $identifier): array
    {
        $criteria = [];
        foreach ($table['identifiers'] as [$field, $column, $type]) {
            $value = $identifier[$field] ?? null;
            if ($value === null && !array_key_exists($field, $identifier)) {
                continue;
            }
            $criteria[$column] = $this->databaseIdentifierValue($value, $type);
        }
        if ($criteria === []) {
            foreach ($plan['fallbackIdentifiers'] as [$field, $column, $type]) {
                $criteria[$column] = $this->databaseIdentifierValue($identifier[$field] ?? null, $type);
            }
        }

        return $criteria;
    }

    private function databaseIdentifierValue(mixed $value, string $type): mixed
    {
        return $type === '' ? $value : Type::getType($type)->convertToDatabaseValue($value, $this->platform());
    }

    /**
     * Association kinds and join columns of a class, computed once per class instead of once per expanded entity.
     *
     * @return list<array<string, mixed>>
     */
    private function associationPlan(object $metadata): array
    {
        $class = $this->mappingAccessor->className($metadata);
        if (isset($this->associationPlans[$class])) {
            return $this->associationPlans[$class];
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

        return $this->associationPlans[$class] = $plans;
    }

    /**
     * Loads uninitialized proxies with one DQL query per root entity class and batch. Hydrating the rows initializes
     * the proxies that are already in the identity map, which replaces one initializeObject() query per proxy.
     * Composite and derived identifiers are left to initializeObject(), since `e IN (:entities)` needs one column.
     *
     * @param list<object> $entities
     */
    private function initializeProxies(array $entities): void
    {
        $groups = [];
        foreach ($entities as $entity) {
            if (!$this->isUninitialized($entity)) {
                continue;
            }
            $metadata = $this->metadataForEntity($entity);
            if (count($this->mappingAccessor->identifiers($metadata)) !== 1
                || (bool) $this->mappingAccessor->value($metadata, 'containsForeignIdentifier', false)
            ) {
                continue;
            }
            $groups[$this->mappingAccessor->rootEntityName($metadata)][spl_object_id($entity)] = $entity;
        }

        foreach ($groups as $rootClass => $proxies) {
            foreach (array_chunk(array_values($proxies), self::BATCH_SIZE) as $batch) {
                $this->entityManager
                    ->createQuery(sprintf('SELECT e FROM %s e WHERE e IN (:entities)', $rootClass))
                    ->setParameter('entities', $batch)
                    ->getResult();
            }
        }
    }

    /**
     * Loads the lazy to-many collections that expandEntity() (or followAllAssociations() when $allCollections is
     * true) is about to iterate, with one fetch-join DQL query per class, association and batch. Doctrine marks the
     * uninitialized collections of already managed entities as initialized when they are fetch-joined, which replaces
     * one query per collection; the targets are hydrated as well, so they need no proxy initialization later.
     *
     * @param list<object> $entities
     */
    private function initializeCollections(array $entities, bool $allCollections): void
    {
        $groups = [];
        foreach ($entities as $entity) {
            if ($this->isUninitialized($entity)) {
                continue;
            }
            $metadata = $this->metadataForEntity($entity);
            if (count($this->mappingAccessor->identifiers($metadata)) !== 1
                || (bool) $this->mappingAccessor->value($metadata, 'containsForeignIdentifier', false)
            ) {
                continue;
            }

            $class = $this->mappingAccessor->className($metadata);
            foreach ($this->associationPlan($metadata) as $plan) {
                $walked = $allCollections
                    ? $plan['toMany']
                    : $plan['manyToMany'] && ($plan['owning']
                        ? $this->followManyToManyMode !== DumpOptions::FOLLOW_MANY_TO_MANY_NONE
                        : $this->followManyToManyMode === DumpOptions::FOLLOW_MANY_TO_MANY_BOTH);
                if (!$walked) {
                    continue;
                }

                $collection = $this->mappingAccessor->fieldValue($metadata, $entity, $plan['field']);
                if (!$collection instanceof PersistentCollection || $collection->isInitialized() || $collection->isDirty()) {
                    continue;
                }
                $groups[$class.'#'.$plan['field']] ??= [$class, $plan['field'], []];
                $groups[$class.'#'.$plan['field']][2][spl_object_id($entity)] = $entity;
            }
        }

        foreach ($groups as [$class, $field, $owners]) {
            foreach (array_chunk(array_values($owners), self::BATCH_SIZE) as $batch) {
                $this->entityManager
                    ->createQuery(sprintf('SELECT e, t FROM %s e LEFT JOIN e.%s t WHERE e IN (:entities)', $class, $field))
                    ->setParameter('entities', $batch)
                    ->getResult();
            }
        }
    }

    private function isUninitialized(object $entity): bool
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        if (method_exists($unitOfWork, 'isUninitializedObject')) {
            return $unitOfWork->isUninitializedObject($entity);
        }

        return $entity instanceof Proxy && !$entity->__isInitialized();
    }

    /** @return array<string, mixed> */
    private function identifierValues(object $metadata, object $entity): array
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $identifier = $unitOfWork->getEntityIdentifier($entity);
        if ($identifier !== []) {
            return $identifier;
        }

        $values = [];
        foreach ($this->mappingAccessor->identifiers($metadata) as $field) {
            $values[$field] = $this->mappingAccessor->fieldValue($metadata, $entity, $field);
        }

        return $values;
    }

    /** @param array<string, mixed> $identifier */
    private function entityKey(object $metadata, array $identifier): string
    {
        ksort($identifier);

        // xxh128 is a non-cryptographic hash that is much faster than sha256 and collision-resistant enough to
        // identify rows inside one dump.
        return $this->mappingAccessor->rootEntityName($metadata).':'.hash('xxh128', serialize($identifier));
    }

    /** O(1) per table of the entity thanks to the lowercase column index. */
    private function recordForColumn(string $entityKey, string $column): ?string
    {
        $lowerColumn = strtolower($column);
        foreach ($this->entityTables[$entityKey] ?? [] as [$recordKey, $columnsByLowerName]) {
            if (isset($columnsByLowerName[$lowerColumn])) {
                return $recordKey;
            }
        }

        return null;
    }

    private function recordForEntityTable(string $entityKey, string $className, string $column): ?string
    {
        if ($className !== '') {
            $tableKey = $this->tableKeysByClass[$className]
                ??= strtolower($this->mappingAccessor->tableName($this->entityManager->getClassMetadata($className)));
            if (isset($this->entityTables[$entityKey][$tableKey])) {
                return $this->entityTables[$entityKey][$tableKey][0];
            }
        }

        return $this->recordForColumn($entityKey, $column);
    }

    /** Original (non-anonymized) value of an entity column, looked up in O(1) per table. */
    private function entityColumnValue(string $entityKey, string $column): mixed
    {
        $lowerColumn = strtolower($column);
        foreach ($this->entityTables[$entityKey] ?? [] as [$recordKey, $columnsByLowerName, $originalValues]) {
            if (!isset($columnsByLowerName[$lowerColumn])) {
                continue;
            }
            $actualColumn = $columnsByLowerName[$lowerColumn];
            if (array_key_exists($actualColumn, $originalValues)) {
                return $originalValues[$actualColumn];
            }

            return $this->graph->columnsOf($recordKey)[$actualColumn] ?? null;
        }

        return null;
    }

    private function requestJoinRows(string $ownerKey, string $targetKey, mixed $association, object $ownerMetadata): void
    {
        $planKey = $this->joinTablePlanKey($association, $ownerMetadata);
        if ($planKey === null) {
            return;
        }

        $requestKey = $planKey."\0".$ownerKey."\0".$targetKey;
        if (isset($this->requestedJoinRows[$requestKey])) {
            return;
        }
        $this->requestedJoinRows[$requestKey] = true;
        $this->pendingJoinRows[] = [$ownerKey, $targetKey, $planKey];
    }

    /** Builds (once per owner class and association) the mapping-only information about a join table. */
    private function joinTablePlanKey(mixed $association, object $ownerMetadata): ?string
    {
        $ownerClass = $this->mappingAccessor->className($ownerMetadata);
        $planKey = $ownerClass.'#'.(string) $this->mappingAccessor->value($association, 'fieldName', '');
        if (array_key_exists($planKey, $this->joinTablePlans)) {
            return $this->joinTablePlans[$planKey] === null ? null : $planKey;
        }

        $joinTable = $this->mappingAccessor->value($association, 'joinTable');
        $table = (string) $this->mappingAccessor->value($joinTable, 'name', '');
        $schema = $this->mappingAccessor->value($joinTable, 'schema');
        if (is_string($schema) && $schema !== '') {
            $table = $schema.'.'.$table;
        }
        if ($joinTable === null || $table === '' || $table === '.') {
            $this->joinTablePlans[$planKey] = null;

            return null;
        }

        $platform = $this->platform();
        $quoteStrategy = $this->quoteStrategy();
        $ownerColumns = (array) $this->mappingAccessor->value($joinTable, 'joinColumns', []);
        $targetColumns = (array) $this->mappingAccessor->value($joinTable, 'inverseJoinColumns', []);
        $columnReferences = static fn (array $columns, MappingAccessor $accessor): array => array_map(
            static fn (mixed $column): array => [
                (string) $accessor->value($column, 'name', ''),
                (string) $accessor->value($column, 'referencedColumnName', ''),
            ],
            array_values($columns),
        );
        $sqlColumns = [];
        foreach (array_merge($ownerColumns, $targetColumns) as $joinColumn) {
            $physicalName = (string) $this->mappingAccessor->value($joinColumn, 'name', '');
            $sqlColumns[] = [
                $physicalName,
                method_exists($quoteStrategy, 'getJoinColumnName')
                    ? $quoteStrategy->getJoinColumnName($joinColumn, $ownerMetadata, $platform)
                    : $platform->quoteIdentifier($physicalName),
            ];
        }

        $this->joinTablePlans[$planKey] = [
            'key' => $planKey,
            'table' => $table,
            'tableKey' => strtolower($table),
            'quotedTable' => method_exists($quoteStrategy, 'getJoinTableName')
                ? $quoteStrategy->getJoinTableName($association, $ownerMetadata, $platform)
                : $this->quoteTable($table, $platform),
            'ownerClass' => $ownerClass,
            'targetClass' => (string) $this->mappingAccessor->value($association, 'targetEntity', ''),
            'ownerColumns' => $columnReferences($ownerColumns, $this->mappingAccessor),
            'targetColumns' => $columnReferences($targetColumns, $this->mappingAccessor),
            'sqlColumns' => $sqlColumns,
        ];

        return $planKey;
    }

    /** Resolves the links whose both ends now have records. */
    private function flushPendingLinks(): void
    {
        if ($this->pendingDependencies !== []) {
            $dependencies = $this->pendingDependencies;
            $this->pendingDependencies = [];
            foreach ($dependencies as [$ownerKey, $targetKey, $targetClass, $joinColumns]) {
                foreach ($joinColumns as [$localColumn, $referencedColumn, $nullable]) {
                    $ownerRecord = $this->recordForColumn($ownerKey, $localColumn);
                    $targetRecord = $this->recordForEntityTable($targetKey, $targetClass, $referencedColumn);
                    if ($ownerRecord !== null && $targetRecord !== null) {
                        $this->graph->addDependency($ownerRecord, $targetRecord, [$localColumn], $nullable);
                    }
                }
            }
        }

        if ($this->pendingJoinRows !== []) {
            $this->profiled('collect.join_rows', function (): void {
                $recordCount = $this->graph->count();
                $this->flushJoinRows();
                $this->profiler?->addRows('collect.join_rows', $this->graph->count() - $recordCount);
            });
        }
    }

    /**
     * Fetches the join-table rows of every pending owner/target pair. Pairs are grouped by association and filter
     * columns, and each group is fetched with one query per batch instead of one query per pair.
     */
    private function flushJoinRows(): void
    {
        $requests = $this->pendingJoinRows;
        $this->pendingJoinRows = [];

        $resolved = [];
        $groups = [];
        foreach ($requests as $index => [$ownerKey, $targetKey, $planKey]) {
            $plan = $this->joinTablePlans[$planKey];
            $where = [];
            $dependencies = [];
            foreach ($plan['ownerColumns'] as [$name, $referenced]) {
                $record = $this->recordForEntityTable($ownerKey, $plan['ownerClass'], $referenced);
                if ($record === null) {
                    continue;
                }
                $dependencies[] = $record;
                if ($name !== '') {
                    $where[$name] = $this->entityColumnValue($ownerKey, $referenced);
                }
            }
            foreach ($plan['targetColumns'] as [$name, $referenced]) {
                $record = $this->recordForEntityTable($targetKey, $plan['targetClass'], $referenced);
                if ($record === null) {
                    continue;
                }
                $dependencies[] = $record;
                $value = $this->entityColumnValue($targetKey, $referenced);
                if ($name !== '' && $value !== null) {
                    $where[$name] = $value;
                }
            }
            if ($where === []) {
                continue;
            }

            $columns = array_map('strval', array_keys($where));
            $resolved[$index] = [$plan, $dependencies];
            $groupKey = $planKey."\0".implode("\0", $columns);
            $groups[$groupKey]['table'] = $plan['quotedTable'];
            $groups[$groupKey]['columns'] = $columns;
            $groups[$groupKey]['valueSets'][$index] = array_values($where);
        }

        $rowsByRequest = [];
        foreach ($groups as $group) {
            $rowsByRequest += $this->fetchMatchingRows($group['table'], $group['columns'], $group['valueSets']);
        }

        // Records are added pair by pair, in request order.
        foreach ($resolved as $index => [$plan, $dependencies]) {
            foreach ($rowsByRequest[$index] ?? [] as $row) {
                $recordKey = 'join:'.$plan['tableKey'].':'.hash('xxh128', serialize($row));
                $this->graph->add(new Record($recordKey, $plan['table'], $row, [], [], false, [], $plan['quotedTable'], $this->joinRowSqlColumnNames($plan, $row)));
                $this->assertMaxRecords();
                foreach ($dependencies as $dependency) {
                    $this->graph->addDependency($recordKey, $dependency);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function joinRowSqlColumnNames(array $plan, array $row): array
    {
        $rowColumns = array_keys($row);
        $signature = 'join:'.$plan['key']."\0".implode("\0", $rowColumns);
        if (isset($this->rowLayouts[$signature])) {
            return $this->rowLayouts[$signature]['sqlColumnNames'];
        }

        $columnsByLowerName = $this->columnsByLowerName($rowColumns);
        $sqlColumnNames = [];
        foreach ($plan['sqlColumns'] as [$physicalName, $sqlName]) {
            $rowColumn = $columnsByLowerName[strtolower($physicalName)] ?? null;
            if ($rowColumn !== null) {
                $sqlColumnNames[$rowColumn] = $sqlName;
            }
        }
        $this->rowLayouts[$signature] = ['sqlColumnNames' => $sqlColumnNames];

        return $sqlColumnNames;
    }

    /**
     * Fetches the rows matching many equality filters on the same columns of one table.
     *
     * Batchable requests (all values are integers or strings) are fetched with `col IN (...)` for a single column or
     * `(a = ? AND b = ?) OR ...` for several, then mapped back to their requests by value. If the database returned a
     * row that cannot be mapped back (e.g. it compares strings case-insensitively), the requests left without a row
     * are re-queried one by one, as are non-batchable requests; the result is therefore always the same as running
     * `SELECT * FROM table WHERE a = ? AND b = ?` for every request.
     *
     * @param list<string> $columns
     * @param array<int|string, list<mixed>> $valueSets request key => values, in column order
     * @return array<int|string, non-empty-list<array<string, mixed>>> request key => matching rows
     */
    private function fetchMatchingRows(string $quotedTable, array $columns, array $valueSets): array
    {
        $platform = $this->platform();
        $connection = $this->entityManager->getConnection();
        $quotedColumns = array_map(static fn (string $column): string => $platform->quoteIdentifier($column), $columns);

        $batchable = [];
        $individual = [];
        foreach ($valueSets as $requestKey => $values) {
            $lookupKey = $this->lookupKey($values);
            if ($lookupKey === null) {
                $individual[] = $requestKey;
            } else {
                $batchable[$lookupKey][] = $requestKey;
            }
        }

        $result = [];
        $chunkSize = max(1, min(self::BATCH_SIZE, intdiv(self::MAX_PARAMETERS, max(1, count($columns)))));
        foreach (array_chunk($batchable, $chunkSize, true) as $chunk) {
            $parameters = [];
            if (count($columns) === 1) {
                $where = $quotedColumns[0].' IN ('.implode(', ', array_fill(0, count($chunk), '?')).')';
                foreach ($chunk as $requestKeys) {
                    $parameters[] = $valueSets[$requestKeys[0]][0];
                }
            } else {
                $tuple = '('.implode(' AND ', array_map(static fn (string $column): string => $column.' = ?', $quotedColumns)).')';
                $where = implode(' OR ', array_fill(0, count($chunk), $tuple));
                foreach ($chunk as $requestKeys) {
                    array_push($parameters, ...$valueSets[$requestKeys[0]]);
                }
            }

            $rowColumns = null;
            $hasUnmatchedRow = false;
            foreach ($connection->fetchAllAssociative('SELECT * FROM '.$quotedTable.' WHERE '.$where, $parameters) as $row) {
                // The driver may return the column names in another case (e.g. Oracle); resolve them once per query.
                if ($rowColumns === null) {
                    $columnsByLowerName = $this->columnsByLowerName(array_keys($row));
                    $rowColumns = array_map(static fn (string $column): ?string => $columnsByLowerName[strtolower($column)] ?? null, $columns);
                }
                $values = [];
                foreach ($rowColumns as $rowColumn) {
                    $values[] = $rowColumn === null ? null : $row[$rowColumn];
                }
                $lookupKey = $this->lookupKey($values);
                if ($lookupKey === null || !isset($chunk[$lookupKey])) {
                    $hasUnmatchedRow = true;
                    continue;
                }
                foreach ($chunk[$lookupKey] as $requestKey) {
                    $result[$requestKey][] = $row;
                }
            }

            if ($hasUnmatchedRow) {
                foreach ($chunk as $requestKeys) {
                    foreach ($requestKeys as $requestKey) {
                        if (!isset($result[$requestKey])) {
                            $individual[] = $requestKey;
                        }
                    }
                }
            }
        }

        if ($individual !== []) {
            $where = implode(' AND ', array_map(static fn (string $column): string => $column.' = ?', $quotedColumns));
            foreach ($individual as $requestKey) {
                $rows = $connection->fetchAllAssociative('SELECT * FROM '.$quotedTable.' WHERE '.$where, $valueSets[$requestKey]);
                if ($rows !== []) {
                    $result[$requestKey] = $rows;
                }
            }
        }

        return $result;
    }

    /**
     * Unambiguous lookup key of a tuple of integer or string values (length-prefixed, so it can never be numeric and
     * never collide). Returns null for any other value, which is then handled by the exact per-request fallback.
     *
     * @param list<mixed> $values
     */
    private function lookupKey(array $values): ?string
    {
        $key = '';
        foreach ($values as $value) {
            if (is_int($value)) {
                $value = (string) $value;
            } elseif (!is_string($value)) {
                return null;
            }
            $key .= strlen($value).':'.$value;
        }

        return $key;
    }

    /**
     * Maps lowercase column names to the actual names; the first match wins, like the former strcasecmp() scans.
     *
     * @param list<int|string> $columns
     * @return array<string, string>
     */
    private function columnsByLowerName(array $columns): array
    {
        $columnsByLowerName = [];
        foreach ($columns as $column) {
            $columnsByLowerName[strtolower((string) $column)] ??= (string) $column;
        }

        return $columnsByLowerName;
    }

    /** Resolves (and caches per class) the mapped metadata of an entity, walking up from proxy or unmapped classes. */
    private function metadataForEntity(object $entity): object
    {
        $class = $entity::class;
        if (isset($this->metadataByClass[$class])) {
            return $this->metadataByClass[$class];
        }

        $metadataFactory = $this->entityManager->getMetadataFactory();
        while ($metadataFactory->isTransient($class)) {
            $parent = get_parent_class($class);
            if ($parent === false) {
                throw new \InvalidArgumentException(sprintf('No mapped entity metadata was found for "%s".', $entity::class));
            }
            $class = $parent;
        }

        return $this->metadataByClass[$entity::class] = $this->entityManager->getClassMetadata($class);
    }

    private function assertMaxRecords(): void
    {
        // count() does not materialize the records, so this check stays O(1) per insertion.
        $count = $this->graph->count();
        if ($this->maxRecords === null || $count <= $this->maxRecords) {
            return;
        }

        $countsByTable = [];
        foreach ($this->graph->records() as $record) {
            $countsByTable[$record->table] = ($countsByTable[$record->table] ?? 0) + 1;
        }
        ksort($countsByTable);
        $tableCounts = implode(', ', array_map(
            static fn (string $table, int $tableCount): string => sprintf('%s=%d', $table, $tableCount),
            array_keys($countsByTable),
            array_values($countsByTable),
        ));

        throw new \RuntimeException(sprintf(
            'The dump exceeded the configured max_records limit of %d (current record count: %d). Records by table: %s.',
            $this->maxRecords,
            $count,
            $tableCounts,
        ));
    }

    private function platform(): object
    {
        return $this->platform ??= $this->entityManager->getConnection()->getDatabasePlatform();
    }

    private function quoteStrategy(): object
    {
        return $this->quoteStrategy ??= $this->entityManager->getConfiguration()->getQuoteStrategy();
    }

    private function quoteTable(string $table, object $platform): string
    {
        return implode('.', array_map($platform->quoteIdentifier(...), explode('.', $table)));
    }
}
