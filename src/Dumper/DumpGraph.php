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
     * Foreign-key columns of nullable edges only (record key => dependency key => column set). Only nullable edges
     * can be deferred or ignored by findCycles(), so non-nullable edges, the vast majority, store nothing here;
     * an edge present in $dependencies but absent from this map is non-nullable.
     *
     * @var array<string, array<string, array<string, true>>>
     */
    private array $nullableDependencyColumns = [];

    /**
     * Warnings added explicitly through addWarning(); they survive graph changes and re-ordering.
     *
     * @var list<string>
     */
    private array $warnings = [];

    /**
     * Warnings produced by the last ordering run; they are recomputed whenever the ordering is invalidated.
     *
     * @var list<string>
     */
    private array $orderingWarnings = [];

    private ?DiscoveryReport $discoveryReport = null;

    /** @var list<Record>|null */
    private ?array $orderedRecordsCache = null;

    /** @var list<DeferredUpdate> */
    private array $deferredUpdatesCache = [];

    /** @var array<string, array<string, true>> */
    private array $deferredDependenciesCache = [];

    private bool $cycleLogged = false;

    public function __construct(private readonly ?LoggerInterface $logger = null, private readonly bool $canonicalOrder = false)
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
                $existing->fingerprint ?? $record->fingerprint,
                $existing->version ?? $record->version,
            );
        } else {
            $this->records[$key] = $record;
            $this->dependencies[$key] = [];
        }

        if ($record->dependencies === [] && $this->records[$key]->dependencies === [] && $this->dependencies[$key] === []) {
            // Fast path (always taken for rows from the collector): nothing to synchronize.
            $this->invalidateOrdering();

            return;
        }

        foreach ($record->dependencies as $dependency) {
            // A self-dependency is never an ordering constraint.
            if ($dependency === $key) {
                continue;
            }
            $this->mergeDependencyMetadata($key, $dependency, [], false);
            $this->dependencies[$key][$dependency] = true;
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
        $hasResource = false;
        foreach ($record->columns as $value) {
            if (is_resource($value)) {
                $hasResource = true;
                break;
            }
        }
        if (!$hasResource && $record->binaryColumns === []) {
            // Most rows: keep the record as is instead of allocating an identical copy.
            return $record;
        }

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
            $record->fingerprint,
            $record->version,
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

    /** @param array<string, true> $keys */
    public function subset(array $keys): self
    {
        $subset = new self($this->logger, $this->canonicalOrder);
        foreach ($this->records as $key => $record) {
            if (!isset($keys[$key])) {
                continue;
            }
            $subset->add(new Record(
                $record->key,
                $record->table,
                $record->columns,
                [],
                $record->identifierColumns,
                $record->autoIncrement,
                $record->binaryColumns,
                $record->sqlTableName,
                $record->sqlColumnNames,
                $record->fingerprint,
                $record->version,
            ));
        }

        foreach ($this->dependencies as $recordKey => $dependencies) {
            if (!isset($keys[$recordKey])) {
                continue;
            }
            foreach ($dependencies as $dependencyKey => $_) {
                $dependencyKey = (string) $dependencyKey;
                if (!isset($keys[$dependencyKey])) {
                    continue;
                }
                $nullableColumns = $this->nullableDependencyColumns[$recordKey][$dependencyKey] ?? null;
                $subset->addDependency(
                    $recordKey,
                    $dependencyKey,
                    $nullableColumns === null ? [] : array_map('strval', array_keys($nullableColumns)),
                    $nullableColumns !== null,
                );
            }
        }

        foreach ($this->warnings as $warning) {
            $subset->addWarning($warning);
        }

        return $subset;
    }

    public function setDiscoveryReport(DiscoveryReport $report): void
    {
        $this->discoveryReport = $report;
    }

    public function discoveryReport(): ?DiscoveryReport
    {
        return $this->discoveryReport;
    }

    public function addWarning(string $warning): void
    {
        if (!in_array($warning, $this->warnings, true)) {
            $this->warnings[] = $warning;
        }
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

        $this->orderingWarnings = [];
        $this->cycleLogged = false;
        $records = $this->records();
        if ($this->canonicalOrder) {
            $this->canonicalizeRecords($records);
        }
        $adjacency = $this->dependencyAdjacency(recordKeys: array_keys($records));
        if ($this->canonicalOrder) {
            $rank = array_flip(array_keys($records));
            foreach ($records as $key => $_record) {
                if (count($adjacency[$key]) > 1) {
                    usort($adjacency[$key], static fn (string $left, string $right): int => $rank[$left] <=> $rank[$right]);
                }
            }
        }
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
                    $nullableColumns = $this->nullableDependencyColumns[$recordKey][$dependencyKey] ?? [];
                    if ($nullableColumns === []) {
                        continue;
                    }

                    $record = $records[$recordKey];
                    $columns = array_map('strval', array_keys($nullableColumns));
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
                $record->fingerprint,
                $record->version,
            );
        }

        $this->deferredUpdatesCache = [];
        foreach ($records as $recordKey => $record) {
            if (isset($deferredColumns[$recordKey])) {
                $this->deferredUpdatesCache[] = new DeferredUpdate($record, $deferredColumns[$recordKey]);
            }
        }
        $this->deferredDependenciesCache = $deferredEdges;

        // Kahn's algorithm with one ready queue per table: the current table is drained before switching, so rows
        // of the same table come out consecutively and writers can coalesce them into multi-row INSERTs. When every
        // queue is empty but records remain, they are blocked by an unresolvable cycle; a depth-first walk from the
        // first remaining record emits them (reporting the cycle) and the queues take over again. O(V + E).
        $keys = array_keys($recordsForSort);
        $position = array_flip($keys);
        $tableOf = [];
        $indegree = [];
        $dependents = [];
        $ready = [];
        $readyHead = [];
        foreach ($recordsForSort as $key => $record) {
            $tableOf[$key] = $record->table;
            $indegree[$key] = count($adjacency[$key]);
            foreach ($adjacency[$key] as $dependencyKey) {
                $dependents[$dependencyKey][] = $key;
            }
        }
        foreach ($indegree as $key => $degree) {
            if ($degree === 0) {
                $ready[$tableOf[$key]][] = $key;
                $readyHead[$tableOf[$key]] = 0;
            }
        }

        $state = [];
        $ordered = [];
        $remaining = count($recordsForSort);
        $emit = static function (int|string $key) use (&$state, &$ordered, &$remaining, &$indegree, &$ready, &$readyHead, $dependents, $tableOf, $recordsForSort): void {
            $state[$key] = 2;
            $ordered[] = $recordsForSort[$key];
            --$remaining;
            foreach ($dependents[$key] ?? [] as $dependent) {
                if (--$indegree[$dependent] === 0 && !isset($state[$dependent])) {
                    $table = $tableOf[$dependent];
                    $ready[$table][] = $dependent;
                    $readyHead[$table] ??= 0;
                }
            }
        };
        $peek = static function (int|string $table) use (&$ready, &$readyHead, &$state): int|string|null {
            while ($readyHead[$table] < count($ready[$table])) {
                $key = $ready[$table][$readyHead[$table]];
                if (!isset($state[$key])) {
                    return $key;
                }
                ++$readyHead[$table];
            }

            return null;
        };

        $currentTable = null;
        $nextRoot = 0;
        while ($remaining > 0) {
            $key = $currentTable === null ? null : $peek($currentTable);
            if ($key === null) {
                // Switch to the table whose next ready record was added first, which keeps the output stable.
                $currentTable = null;
                $bestPosition = PHP_INT_MAX;
                foreach (array_keys($ready) as $table) {
                    $candidate = $peek($table);
                    if ($candidate !== null && $position[$candidate] < $bestPosition) {
                        $bestPosition = $position[$candidate];
                        $currentTable = $table;
                        $key = $candidate;
                    }
                }
            }
            if ($key !== null && $currentTable !== null) {
                ++$readyHead[$currentTable];
                $emit($key);

                continue;
            }

            while (isset($state[$keys[$nextRoot]])) {
                ++$nextRoot;
            }
            $key = $keys[$nextRoot];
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
                        $this->orderingWarnings[] = 'Unresolvable foreign-key cycle (non-nullable columns): '.implode(' -> ', $cycle).'. Import with foreign-key checks disabled.';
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

                $emit($currentKey);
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

    /** @return array<string, array<string, true>> */
    public function deferredDependencies(): array
    {
        $this->orderedRecords();

        return $this->deferredDependenciesCache;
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

        return array_values(array_unique(array_merge($this->orderingWarnings, $this->warnings)));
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
            $record->fingerprint,
            $record->version,
        );
    }

    /** @param list<string> $columns */
    private function mergeDependencyMetadata(string $recordKey, string $dependencyKey, array $columns, bool $nullable): void
    {
        // An edge is nullable only while every link that produced it is nullable.
        if (!$nullable) {
            unset($this->nullableDependencyColumns[$recordKey][$dependencyKey]);

            return;
        }
        if (!isset($this->dependencies[$recordKey][$dependencyKey])) {
            $this->nullableDependencyColumns[$recordKey][$dependencyKey] = array_fill_keys($columns, true);

            return;
        }
        if (!isset($this->nullableDependencyColumns[$recordKey][$dependencyKey])) {
            // The existing edge is non-nullable and stays so.
            return;
        }

        // In-place set union instead of array_unique(array_merge()): O(columns) instead of rebuilding the list.
        foreach ($columns as $column) {
            $this->nullableDependencyColumns[$recordKey][$dependencyKey][$column] = true;
        }
    }

    /** @param list<string>|null $recordKeys
     *  @return array<string, list<string>>
     */
    private function dependencyAdjacency(bool $onlyNonNullable = false, ?array $recordKeys = null): array
    {
        $recordKeys ??= array_map('strval', array_keys($this->records));
        $adjacency = array_fill_keys($recordKeys, []);
        foreach ($recordKeys as $recordKey) {
            $dependencies = $this->dependencies[$recordKey] ?? [];
            foreach ($dependencies as $dependencyKey => $_) {
                $dependencyKey = (string) $dependencyKey;
                if (!isset($this->records[$dependencyKey])) {
                    continue;
                }
                if ($onlyNonNullable && isset($this->nullableDependencyColumns[$recordKey][$dependencyKey])) {
                    continue;
                }
                $adjacency[$recordKey][] = $dependencyKey;
            }
        }

        return $adjacency;
    }

    /** @param array<string, Record> $records */
    private function canonicalizeRecords(array &$records): void
    {
        $byTable = [];
        foreach ($records as $record) {
            $table = $record->table;
            if (!isset($byTable[$table])) {
                $byTable[$table] = ['numeric' => true, 'records' => []];
            }
            $group = &$byTable[$table];
            $identifierColumns = $record->identifierColumns;
            $identifier = count($identifierColumns) === 1 ? ($record->columns[$identifierColumns[0]] ?? null) : null;
            if ($group['numeric'] && self::isIntegerIdentifier($identifier)) {
                $identifierKey = self::normalizeIntegerIdentifier($identifier);
                if (array_key_exists($identifierKey, $group['records'])) {
                    $group['records'] = array_values($group['records']);
                    $group['numeric'] = false;
                    $group['records'][] = $record;
                } else {
                    $group['records'][$identifierKey] = $record;
                }

                unset($group);

                continue;
            }

            if ($group['numeric']) {
                $group['records'] = array_values($group['records']);
                $group['numeric'] = false;
            }
            $group['records'][] = $record;
            unset($group);
        }
        ksort($byTable, SORT_STRING);

        $records = [];
        foreach ($byTable as &$group) {
            if ($group['numeric']) {
                ksort($group['records'], SORT_NUMERIC);
                foreach ($group['records'] as $record) {
                    $records[$record->key] = $record;
                }
                unset($group['records']);

                continue;
            }

            usort($group['records'], static function (Record $left, Record $right): int {
                $leftIdentifiers = self::identifierTuple($left);
                $rightIdentifiers = self::identifierTuple($right);
                $length = min(count($leftIdentifiers), count($rightIdentifiers));
                for ($index = 0; $index < $length; ++$index) {
                    $comparison = self::compareIdentifierValues($leftIdentifiers[$index], $rightIdentifiers[$index]);
                    if ($comparison !== 0) {
                        return $comparison;
                    }
                }

                return count($leftIdentifiers) <=> count($rightIdentifiers) ?: strcmp($left->key, $right->key);
            });
            foreach ($group['records'] as $record) {
                $records[$record->key] = $record;
            }
            unset($group['records']);
        }
        unset($group);
    }

    private static function isIntegerIdentifier(mixed $identifier): bool
    {
        return is_int($identifier) || (is_string($identifier) && preg_match('/^-?\d+$/D', $identifier) === 1);
    }

    private static function normalizeIntegerIdentifier(int|string $identifier): string
    {
        $value = (string) $identifier;
        $negative = str_starts_with($value, '-');
        $digits = ltrim($negative ? substr($value, 1) : $value, '0');
        if ($digits === '') {
            return '0';
        }

        return ($negative ? '-' : '').$digits;
    }

    private static function compareIdentifierValues(mixed $left, mixed $right): int
    {
        if (self::isIntegerIdentifier($left) && self::isIntegerIdentifier($right)) {
            $left = self::normalizeIntegerIdentifier($left);
            $right = self::normalizeIntegerIdentifier($right);
            $leftNegative = str_starts_with($left, '-');
            $rightNegative = str_starts_with($right, '-');
            if ($leftNegative !== $rightNegative) {
                return $leftNegative ? -1 : 1;
            }

            $leftDigits = $leftNegative ? substr($left, 1) : $left;
            $rightDigits = $rightNegative ? substr($right, 1) : $right;
            $comparison = strlen($leftDigits) <=> strlen($rightDigits) ?: strcmp($leftDigits, $rightDigits);

            return $leftNegative ? -$comparison : $comparison;
        }

        return strcmp((string) $left, (string) $right);
    }

    /** @return list<mixed> */
    private static function identifierTuple(Record $record): array
    {
        $identifier = [];
        foreach ($record->identifierColumns as $column) {
            if (!array_key_exists($column, $record->columns)) {
                return [];
            }
            $identifier[] = $record->columns[$column];
        }

        return $identifier;
    }

    private function invalidateOrdering(): void
    {
        $this->orderedRecordsCache = null;
        $this->deferredUpdatesCache = [];
        $this->deferredDependenciesCache = [];
        $this->orderingWarnings = [];
        $this->cycleLogged = false;
    }
}