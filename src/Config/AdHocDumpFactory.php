<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;

final class AdHocDumpFactory
{
    private readonly DumpOptions $globalOptions;
    private readonly AnonymizationConfig $globalAnonymization;

    /** @param array<string, mixed> $globalOptions @param array<string, mixed> $globalAnonymization */
    public function __construct(
        array $globalOptions = [],
        array $globalAnonymization = [],
        private readonly ?string $globalOutputDirectory = null,
        private readonly string|array $defaultFormat = 'sql',
    ) {
        $this->globalOptions = DumpOptions::fromArray($globalOptions);
        $this->globalAnonymization = AnonymizationConfig::fromArray($globalAnonymization);
    }

    /** @param list<string|array<string, string>> $ids */
    public function create(string $class, array $ids, ?DumpConfig $base = null): DumpConfig
    {
        $selection = new EntitySelection($class, ids: $ids);
        if ($base === null) {
            return new DumpConfig(
                'adhoc',
                entities: [$selection],
                outputDirectory: $this->globalOutputDirectory,
                options: $this->globalOptions,
                anonymization: $this->globalAnonymization,
                format: $this->defaultFormat,
            );
        }

        return new DumpConfig(
            $base->name,
            $base->entityManager,
            [$selection],
            $base->outputDirectory,
            $base->outputFile,
            $base->options,
            $base->anonymization,
            $base->formats === [] ? null : $base->formats,
            $base->tables,
            $base->incrementalDefaultMode,
            $base->profile,
            $base->plain,
            $base->allowPlain,
            $base->overrides,
        );
    }

    /** @param list<string>|null $exclude */
    public function applyOverrides(
        DumpConfig $dump,
        ?bool $enabled,
        ?int $depth,
        bool $depthSet,
        ?array $exclude,
    ): DumpConfig {
        return new DumpConfig(
            $dump->name,
            $dump->entityManager,
            $dump->entities,
            $dump->outputDirectory,
            $dump->outputFile,
            $dump->options->withAutodiscovery($enabled, $depth, $depthSet, $exclude),
            $dump->anonymization,
            $dump->formats === [] ? null : $dump->formats,
            $dump->tables,
            $dump->incrementalDefaultMode,
            $dump->profile,
            $dump->plain,
            $dump->allowPlain,
            $dump->overrides,
        );
    }
}