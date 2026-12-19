<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

enum ChangeStatus: string
{
    case New = 'new';
    case Modified = 'modified';
    case Unchanged = 'unchanged';
    case Gone = 'gone';
}