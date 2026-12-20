<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scan;

use Vagabit\SubsetBundle\Anonymization\Profile\EntityProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;
use Vagabit\SubsetBundle\Anonymization\Profile\TableProfile;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopedEntity;

final class PendingGenerator
{
    public function __construct(private readonly YamlDumper $yamlDumper)
    {
    }

    /** @return array{added: array<string, array<string, mixed>>, removed: list<string>, changed: array<string, array<string, mixed>>} */
    public function entityChanges(ScopedEntity $scope, EntityProfile $profile): array
    {
        $changes = ['added' => [], 'removed' => [], 'changed' => []];
        $implicitKeep = array_fill_keys($scope->implicitKeep, true);
        foreach ($scope->fields as $field => $type) {
            $current = $profile->fields[$field] ?? null;
            if ($current === null) {
                $profileField = new ProfileField(
                    $field,
                    $type,
                    isset($implicitKeep[$field]) ? FieldClassification::Keep : FieldClassification::Review,
                );
                $changes['added'][$field] = $this->yamlDumper->fieldDefinition($profileField);
                continue;
            }
            if ($current->type !== $type) {
                $changes['changed'][$field] = ['from' => $current->type, 'to' => $type, 'rule' => null];
            }
        }

        foreach ($profile->fields as $field => $_profileField) {
            if (!array_key_exists($field, $scope->fields)) {
                $changes['removed'][] = $field;
            }
        }

        ksort($changes['added'], SORT_STRING);
        sort($changes['removed'], SORT_STRING);
        ksort($changes['changed'], SORT_STRING);

        return $changes;
    }

    /** @param array<string, array{type: string, notnull: bool, default: mixed}> $scopeColumns @return array{added: array<string, array<string, mixed>>, removed: list<string>, changed: array<string, array<string, mixed>>} */
    public function tableChanges(array $scopeColumns, ?TableProfile $profile): array
    {
        $profileColumns = $profile?->columns ?? [];
        $changes = ['added' => [], 'removed' => [], 'changed' => []];
        foreach ($scopeColumns as $column => $metadata) {
            $current = $this->findColumn($profileColumns, $column);
            if ($current === null) {
                $changes['added'][$column] = $this->yamlDumper->fieldDefinition(new ProfileField($column, $metadata['type'], FieldClassification::Review));
            } elseif ($current->type !== $metadata['type']) {
                $changes['changed'][$column] = ['from' => $current->type, 'to' => $metadata['type'], 'rule' => null];
            }
        }
        foreach ($profileColumns as $column => $_profileField) {
            if ($this->findColumn($scopeColumns, $column) === null) {
                $changes['removed'][] = $column;
            }
        }

        ksort($changes['added'], SORT_STRING);
        sort($changes['removed'], SORT_STRING);
        ksort($changes['changed'], SORT_STRING);

        return $changes;
    }

    private function findColumn(array $columns, string $name): mixed
    {
        foreach ($columns as $column => $value) {
            if (strcasecmp((string) $column, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}