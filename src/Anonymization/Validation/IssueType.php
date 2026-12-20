<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Validation;

enum IssueType: string
{
    case Added = '+';
    case TypeChanged = '~';
    case Removed = '-';
    case Unreviewed = '?';
    case MissingProfile = '!';
    case PendingFile = 'p';
    case UnmappedColumn = 'u';
}