<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Validation;

final class ProfileValidationException extends \RuntimeException
{
    public function __construct(public readonly ValidationReport $report, string $message)
    {
        parent::__construct($message);
    }
}