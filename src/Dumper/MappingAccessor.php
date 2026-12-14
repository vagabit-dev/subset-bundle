<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

final class MappingAccessor
{
    /**
     * Performance: fields() and associations() are called for every collected row, so the maps are built once per
     * metadata instance. A WeakMap is used so that the cache never outlives the metadata objects (for example when
     * a test or a long-running worker recreates its entity manager) and never needs to be invalidated manually.
     *
     * @var \WeakMap<object, array<string, mixed>>
     */
    private \WeakMap $fieldsCache;

    /** @var \WeakMap<object, array<string, mixed>> */
    private \WeakMap $associationsCache;

    public function __construct()
    {
        $this->fieldsCache = new \WeakMap();
        $this->associationsCache = new \WeakMap();
    }

    /** @return array<string, mixed> */
    public function fields(object $metadata): array
    {
        if (isset($this->fieldsCache[$metadata])) {
            return $this->fieldsCache[$metadata];
        }

        if (method_exists($metadata, 'getFieldNames') && method_exists($metadata, 'getFieldMapping')) {
            $fields = [];
            foreach ($metadata->getFieldNames() as $field) {
                $fields[$field] = $metadata->getFieldMapping($field);
            }

            return $this->fieldsCache[$metadata] = $fields;
        }

        return $this->fieldsCache[$metadata] = (array) ($metadata->fieldMappings ?? []);
    }

    /** @return array<string, mixed> */
    public function associations(object $metadata): array
    {
        if (isset($this->associationsCache[$metadata])) {
            return $this->associationsCache[$metadata];
        }

        if (method_exists($metadata, 'getAssociationNames') && method_exists($metadata, 'getAssociationMapping')) {
            $associations = [];
            foreach ($metadata->getAssociationNames() as $field) {
                $associations[$field] = $metadata->getAssociationMapping($field);
            }

            return $this->associationsCache[$metadata] = $associations;
        }

        return $this->associationsCache[$metadata] = (array) ($metadata->associationMappings ?? []);
    }

    /** @return list<string> */
    public function identifiers(object $metadata): array
    {
        if (method_exists($metadata, 'getIdentifierFieldNames')) {
            return array_values($metadata->getIdentifierFieldNames());
        }

        return array_values((array) ($metadata->identifier ?? []));
    }

    public function value(mixed $mapping, string $key, mixed $default = null): mixed
    {
        if (is_array($mapping)) {
            return $mapping[$key] ?? $default;
        }

        return is_object($mapping) ? ($mapping->{$key} ?? $default) : $default;
    }

    public function columnName(mixed $mapping, string $field): string
    {
        return (string) $this->value($mapping, 'columnName', $field);
    }

    public function tableName(object $metadata): string
    {
        $table = method_exists($metadata, 'getTableName')
            ? (string) $metadata->getTableName()
            : (string) ($metadata->table['name'] ?? '');
        $schema = method_exists($metadata, 'getSchemaName')
            ? $metadata->getSchemaName()
            : ($metadata->table['schema'] ?? null);

        return is_string($schema) && $schema !== '' && !str_contains($table, '.') ? $schema.'.'.$table : $table;
    }

    public function className(object $metadata): string
    {
        if (method_exists($metadata, 'getName')) {
            return (string) $metadata->getName();
        }

        return (string) ($metadata->name ?? '');
    }

    public function rootEntityName(object $metadata): string
    {
        if (method_exists($metadata, 'getRootEntityName')) {
            return (string) $metadata->getRootEntityName();
        }

        return (string) ($metadata->rootEntityName ?? $this->className($metadata));
    }

    public function isOwning(mixed $association): bool
    {
        if (is_object($association) && is_callable([$association, 'isOwningSide'])) {
            return (bool) $association->isOwningSide();
        }
        if ($this->value($association, 'isOwningSide') !== null) {
            return (bool) $this->value($association, 'isOwningSide');
        }

        return $this->value($association, 'mappedBy') === null;
    }

    public function isToOne(mixed $association): bool
    {
        if (is_object($association) && is_callable([$association, 'isToOne'])) {
            return (bool) $association->isToOne();
        }

        $type = $this->value($association, 'type');
        if (is_string($type)) {
            return in_array(strtolower($type), ['manytoone', 'onetoone'], true);
        }
        if (is_int($type)) {
            return ($type & 2) === 2 || ($type & 1) === 1;
        }

        return false;
    }

    public function isManyToMany(mixed $association): bool
    {
        if (is_object($association) && is_callable([$association, 'isManyToMany'])) {
            return (bool) $association->isManyToMany();
        }

        $type = $this->value($association, 'type');
        if (is_string($type)) {
            return strtolower($type) === 'manytomany';
        }
        if (is_int($type)) {
            return ($type & 8) === 8;
        }

        return false;
    }

    /** @return list<string> */
    public function parents(object $metadata): array
    {
        if (method_exists($metadata, 'getParentClasses')) {
            return array_values($metadata->getParentClasses());
        }

        $class = $this->className($metadata);

        return $class !== '' ? array_values(class_parents($class) ?: []) : [];
    }

    public function fieldValue(object $metadata, object $entity, string $field): mixed
    {
        if (method_exists($metadata, 'getFieldValue')) {
            return $metadata->getFieldValue($entity, $field);
        }

        $property = new \ReflectionProperty($entity, $field);
        $property->setAccessible(true);

        return $property->getValue($entity);
    }

    /** @return array<string, mixed> */
    public function associationJoinColumns(mixed $association): array
    {
        $columns = $this->value($association, 'joinColumns', []);
        if ($columns !== []) {
            return (array) $columns;
        }

        $table = $this->value($association, 'joinTable');

        return (array) $this->value($table, 'joinColumns', []);
    }
}