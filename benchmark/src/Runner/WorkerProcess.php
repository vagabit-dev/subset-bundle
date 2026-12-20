<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Runner;

/**
 * Runs `bin/run-scenario.php` in a child PHP process and turns crashes, out-of-memory errors and timeouts into
 * result entries instead of aborting the whole run.
 *
 * @internal
 */
final class WorkerProcess
{
    public function __construct(private readonly int $timeoutSeconds, private readonly string $memoryLimit = '-1')
    {
    }

    /** @return array<string, mixed> */
    public function run(string $engine, string $scale, string $scenario, int $iterations): array
    {
        $command = [
            PHP_BINARY, '-d', 'memory_limit='.$this->memoryLimit,
            dirname(__DIR__, 2).'/bin/run-scenario.php',
            '--engine='.$engine, '--scale='.$scale, '--scenario='.$scenario, '--iterations='.$iterations,
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return ['scenario' => $scenario, 'status' => 'failed', 'error' => 'Unable to start the worker process.'];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $started = hrtime(true);
        $timedOut = false;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 1) > 0) {
                foreach ($read as $pipe) {
                    $chunk = (string) fread($pipe, 65536);
                    $pipe === $pipes[1] ? $stdout .= $chunk : $stderr .= $chunk;
                }
            }
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
            if ((hrtime(true) - $started) / 1e9 > $this->timeoutSeconds) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $elapsed = round((hrtime(true) - $started) / 1e9, 1);

        if ($timedOut) {
            return ['scenario' => $scenario, 'status' => 'timeout', 'error' => sprintf('No result after %d s.', $this->timeoutSeconds), 'elapsed_s' => $elapsed];
        }

        $lines = array_values(array_filter(explode("\n", trim($stdout)), static fn (string $line): bool => str_starts_with($line, '{')));
        $result = $lines === [] ? null : json_decode((string) end($lines), true);
        if (!is_array($result)) {
            $output = trim($stderr."\n".$stdout);

            return [
                'scenario' => $scenario,
                'status' => 'failed',
                'error' => sprintf('Worker exited with code %d: %s', $exitCode, self::tail($output)),
                'out_of_memory' => str_contains($output, 'Allowed memory size') || str_contains($output, 'Out of memory') || $exitCode === 137,
                'elapsed_s' => $elapsed,
            ];
        }

        return $result + ['elapsed_s' => $elapsed];
    }

    private static function tail(string $output): string
    {
        $lines = array_slice(array_filter(explode("\n", $output), static fn (string $line): bool => trim($line) !== ''), -3);

        return mb_strimwidth(implode(' | ', array_map('trim', $lines)), 0, 500, '…');
    }
}
