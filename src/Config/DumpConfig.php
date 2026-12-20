<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;

final class DumpConfig
{
    /** @var list<EntitySelection> */
    public readonly array $entities;
    public readonly DumpOptions $options;
    public readonly AnonymizationConfig $anonymization;
    /** @var list<string> */
    public readonly array $formats;
    /** @var list<TableSelection> */
    public readonly array $tables;
    public readonly ?string $profile;
    public readonly bool $plain;
    public readonly bool $allowPlain;
    public readonly ?AnonymizationConfig $overrides;

    /** @param list<EntitySelection|string|array<string, mixed>> $entities @param list<TableSelection|string|array<string, mixed>> $tables */
    public function __construct(
        public readonly string $name,
        public readonly string $entityManager = 'default',
        array $entities = [],
        public readonly ?string $outputDirectory = null,
        public readonly ?string $outputFile = null,
        DumpOptions|array|null $options = null,
        AnonymizationConfig|array|null $anonymization = null,
        string|array|null $format = null,
        array $tables = [],
        public readonly ?string $incrementalDefaultMode = null,
        ?string $profile = null,
        bool $plain = false,
        bool $allowPlain = false,
        AnonymizationConfig|array|null $overrides = null,
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException('A dump name cannot be empty.');
        }
        if ($outputDirectory !== null && $outputFile !== null) {
            throw new \InvalidArgumentException(sprintf('Dump "%s" cannot configure both output_directory and output_file.', $name));
        }
        if ($outputDirectory === '' || $outputFile === '') {
            throw new \InvalidArgumentException(sprintf('Dump "%s" has an empty output destination.', $name));
        }
        if ($incrementalDefaultMode !== null && !in_array($incrementalDefaultMode, ['new', 'changes', 'report'], true)) {
            throw new \InvalidArgumentException(sprintf('Dump "%s" has an unsupported incremental default mode "%s".', $name, $incrementalDefaultMode));
        }
        if (is_string($format)) {
            $format = [$format];
        }
        if ($format !== null && (!array_is_list($format) || $format === [])) {
            throw new \InvalidArgumentException(sprintf('Dump "%s" export formats must be a non-empty list of non-empty strings.', $name));
        }
        foreach ($format ?? [] as $item) {
            if (!is_string($item) || $item === '') {
                throw new \InvalidArgumentException(sprintf('Dump "%s" export formats must be a non-empty list of non-empty strings.', $name));
            }
        }
        $this->formats = $format ?? [];

        $this->entities = array_map(
            static fn (EntitySelection|string|array $entity): EntitySelection => $entity instanceof EntitySelection ? $entity : EntitySelection::fromConfig($entity),
            $entities,
        );
        $this->tables = array_map(
            static fn (TableSelection|string|array $table): TableSelection => $table instanceof TableSelection ? $table : TableSelection::fromConfig($table),
            $tables,
        );
        $this->options = $options instanceof DumpOptions ? $options : DumpOptions::fromArray($options ?? []);
        if ($this->entities === [] && $this->tables === [] && !$this->options->includeUnmappedTables && !$this->options->full) {
            throw new \InvalidArgumentException(sprintf('Dump "%s" must contain at least one entity selection, table selection, or enable include_unmapped_tables.', $name));
        }
        $this->anonymization = $anonymization instanceof AnonymizationConfig
            ? $anonymization
            : AnonymizationConfig::fromArray($anonymization ?? []);
        $this->profile = $profile;
        $this->plain = $plain || $profile === 'none';
        $this->allowPlain = $allowPlain;
        $this->overrides = $overrides instanceof AnonymizationConfig
            ? $overrides
            : ($overrides === null ? null : AnonymizationConfig::fromArray(['entities' => $overrides]));
    }

    public function withHeader(string $header): self
    {
        return new self(
            $this->name,
            $this->entityManager,
            $this->entities,
            $this->outputDirectory,
            $this->outputFile,
            $this->options->withHeader($header),
            $this->anonymization,
            $this->formats === [] ? null : $this->formats,
            $this->tables,
            $this->incrementalDefaultMode,
            $this->profile,
            $this->plain,
            $this->allowPlain,
            $this->overrides,
        );
    }

    public function withDeterministicOrder(bool $deterministicOrder): self
    {
        return new self(
            $this->name,
            $this->entityManager,
            $this->entities,
            $this->outputDirectory,
            $this->outputFile,
            $this->options->withDeterministicOrder($deterministicOrder),
            $this->anonymization,
            $this->formats === [] ? null : $this->formats,
            $this->tables,
            $this->incrementalDefaultMode,
            $this->profile,
            $this->plain,
            $this->allowPlain,
            $this->overrides,
        );
    }
}