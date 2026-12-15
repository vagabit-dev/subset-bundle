<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Psr\Log\LoggerInterface;

final class DumpGraph
{
    /**
     * Records as they were added. Their `dependencies` property may lag behind $dependencies: rebuilding an
     * immutable Record for every new edge made each addDependency() O(d), i.e. O(d²) for a record with d links.
     * Records are refreshed lazily by materialize() when they are read.
     *
     * @var array<string, Record>
     */
    private array $records = [];

    /**
     * Authoritative dependency sets (record key => dependency key => true). Sets make adding an edge O(1) and keep
     * insertion order, so materialized dependency lists are identical to the former array_unique(array_merge()).
     *
     * @var array<string, array<string, true>>
     */
    private array $dependencies = [];

    /**
     * Column lists are kept as sets for the same reason; they are only turned into lists when needed.
     *
     * @var array<string, array<string, array{columns: array<string, true>, nullable: bool}>>
     */
    private array $dependencyMetadata = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<Record>|null */
    private ?array $orderedRecordsCache = null;

    /** @var list<DeferredUpdate> */
    private array $deferredUpdatesCache = [];

    private bool $cycleLogged = false;

    public function __construct(private readonly ?LoggerInterface $logger = null)
    {
    }

    public function add(Record $record): void
    {
        $record = $this->materializeBinaryValues($record);
        $key = $record->key;

        if (isset($this->records[$key])) {
            $existing = $this->records[$key];
            // The merged record keeps the existing dependency list; the authoritative set is updated below.
            $this->records[$key] = new Record(
                $existing->key,
                $existing->table,
                array_replace($existing->columns, $record->columns),
                $existing->dependencies,
                $existing->identifierColumns ?: $record->identifierColumns,
                $existing->autoIncrement || $record->autoIncrement,
                array_values(array_unique(array_merge($existing->binaryColumns, $record->binaryColumns))),
                $existing->sqlTableName ?? $record->sqlTableName,
                array_replace($existing->sqlColumnNames, $record->sqlColumnNames),
            );
        } else {
            $this->records[$key] = $record;
            $this->dependencies[$key] = [];
        }

        foreach ($record->dependencies as $dependency) {
            // A self-dependency is never an ordering constraint.
            if ($dependency === $key) {
                continue;
            }
            $this->dependencies[$key][$dependency] = true;
            $this->mergeDependencyMetadata($key, $dependency, [], false);
        }

        // Establish the invariant used by materialize(): right after add(), the stored dependency list equals the
        // set exactly (self-dependencies and duplicates removed). This is done once per add(), not once per edge.
        $dependencies = array_map('strval', array_keys($this->dependencies[$key]));
        if ($dependencies !== $this->records[$key]->dependencies) {
            $this->records[$key] = $this->withDependencies($this->records[$key], $dependencies);
        }
        $this->invalidateOrdering();
    }

    private function materializeBinaryValues(Record $record): Record
    {
        $columns = $record->columns;
        $binaryColumns = array_fill_keys($record->binaryColumns, true);
        foreach ($columns as $column => $value) {
            if (!is_resource($value)) {
                continue;
            }

            $contents = stream_get_contents($value);
            if ($contents === false) {
                throw new \RuntimeException(sprintf('Unable to read binary value for column "%s".', $column));
            }
            $columns[$column] = $contents;
            $binaryColumns[(string) $column] = true;
        }

        return new Record(
            $record->key,
            $record->table,
            $columns,
            $record->dependencies,
            $record->identifierColumns,
            $record->autoIncrement,
            array_map('strval', array_keys($binaryColumns)),
            $record->sqlTableName,
            $record->sqlColumnNames,
        );
    }

