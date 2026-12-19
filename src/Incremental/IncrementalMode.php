<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

enum IncrementalMode: string
{
    case New = 'new';
    case Changes = 'changes';
    case Report = 'report';
}