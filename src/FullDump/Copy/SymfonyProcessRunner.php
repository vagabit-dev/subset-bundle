<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump\Copy;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

final class SymfonyProcessRunner implements ProcessRunnerInterface
{
    public function run(array $command, array $environment, OutputInterface $output, ?string $inputFile = null): void
    {
        $process = new Process($command, env: $environment);
        $process->setTimeout(null);
        $input = null;
        if ($inputFile !== null) {
            $input = @fopen($inputFile, 'rb');
            if ($input === false) {
                throw new \RuntimeException(sprintf('Unable to read database copy file "%s".', $inputFile));
            }
            $process->setInput($input);
        }

        try {
            $process->mustRun(static function (string $type, string $buffer) use ($output): void {
                $output->write($buffer);
            });
        } catch (ProcessStartFailedException $exception) {
            throw new \RuntimeException(sprintf(
                'Unable to start database utility "%s"; check that it is installed and available on PATH.',
                $command[0] ?? 'unknown',
            ), 0, $exception);
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
        }
    }
}