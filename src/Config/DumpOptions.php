<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

final class DumpOptions
{
    public const HEADER_NONE = 'none';
    public const HEADER_SIMPLE = 'simple';
    public const HEADER_RICH = 'rich';

    public const FOLLOW_MANY_TO_MANY_OWNING = 'owning';
    public const FOLLOW_MANY_TO_MANY_BOTH = 'both';
    public const FOLLOW_MANY_TO_MANY_NONE = 'none';

    public readonly bool $followManyToMany;
    public readonly string $followManyToManyMode;

    public function __construct(
        public readonly bool $disableForeignKeys = true,
        bool $followManyToMany = true,
        public readonly bool $resetSequences = false,
        public readonly bool $transaction = false,
        public readonly ?int $maxRecords = null,
        ?string $followManyToManyMode = null,
        public readonly bool $dumpUnmappedColumns = true,
        // Number of rows per INSERT statement. 1 (the default) keeps one statement per row; larger values group
        // consecutive rows of the same table into multi-row INSERTs, which makes dumps smaller and imports faster.
        public readonly int $insertBatchSize = 1,
        public readonly bool $autodiscovery = false,
        public readonly ?int $autodiscoveryDepth = 1,
        /** @var list<class-string> */
        public readonly array $autodiscoveryExclude = [],
        public readonly bool $includeUnmappedTables = false,
        /** @var list<string> */
        public readonly array $unmappedTablesExclude = [],
        public readonly string $header = self::HEADER_SIMPLE,
        public readonly bool $deterministicOrder = true,
        public readonly bool $strict = false,
        public readonly bool $full = false,
    ) {
        if (!in_array($header, [self::HEADER_NONE, self::HEADER_SIMPLE, self::HEADER_RICH], true)) {
            throw new \InvalidArgumentException(sprintf('Invalid header mode "%s"; expected "none", "simple", or "rich".', $header));
        }
        $mode = $followManyToManyMode ?? ($followManyToMany ? self::FOLLOW_MANY_TO_MANY_BOTH : self::FOLLOW_MANY_TO_MANY_NONE);
        if (!in_array($mode, [self::FOLLOW_MANY_TO_MANY_OWNING, self::FOLLOW_MANY_TO_MANY_BOTH, self::FOLLOW_MANY_TO_MANY_NONE], true)) {
            throw new \InvalidArgumentException(sprintf('Invalid follow_many_to_many mode "%s".', $mode));
        }
        if ($maxRecords !== null && $maxRecords < 1) {
            throw new \InvalidArgumentException('The max_records option must be greater than zero.');
        }
        if ($insertBatchSize < 1) {
            throw new \InvalidArgumentException('The insert_batch_size option must be greater than zero.');
        }
        if ($autodiscoveryDepth !== null && $autodiscoveryDepth < 1) {
            throw new \InvalidArgumentException('The autodiscovery_depth option must be null or greater than zero.');
        }
        if (!array_is_list($autodiscoveryExclude)) {
            throw new \InvalidArgumentException('The autodiscovery_exclude option must be a list of non-empty class names.');
        }
        foreach ($autodiscoveryExclude as $class) {
            if (!is_string($class) || trim($class) === '') {
                throw new \InvalidArgumentException('The autodiscovery_exclude option must be a list of non-empty class names.');
            }
        }
        if (!array_is_list($unmappedTablesExclude)) {
            throw new \InvalidArgumentException('The unmapped_tables_exclude option must be a list of non-empty table names.');
        }
        foreach ($unmappedTablesExclude as $table) {
            if (!is_string($table) || trim($table) === '') {
                throw new \InvalidArgumentException('The unmapped_tables_exclude option must be a list of non-empty table names.');
            }
        }

        $this->followManyToManyMode = $mode;
        $this->followManyToMany = $mode !== self::FOLLOW_MANY_TO_MANY_NONE;
    }