    /** @param list<string> $columns */
    public function addDependency(string $recordKey, string $dependencyKey, array $columns = [], bool $nullable = false): void
    {
        if ($recordKey === $dependencyKey || !isset($this->records[$recordKey]) || !isset($this->records[$dependencyKey])) {
            return;
        }

        $this->mergeDependencyMetadata($recordKey, $dependencyKey, $columns, $nullable);
        // O(1): the Record object itself is only rebuilt when it is read (see materialize()).
        $this->dependencies[$recordKey][$dependencyKey] = true;
        $this->invalidateOrdering();
    }

    /** Number of records, without materializing them (used by the max_records check after every insertion). */
    public function count(): int
    {
        return count($this->records);
    }

    /**
     * Columns of a record, without materializing its dependencies. Used by the collector for O(1) value lookups.
     *
     * @return array<string, mixed>
     */
    public function columnsOf(string $recordKey): array
    {
        return isset($this->records[$recordKey]) ? $this->records[$recordKey]->columns : [];
    }

    /** @return list<Record> */
    public function orderedRecords(): array
    {
        if ($this->orderedRecordsCache !== null) {
            return $this->orderedRecordsCache;
        }

        $this->warnings = [];
        $this->cycleLogged = false;
        $records = $this->records();
        $adjacency = $this->dependencyAdjacency();
        $deferredColumns = [];
        $deferredEdges = [];
        foreach ($this->stronglyConnectedComponents($adjacency) as $component) {
            if (count($component) < 2) {
                continue;
            }

            $members = array_fill_keys($component, true);
            foreach ($component as $recordKey) {
                foreach ($adjacency[$recordKey] as $dependencyKey) {
                    if (!isset($members[$dependencyKey])) {
                        continue;
                    }
                    $metadata = $this->dependencyMetadata[$recordKey][$dependencyKey] ?? ['columns' => [], 'nullable' => false];
                    if (!$metadata['nullable'] || $metadata['columns'] === []) {
                        continue;
                    }

                    $record = $records[$recordKey];
                    $columns = array_map('strval', array_keys($metadata['columns']));
                    foreach ($columns as $column) {
                        if (!array_key_exists($column, $record->columns)) {
                            continue 2;
                        }
                    }

                    $deferredEdges[$recordKey][$dependencyKey] = true;
                    foreach ($columns as $column) {
                        $deferredColumns[$recordKey][$column] = $record->columns[$column];
                    }
                }
            }
        }

        foreach ($deferredEdges as $recordKey => $dependencies) {
            $adjacency[$recordKey] = array_values(array_filter(
                $adjacency[$recordKey],
                static fn (string $dependencyKey): bool => !isset($dependencies[$dependencyKey]),
            ));
        }

        $recordsForSort = $records;
        foreach ($deferredColumns as $recordKey => $columns) {
            $record = $records[$recordKey];
            $values = $record->columns;
            foreach (array_keys($columns) as $column) {
                $values[$column] = null;
            }
            $recordsForSort[$recordKey] = new Record(
                $record->key,
                $record->table,
                $values,
                $record->dependencies,
                $record->identifierColumns,
                $record->autoIncrement,
                $record->binaryColumns,
                $record->sqlTableName,
                $record->sqlColumnNames,
            );
        }

        $this->deferredUpdatesCache = [];
        foreach ($records as $recordKey => $record) {
            if (isset($deferredColumns[$recordKey])) {
                $this->deferredUpdatesCache[] = new DeferredUpdate($record, $deferredColumns[$recordKey]);
            }
        }

        $state = [];
        $ordered = [];
        foreach (array_keys($recordsForSort) as $key) {
            if (($state[$key] ?? 0) === 2) {
                continue;
            }

            $stack = [['key' => $key, 'dependency_index' => 0]];
            $state[$key] = 1;
            while ($stack !== []) {
                $frameIndex = count($stack) - 1;
                $currentKey = $stack[$frameIndex]['key'];
                $dependencies = $adjacency[$currentKey];
                if ($stack[$frameIndex]['dependency_index'] < count($dependencies)) {
                    $dependency = $dependencies[$stack[$frameIndex]['dependency_index']];
                    ++$stack[$frameIndex]['dependency_index'];
                    if (!isset($this->records[$dependency]) || ($state[$dependency] ?? 0) === 2) {
                        continue;
                    }
                    if (($state[$dependency] ?? 0) === 1) {
                        $path = array_map(static fn (array $frame): string => $frame['key'], $stack);
                        $cycle = array_slice($path, (int) array_search($dependency, $path, true));
                        $cycle[] = $dependency;
                        $this->warnings[] = 'Unresolvable foreign-key cycle (non-nullable columns): '.implode(' -> ', $cycle).'. Import with foreign-key checks disabled.';
                        if (!$this->cycleLogged) {
                            $this->cycleLogged = true;
                            $this->logger?->debug('Dependency cycle detected: '.implode(' -> ', $cycle));
                        }

                        continue;
                    }

                    $state[$dependency] = 1;
                    $stack[] = ['key' => $dependency, 'dependency_index' => 0];

                    continue;
                }

                $state[$currentKey] = 2;
                $ordered[] = $recordsForSort[$currentKey];
                array_pop($stack);
            }
        }

        return $this->orderedRecordsCache = $ordered;
    }

