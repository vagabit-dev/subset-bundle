<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

final class DumpOptions
{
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
    ) {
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
        ];
    }
}