    /** @param array<string, mixed> $options */
    public static function fromArray(array $options): self
    {
        $followManyToMany = $options['follow_many_to_many'] ?? true;
        if (is_bool($followManyToMany)) {
            $mode = $followManyToMany ? self::FOLLOW_MANY_TO_MANY_BOTH : self::FOLLOW_MANY_TO_MANY_NONE;
        } elseif (is_string($followManyToMany) && in_array($followManyToMany, [self::FOLLOW_MANY_TO_MANY_OWNING, self::FOLLOW_MANY_TO_MANY_BOTH, self::FOLLOW_MANY_TO_MANY_NONE], true)) {
            $mode = $followManyToMany;
        } else {
            throw new \InvalidArgumentException('The follow_many_to_many option must be a boolean or one of "owning", "both", or "none".');
        }

        $maxRecords = $options['max_records'] ?? null;
        if ($maxRecords !== null && !is_int($maxRecords)) {
            throw new \InvalidArgumentException('The max_records option must be an integer or null.');
        }

        $insertBatchSize = $options['insert_batch_size'] ?? 1;
        if (!is_int($insertBatchSize)) {
            throw new \InvalidArgumentException('The insert_batch_size option must be an integer.');
        }

        $autodiscovery = $options['autodiscovery'] ?? false;
        if (!is_bool($autodiscovery)) {
            throw new \InvalidArgumentException('The autodiscovery option must be a boolean.');
        }

        $autodiscoveryDepth = array_key_exists('autodiscovery_depth', $options) ? $options['autodiscovery_depth'] : 1;
        if ($autodiscoveryDepth !== null && !is_int($autodiscoveryDepth)) {
            throw new \InvalidArgumentException('The autodiscovery_depth option must be an integer or null.');
        }

        $autodiscoveryExclude = $options['autodiscovery_exclude'] ?? [];
        if (!is_array($autodiscoveryExclude)) {
            throw new \InvalidArgumentException('The autodiscovery_exclude option must be a list of non-empty class names.');
        }

        $includeUnmappedTables = $options['include_unmapped_tables'] ?? false;
        if (!is_bool($includeUnmappedTables)) {
            throw new \InvalidArgumentException('The include_unmapped_tables option must be a boolean.');
        }

        $unmappedTablesExclude = $options['unmapped_tables_exclude'] ?? [];
        if (!is_array($unmappedTablesExclude)) {
            throw new \InvalidArgumentException('The unmapped_tables_exclude option must be a list of non-empty table names.');
        }

        $header = $options['header'] ?? self::HEADER_SIMPLE;
        if (!is_string($header)) {
            throw new \InvalidArgumentException('The header option must be "none", "simple", or "rich".');
        }

        $deterministicOrder = $options['deterministic_order'] ?? true;
        if (!is_bool($deterministicOrder)) {
            throw new \InvalidArgumentException('The deterministic_order option must be a boolean.');
        }
        $strict = $options['strict'] ?? false;
        if (!is_bool($strict)) {
            throw new \InvalidArgumentException('The strict option must be a boolean.');
        }
        $full = $options['full'] ?? false;
        if (!is_bool($full)) {
            throw new \InvalidArgumentException('The full option must be a boolean.');
        }

        return new self(
            (bool) ($options['disable_foreign_keys'] ?? true),
            $mode !== self::FOLLOW_MANY_TO_MANY_NONE,
            (bool) ($options['reset_sequences'] ?? false),
            (bool) ($options['transaction'] ?? false),
            $maxRecords,
            $mode,
            (bool) ($options['dump_unmapped_columns'] ?? true),
            $insertBatchSize,
            $autodiscovery,
            $autodiscoveryDepth,
            $autodiscoveryExclude,
            $includeUnmappedTables,
            $unmappedTablesExclude,
            $header,
            $deterministicOrder,
            $strict,
            $full,
        );
    }

    /** @param list<string>|null $exclude */
    public function withAutodiscovery(?bool $enabled, ?int $depth, bool $depthSet, ?array $exclude): self
    {
        return new self(
            $this->disableForeignKeys,
            $this->followManyToMany,
            $this->resetSequences,
            $this->transaction,
            $this->maxRecords,
            $this->followManyToManyMode,
            $this->dumpUnmappedColumns,
            $this->insertBatchSize,
            $enabled ?? $this->autodiscovery,
            $depthSet ? $depth : $this->autodiscoveryDepth,
            $exclude ?? $this->autodiscoveryExclude,
            $this->includeUnmappedTables,
            $this->unmappedTablesExclude,
            $this->header,
            $this->deterministicOrder,
            $this->strict,
            $this->full,
        );
    }

    public function withHeader(string $header): self
    {
        return new self(
            $this->disableForeignKeys,
            $this->followManyToMany,
            $this->resetSequences,
            $this->transaction,
            $this->maxRecords,
            $this->followManyToManyMode,
            $this->dumpUnmappedColumns,
            $this->insertBatchSize,
            $this->autodiscovery,
            $this->autodiscoveryDepth,
            $this->autodiscoveryExclude,
            $this->includeUnmappedTables,
            $this->unmappedTablesExclude,
            $header,
            $this->deterministicOrder,
            $this->strict,
            $this->full,
        );
    }

    public function withDeterministicOrder(bool $deterministicOrder): self
    {
        return new self(
            $this->disableForeignKeys,
            $this->followManyToMany,
            $this->resetSequences,
            $this->transaction,
            $this->maxRecords,
            $this->followManyToManyMode,
            $this->dumpUnmappedColumns,
            $this->insertBatchSize,
            $this->autodiscovery,
            $this->autodiscoveryDepth,
            $this->autodiscoveryExclude,
            $this->includeUnmappedTables,
            $this->unmappedTablesExclude,
            $this->header,
            $deterministicOrder,
            $this->strict,
            $this->full,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'disable_foreign_keys' => $this->disableForeignKeys,
            'follow_many_to_many' => match ($this->followManyToManyMode) {
                self::FOLLOW_MANY_TO_MANY_OWNING => self::FOLLOW_MANY_TO_MANY_OWNING,
                self::FOLLOW_MANY_TO_MANY_BOTH => true,
                self::FOLLOW_MANY_TO_MANY_NONE => false,
            },
            'reset_sequences' => $this->resetSequences,
            'transaction' => $this->transaction,
            'max_records' => $this->maxRecords,
            'dump_unmapped_columns' => $this->dumpUnmappedColumns,
            'insert_batch_size' => $this->insertBatchSize,
            'autodiscovery' => $this->autodiscovery,
            'autodiscovery_depth' => $this->autodiscoveryDepth,
            'autodiscovery_exclude' => $this->autodiscoveryExclude,
            'include_unmapped_tables' => $this->includeUnmappedTables,
            'unmapped_tables_exclude' => $this->unmappedTablesExclude,
            'header' => $this->header,
            'deterministic_order' => $this->deterministicOrder,
            'strict' => $this->strict,
            'full' => $this->full,
        ];
    }
}