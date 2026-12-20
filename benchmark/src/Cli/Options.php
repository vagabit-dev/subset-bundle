<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Cli;

/**
 * Strict `--name=value` / `--flag` parser for the benchmark scripts. Unknown options are usage errors.
 *
 * @internal
 */
final class Options
{
    /** @param array<string, string|bool> $values */
    private function __construct(private readonly array $values)
    {
    }

    /**
     * @param list<string> $argv
     * @param list<string> $valueOptions options that require a value
     * @param list<string> $flags        options without a value
     */
    public static function parse(array $argv, array $valueOptions, array $flags = []): self
    {
        $values = [];
        foreach (array_slice($argv, 1) as $argument) {
            if (!str_starts_with($argument, '--')) {
                throw new \InvalidArgumentException(sprintf('Unexpected argument "%s".', $argument));
            }
            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);
            if (in_array($name, $flags, true) && $value === null) {
                $values[$name] = true;
            } elseif (in_array($name, $valueOptions, true) && $value !== null && $value !== '') {
                $values[$name] = $value;
            } else {
                throw new \InvalidArgumentException(sprintf('Unknown or malformed option "%s".', $argument));
            }
        }

        return new self($values);
    }

    public function get(string $name, ?string $default = null): ?string
    {
        $value = $this->values[$name] ?? $default;

        return is_string($value) ? $value : $default;
    }

    public function flag(string $name): bool
    {
        return ($this->values[$name] ?? false) === true;
    }

    /** Runs a script body and turns usage errors into exit code 2. */
    public static function run(string $usage, callable $main): never
    {
        try {
            exit((int) $main());
        } catch (\InvalidArgumentException $exception) {
            fwrite(STDERR, $exception->getMessage()."\n".$usage."\n");
            exit(2);
        }
    }
}
