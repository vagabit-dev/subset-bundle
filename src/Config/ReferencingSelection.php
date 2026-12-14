<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

final class ReferencingSelection
{
    public function __construct(
        public readonly string $class,
        public readonly ?string $referenced = null,
        public readonly ?string $property = null,
        public readonly bool $followAssociation = false,
    ) {
        if ($class === '') {
            throw new \InvalidArgumentException('A referencing entity class name cannot be empty.');
        }
        if ($referenced === '') {
            throw new \InvalidArgumentException('A referenced entity path cannot be empty.');
        }
        if ($property === '') {
            throw new \InvalidArgumentException('A referencing entity property cannot be empty.');
        }
    }

    /** @param string|array<string, mixed> $selection */
    public static function fromConfig(string|array $selection): self
    {
        if (is_string($selection)) {
            return new self($selection);
        }

        return new self(
            (string) ($selection['class'] ?? ''),
            isset($selection['referenced']) ? (string) $selection['referenced'] : null,
            isset($selection['property']) ? (string) $selection['property'] : null,
            (bool) ($selection['follow_association'] ?? false),
        );
    }
}