    /** @return list<DeferredUpdate> */
    public function deferredUpdates(): array
    {
        $this->orderedRecords();

        return $this->deferredUpdatesCache;
    }

    /**
     * Detects the first dependency cycle only (to bound time and memory); the cycle is a list of record keys
     * where the last key depends back on the first.
     *
     * @return list<list<string>>
     */
    public function findCycles(): array
    {
        return $this->findFirstCycle($this->dependencyAdjacency(onlyNonNullable: true));
    }

    /** @return array<string, Record> */
    public function records(): array
    {
        foreach ($this->records as $key => $record) {
            $this->records[$key] = $this->materialize($record);
        }

        return $this->records;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        $this->orderedRecords();

        return array_values(array_unique($this->warnings));
    }

    /**
     * @param array<string, list<string>> $adjacency
     * @return list<list<string>>
     */
    private function stronglyConnectedComponents(array $adjacency): array
    {
        $nextIndex = 0;
        $indices = [];
        $lowLinks = [];
        $stack = [];
        $onStack = [];
        $components = [];

        foreach (array_keys($adjacency) as $root) {
            if (isset($indices[$root])) {
                continue;
            }

            $frames = [['key' => $root, 'next' => 0, 'parent' => null]];
            while ($frames !== []) {
                $frameIndex = count($frames) - 1;
                $key = $frames[$frameIndex]['key'];
                if (!isset($indices[$key])) {
                    $indices[$key] = $nextIndex;
                    $lowLinks[$key] = $nextIndex;
                    ++$nextIndex;
                    $stack[] = $key;
                    $onStack[$key] = true;
                }

                if ($frames[$frameIndex]['next'] < count($adjacency[$key])) {
                    $dependency = $adjacency[$key][$frames[$frameIndex]['next']];
                    ++$frames[$frameIndex]['next'];
                    if (!isset($indices[$dependency])) {
                        $frames[] = ['key' => $dependency, 'next' => 0, 'parent' => $key];

                        continue;
                    }
                    if (isset($onStack[$dependency])) {
                        $lowLinks[$key] = min($lowLinks[$key], $indices[$dependency]);
                    }

                    continue;
                }

                $frame = array_pop($frames);
                if ($frame['parent'] !== null) {
                    $lowLinks[$frame['parent']] = min($lowLinks[$frame['parent']], $lowLinks[$key]);
                }
                if ($lowLinks[$key] !== $indices[$key]) {
                    continue;
                }

                $component = [];
                do {
                    $member = array_pop($stack);
                    unset($onStack[$member]);
                    $component[] = $member;
                } while ($member !== $key);
                $components[] = $component;
            }
        }

        return $components;
    }

