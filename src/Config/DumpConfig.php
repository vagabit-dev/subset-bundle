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

    /** @param list<EntitySelection|string|array<string, mixed>> $entities */
    public function __construct(
        public readonly string $name,
        public readonly string $entityManager = 'default',
        array $entities = [],
        public readonly ?string $outputDirectory = null,
        public readonly ?string $outputFile = null,
        DumpOptions|array|null $options = null,
        AnonymizationConfig|array|null $anonymization = null,
        string|array|null $format = null,
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException('A dump name cannot be empty.');
        }
        if ($entities === []) {
            throw new \InvalidArgumentException(sprintf('Dump "%s" must contain at least one entity selection.', $name));
        }
        if ($outputDirectory !== null && $outputFile !== null) {
            throw new \InvalidArgumentException(sprintf('Dump "%s" cannot configure both output_directory and output_file.', $name));
        }
        if ($outputDirectory === '' || $outputFile === '') {
            throw new \InvalidArgumentException(sprintf('Dump "%s" has an empty output destination.', $name));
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
        $this->options = $options instanceof DumpOptions ? $options : DumpOptions::fromArray($options ?? []);
        $this->anonymization = $anonymization instanceof AnonymizationConfig
            ? $anonymization
            : AnonymizationConfig::fromArray($anonymization ?? []);
    }
}