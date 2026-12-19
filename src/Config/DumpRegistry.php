<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

final class DumpRegistry
{
    /** @var array<string, DumpConfig> */
    private array $dumps = [];

    /** @param array<string, DumpConfig|array<string, mixed>> $dumps @param iterable<DumpProviderInterface> $providers */
    public function __construct(array $dumps = [], iterable $providers = [])
    {
        foreach ($dumps as $name => $dump) {
            if ($dump instanceof DumpConfig) {
                $this->add($dump);
                continue;
            }

            $this->add(new DumpConfig(
                (string) $name,
                (string) ($dump['entity_manager'] ?? 'default'),
                $dump['entities'] ?? [],
                $dump['output_directory'] ?? $dump['output_dir'] ?? null,
                $dump['output_file'] ?? null,
                $dump['options'] ?? null,
                $dump['anonymization'] ?? null,
                $dump['format'] ?? null,
                $dump['tables'] ?? [],
                $dump['incremental_default_mode'] ?? null,
            ));
        }

        foreach ($providers as $provider) {
            foreach ($provider->getDumps() as $dump) {
                $this->add($dump);
            }
        }
    }

    public function add(DumpConfig $dump): void
    {
        if (isset($this->dumps[$dump->name])) {
            throw new \InvalidArgumentException(sprintf('A subset named "%s" is already registered.', $dump->name));
        }

        $this->dumps[$dump->name] = $dump;
    }

    /** @return array<string, DumpConfig> */
    public function all(): array
    {
        return $this->dumps;
    }

    public function get(string $name): DumpConfig
    {
        return $this->dumps[$name] ?? throw new \InvalidArgumentException(sprintf('Unknown subset dump "%s".', $name));
    }
}