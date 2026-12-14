<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

interface DumpProviderInterface
{
    /** @return iterable<DumpConfig> */
    public function getDumps(): iterable;
}