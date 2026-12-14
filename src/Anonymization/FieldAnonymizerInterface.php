<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization;

interface FieldAnonymizerInterface
{
    public function anonymize(mixed $value, AnonymizationContext $context): mixed;
}