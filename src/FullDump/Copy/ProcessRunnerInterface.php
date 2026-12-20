<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump\Copy;

use Symfony\Component\Console\Output\OutputInterface;

interface ProcessRunnerInterface
{
    /** @param list<string> $command @param array<string, string|null> $environment */
    public function run(array $command, array $environment, OutputInterface $output, ?string $inputFile = null): void;
}