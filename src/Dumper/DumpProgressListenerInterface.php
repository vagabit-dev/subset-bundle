<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

interface DumpProgressListenerInterface
{
    public function start(int $total): void;

    public function advance(): void;

    public function finish(): void;
}