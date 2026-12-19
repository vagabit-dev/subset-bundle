<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

final class ChangeSet implements \JsonSerializable
{
    /** @var array<string, ChangeStatus> */
    public readonly array $statuses;

    /** @var array<string, array<string, int>> */
    public readonly array $countsByEntity;

    /** @var array<string, array<string, list<string>>> */
    public readonly array $keysByEntity;

    /**
     * @param array<string, ChangeStatus> $statuses
     * @param array<string, string> $entitiesByKey
     * @param list<string> $warnings
     */
    public function __construct(array $statuses, array $entitiesByKey, public readonly array $warnings = [])
    {
        $this->statuses = $statuses;
        $countsByEntity = [];
        $keysByEntity = [];
        foreach ($statuses as $key => $status) {
            if (!$status instanceof ChangeStatus || !isset($entitiesByKey[$key])) {
                throw new \InvalidArgumentException('Every change status must have an entity label.');
            }
            $entity = $entitiesByKey[$key];
            $countsByEntity[$entity] ??= array_fill_keys(array_column(ChangeStatus::cases(), 'value'), 0);
            $keysByEntity[$entity] ??= array_fill_keys(array_column(ChangeStatus::cases(), 'value'), []);
            ++$countsByEntity[$entity][$status->value];
            $keysByEntity[$entity][$status->value][] = (string) $key;
        }

        ksort($countsByEntity, SORT_STRING);
        ksort($keysByEntity, SORT_STRING);
        $this->countsByEntity = $countsByEntity;
        $this->keysByEntity = $keysByEntity;
    }

    /** @return array<string, int> */
    public function countsForEntity(string $entity): array
    {
        return $this->countsByEntity[$entity] ?? array_fill_keys(array_column(ChangeStatus::cases(), 'value'), 0);
    }

    /** @return list<string> */
    public function keysForEntity(string $entity, ChangeStatus $status): array
    {
        return $this->keysByEntity[$entity][$status->value] ?? [];
    }

    public function hasChanges(): bool
    {
        foreach ($this->countsByEntity as $counts) {
            if ($counts[ChangeStatus::New->value] > 0 || $counts[ChangeStatus::Modified->value] > 0 || $counts[ChangeStatus::Gone->value] > 0) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $statuses = [];
        foreach ($this->statuses as $key => $status) {
            $statuses[$key] = $status->value;
        }

        return [
            'statuses' => $statuses,
            'counts_by_entity' => $this->countsByEntity,
            'keys_by_entity' => $this->keysByEntity,
            'warnings' => $this->warnings,
        ];
    }
}