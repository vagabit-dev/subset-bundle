<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

final class EntitySelection
{
    /** @param list<mixed>|null $ids @param array<string, mixed> $where @param array<string, mixed> $selectorOptions @param list<ReferencingSelection> $referencing */
    public function __construct(
        public readonly string $class,
        public readonly ?array $ids = null,
        public readonly array $where = [],
        public readonly ?int $limit = null,
        public readonly ?string $idsFile = null,
        public readonly ?string $selector = null,
        public readonly array $selectorOptions = [],
        public readonly array $referencing = [],
        public readonly string $changeDetection = 'hash',
        public readonly ?string $versionField = null,
    ) {
        if ($class === '') {
            throw new \InvalidArgumentException('An entity class name cannot be empty.');
        }
        if ($limit !== null && $limit < 1) {
            throw new \InvalidArgumentException('An entity selection limit must be greater than zero.');
        }
        if ($idsFile === '') {
            throw new \InvalidArgumentException('An IDs file path cannot be empty.');
        }
        if ($selector === '') {
            throw new \InvalidArgumentException('An ID selector cannot be empty.');
        }
        if (!in_array($changeDetection, ['hash', 'timestamp', 'both'], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown change-detection strategy "%s".', $changeDetection));
        }
        if ($versionField === '') {
            throw new \InvalidArgumentException('A version field cannot be empty.');
        }
        if ($changeDetection !== 'hash' && $versionField === null) {
            throw new \InvalidArgumentException(sprintf('The "%s" change-detection strategy requires a version field.', $changeDetection));
        }
        foreach ($referencing as $referencingSelection) {
            if (!$referencingSelection instanceof ReferencingSelection) {
                throw new \InvalidArgumentException('Referencing selections must be ReferencingSelection instances.');
            }
        }
    }

    /** @param string|array<string, mixed> $selection */
    public static function fromConfig(string|array $selection): self
    {
        if (is_string($selection)) {
            return new self($selection);
        }

        $referencing = $selection['referencing'] ?? [];
        if (is_string($referencing)) {
            $referencing = [$referencing];
        }
        $referencing = array_map(
            static fn (string|array $entry): ReferencingSelection => ReferencingSelection::fromConfig($entry),
            array_values((array) $referencing),
        );

        return new self(
            (string) ($selection['class'] ?? ''),
            isset($selection['ids']) ? (array) $selection['ids'] : null,
            (array) ($selection['where'] ?? []),
            isset($selection['limit']) ? (int) $selection['limit'] : null,
            isset($selection['ids_file']) ? (string) $selection['ids_file'] : null,
            isset($selection['selector']) ? (string) $selection['selector'] : null,
            (array) ($selection['selector_options'] ?? []),
            $referencing,
            (string) ($selection['change_detection'] ?? 'hash'),
            isset($selection['version_field']) ? (string) $selection['version_field'] : null,
        );
    }
}