    /**
     * @param array<string, list<string>> $adjacency
     * @return list<list<string>>
     */
    private function findFirstCycle(array $adjacency): array
    {
        $state = [];
        foreach (array_keys($adjacency) as $root) {
            if (isset($state[$root])) {
                continue;
            }

            $stack = [['key' => $root, 'index' => 0]];
            $state[$root] = 1;
            while ($stack !== []) {
                $frame = count($stack) - 1;
                $currentKey = $stack[$frame]['key'];
                $dependencies = $adjacency[$currentKey];
                if ($stack[$frame]['index'] >= count($dependencies)) {
                    $state[$currentKey] = 2;
                    array_pop($stack);

                    continue;
                }

                $dependency = $dependencies[$stack[$frame]['index']++];
                if (!isset($this->records[$dependency]) || ($state[$dependency] ?? 0) === 2) {
                    continue;
                }
                if (($state[$dependency] ?? 0) === 1) {
                    $path = array_map(static fn (array $f): string => $f['key'], $stack);
                    $cycle = array_slice($path, (int) array_search($dependency, $path, true));

                    return [$cycle];
                }

                $state[$dependency] = 1;
                $stack[] = ['key' => $dependency, 'index' => 0];
            }
        }

        return [];
    }

    /**
     * Returns the record with its dependency list synchronized with the dependency set. add() stores records whose
     * list equals the set, and the set only grows afterwards, so equal sizes mean the lists are identical.
     */
    private function materialize(Record $record): Record
    {
        $dependencies = $this->dependencies[$record->key] ?? [];
        if (count($dependencies) === count($record->dependencies)) {
            return $record;
        }

        return $this->withDependencies($record, array_map('strval', array_keys($dependencies)));
    }

    /** @param list<string> $dependencies */
    private function withDependencies(Record $record, array $dependencies): Record
    {
        return new Record(
            $record->key,
            $record->table,
            $record->columns,
            $dependencies,
            $record->identifierColumns,
            $record->autoIncrement,
            $record->binaryColumns,
            $record->sqlTableName,
            $record->sqlColumnNames,
        );
    }

    /** @param list<string> $columns */
    private function mergeDependencyMetadata(string $recordKey, string $dependencyKey, array $columns, bool $nullable): void
    {
        if (!isset($this->dependencyMetadata[$recordKey][$dependencyKey])) {
            $this->dependencyMetadata[$recordKey][$dependencyKey] = [
                'columns' => array_fill_keys($columns, true),
                'nullable' => $nullable,
            ];

            return;
        }

        // In-place set union instead of array_unique(array_merge()): O(columns) instead of rebuilding the list.
        $metadata = &$this->dependencyMetadata[$recordKey][$dependencyKey];
        foreach ($columns as $column) {
            $metadata['columns'][$column] = true;
        }
        $metadata['nullable'] = $metadata['nullable'] && $nullable;
        unset($metadata);
    }

    /** @return array<string, list<string>> */
    private function dependencyAdjacency(bool $onlyNonNullable = false): array
    {
        $adjacency = array_fill_keys(array_keys($this->records), []);
        foreach ($this->dependencies as $recordKey => $dependencies) {
            foreach ($dependencies as $dependencyKey => $_) {
                $dependencyKey = (string) $dependencyKey;
                if (!isset($this->records[$dependencyKey])) {
                    continue;
                }
                $metadata = $this->dependencyMetadata[$recordKey][$dependencyKey] ?? ['columns' => [], 'nullable' => false];
                if ($onlyNonNullable && $metadata['nullable']) {
                    continue;
                }
                $adjacency[$recordKey][] = $dependencyKey;
            }
        }

        return $adjacency;
    }

    private function invalidateOrdering(): void
    {
        $this->orderedRecordsCache = null;
        $this->deferredUpdatesCache = [];
        $this->warnings = [];
        $this->cycleLogged = false;
    }
}