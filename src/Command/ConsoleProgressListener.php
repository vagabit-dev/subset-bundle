<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Command;

use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\OutputInterface;
use Vagabit\SubsetBundle\Dumper\DumpProgressListenerInterface;

final class ConsoleProgressListener implements DumpProgressListenerInterface
{
    private ?ProgressBar $progressBar = null;

    public function __construct(private readonly OutputInterface $output)
    {
    }

    public function start(int $total): void
    {
        if ($this->output->isQuiet() || $total < 1) {
            return;
        }

        $this->progressBar = new ProgressBar($this->output, $total);
        $this->progressBar->start();
    }

    public function advance(): void
    {
        $this->progressBar?->advance();
    }

    public function finish(): void
    {
        $this->progressBar?->finish();
        $this->progressBar = null;
    }
}