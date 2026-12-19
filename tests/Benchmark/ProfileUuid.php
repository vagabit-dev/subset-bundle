<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Benchmark;

final class ProfileUuid implements \Stringable
{
    public function __construct(public readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}