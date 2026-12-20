<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Profile;

enum FieldClassification: string
{
    case Rule = 'rule';
    case Keep = 'keep';
    case Review = 'review';
}