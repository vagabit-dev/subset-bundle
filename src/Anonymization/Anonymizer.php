<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization;

use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;

final class Anonymizer
{
    /**
     * Performance: the rules that apply to a class only depend on the configuration and on the class, not on the
     * row, so they are resolved (and validated) once per configuration and class instead of once per row. The
     * WeakMap drops the cache together with the configuration object.
     *
     * @var \WeakMap<AnonymizationConfig, array<string, array<string, array{rule: FieldRule, mapping: mixed, column: string}>>>
     */
    private \WeakMap $resolvedRules;

    public function __construct(
        private readonly MappingAccessor $mappingAccessor,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ContainerInterface $customAnonymizers = null,
    ) {
        $this->resolvedRules = new \WeakMap();
    }

    /** @param array<string, mixed> $identifier @param array<string, mixed> $columns @return array<string, mixed> */
    public function anonymize(
        EntityManagerInterface $entityManager,
        object $metadata,
        object $entity,
        array $identifier,
        object $tableMetadata,
        array $columns,
        AnonymizationConfig $config,
    ): array {
        $rules = $this->rulesFor($metadata, $config);
        if ($rules === []) {
            return $columns;
        }

        $className = $this->mappingAccessor->className($metadata);
        $platform = $entityManager->getConnection()->getDatabasePlatform();
        // Lowercase column index built once per row: O(columns + rules) instead of O(columns × rules) scans.
        $columnsByLowerName = $this->columnsByLowerName($columns);

        foreach ($rules as $field => ['rule' => $rule, 'mapping' => $fieldMapping, 'column' => $columnName]) {
            $column = $columnsByLowerName[strtolower($columnName)] ?? null;
            if ($column === null) {
                // Joined inheritance stores a mapped field in only one table of the hierarchy.
                continue;
            }

            $originalValue = $columns[$column];
            $value = match ($rule->strategy) {
                'fixed' => $rule->value,
                'field' => $this->resolveFieldPath($entityManager, $entity, (string) $rule->field)[0],
                'template' => $this->renderTemplate($entityManager, $entity, $identifier, $rule->template ?? '', $metadata),
                'null' => null,
                'hmac' => $this->hashValue($originalValue, $rule, $config),
                'custom' => $this->getCustomAnonymizer((string) $rule->anonymizer)->anonymize(
                    $this->mappingAccessor->fieldValue($metadata, $entity, $field),
                    new AnonymizationContext(
                        $entityManager,
                        $entity,
                        $className,
                        (string) $field,
                        $identifier,
                        $originalValue,
                        $rule->options,
                    ),
                ),
            };

            $columns[$column] = $rule->strategy === 'null'
                ? null
                : $this->toDatabaseValue($value, $fieldMapping, $entityManager, $platform);
            // The context array is only built when a logger is injected.
            $this->logger?->debug('Anonymized subset dump field.', [
                'entity_class' => $className,
                'field' => $field,
                'strategy' => $rule->strategy,
                'table' => $this->mappingAccessor->tableName($tableMetadata),
            ]);
        }

        return $columns;
    }

    /** @param array<string, mixed> $columns @param array<string, FieldRule> $rules @return array<string, mixed> */
    public function anonymizeColumns(string $table, array $columns, array $rules, AnonymizationConfig $config): array
    {
        if ($rules === []) {
            return $columns;
        }

        $columnsByLowerName = $this->columnsByLowerName($columns);
        foreach ($rules as $columnName => $rule) {
            $column = $columnsByLowerName[strtolower($columnName)] ?? null;
            if ($column === null) {
                continue;
            }

            $originalValue = $columns[$column];
            $columns[$column] = match ($rule->strategy) {
                'fixed' => $rule->value,
                'null' => null,
                'hmac' => $this->hashValue($originalValue, $rule, $config),
                default => throw new \InvalidArgumentException(sprintf(
                    'Table column anonymization for "%s.%s" supports only fixed, null, and hmac strategies.',
                    $table,
                    $columnName,
                )),
            };
            $this->logger?->debug('Anonymized unmapped database column.', [
                'table' => $table,
                'column' => $column,
                'strategy' => $rule->strategy,
            ]);
        }

        return $columns;
    }

    /**
     * Resolves and validates the effective rules of a class once per configuration (see $resolvedRules). Rules
     * without a strategy and without a default are dropped here, so the per-row loop only sees applicable rules.
     * Invalid configurations are not cached and keep throwing on every call, as before.
     *
     * @return array<string, array{rule: FieldRule, mapping: mixed, column: string}>
     */
    private function rulesFor(object $metadata, AnonymizationConfig $config): array
    {
        $className = $this->mappingAccessor->className($metadata);
        if (isset($this->resolvedRules[$config][$className])) {
            return $this->resolvedRules[$config][$className];
        }

        $classes = array_reverse($this->mappingAccessor->parents($metadata));
        $classes[] = $className;
        $fields = $this->mappingAccessor->fields($metadata);
        $identifiers = array_fill_keys($this->mappingAccessor->identifiers($metadata), true);
        $suppressedFields = $config->suppressedFieldsFor($classes);

        $resolved = [];
        foreach ($config->rulesFor($classes) as $field => $rule) {
            if ($suppressedFields[$field] ?? false) {
                continue;
            }
            if (!array_key_exists($field, $fields)) {
                throw new \InvalidArgumentException(sprintf('Cannot anonymize unknown field "%s::%s".', $className, $field));
            }
            if (isset($identifiers[$field])) {
                throw new \InvalidArgumentException(sprintf('Identifier field "%s::%s" cannot be anonymized.', $className, $field));
            }

            $rule ??= $config->defaultRule;
            if ($rule === null) {
                continue;
            }

            $resolved[$field] = [
                'rule' => $rule,
                'mapping' => $fields[$field],
                'column' => $this->mappingAccessor->columnName($fields[$field], (string) $field),
            ];
        }

        $cache = $this->resolvedRules[$config] ?? [];
        $cache[$className] = $resolved;
        $this->resolvedRules[$config] = $cache;

        return $resolved;
    }

    /** @return array{mixed, mixed} */
    private function resolveFieldPath(EntityManagerInterface $entityManager, object $entity, string $path): array
    {
        $parts = explode('.', $path);
        if ($path === '' || in_array('', $parts, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid anonymization field path "%s".', $path));
        }

        foreach ($parts as $index => $part) {
            $metadata = $this->metadataForEntity($entityManager, $entity);
            $associations = $this->mappingAccessor->associations($metadata);
            if (isset($associations[$part])) {
                if ($index === array_key_last($parts)) {
                    throw new \InvalidArgumentException(sprintf('Anonymization field path "%s" must end in a scalar field.', $path));
                }
                if (!$this->mappingAccessor->isToOne($associations[$part])) {
                    throw new \InvalidArgumentException(sprintf('Anonymization field path "%s" traverses a non-to-one association.', $path));
                }

                $this->initialize($entityManager, $entity);
                $entity = $this->mappingAccessor->fieldValue($metadata, $entity, $part);
                if ($entity === null) {
                    return [null, null];
                }
                if (!is_object($entity)) {
                    throw new \InvalidArgumentException(sprintf('Anonymization field path "%s" did not resolve to an entity.', $path));
                }
                continue;
            }

            $fields = $this->mappingAccessor->fields($metadata);
            if (!array_key_exists($part, $fields) || $index !== array_key_last($parts)) {
                throw new \InvalidArgumentException(sprintf('Unknown scalar field in anonymization path "%s".', $path));
            }

            $this->initialize($entityManager, $entity);

            return [$this->mappingAccessor->fieldValue($metadata, $entity, $part), $fields[$part]];
        }

        throw new \InvalidArgumentException(sprintf('Unable to resolve anonymization field path "%s".', $path));
    }

    /** @param array<string, mixed> $identifier */
    private function renderTemplate(
        EntityManagerInterface $entityManager,
        object $entity,
        array $identifier,
        string $template,
        object $metadata,
    ): string {
        return preg_replace_callback('/\{([A-Za-z0-9_.]+)\}/', function (array $matches) use ($entityManager, $entity, $identifier, $metadata): string {
            $path = $matches[1];
            if ($path === 'key') {
                return $this->identifierKey($entityManager, $identifier, $metadata);
            }

            [$value, $mapping] = $this->resolveFieldPath($entityManager, $entity, $path);

            return $this->stringValue($this->toDatabaseValue($value, $mapping, $entityManager, $entityManager->getConnection()->getDatabasePlatform()));
        }, $template) ?? $template;
    }

    /** @param array<string, mixed> $identifier */
    private function identifierKey(EntityManagerInterface $entityManager, array $identifier, object $metadata): string
    {
        if (count($identifier) === 1) {
            $field = (string) array_key_first($identifier);
            $mapping = $this->mappingAccessor->fields($metadata)[$field] ?? null;

            return $this->stringValue($this->toDatabaseValue($identifier[$field], $mapping, $entityManager, $entityManager->getConnection()->getDatabasePlatform()));
        }

        ksort($identifier);
        $values = [];
        $fields = $this->mappingAccessor->fields($metadata);
        foreach ($identifier as $field => $value) {
            $values[$field] = $this->toDatabaseValue($value, $fields[$field] ?? null, $entityManager, $entityManager->getConnection()->getDatabasePlatform());
        }

        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function hashValue(mixed $value, FieldRule $rule, AnonymizationConfig $config): ?string
    {
        if ($value === null) {
            return null;
        }
        $secret = $rule->secret ?? $config->secret;
        if ($secret === null || $secret === '') {
            throw new \InvalidArgumentException('The HMAC anonymization strategy requires a non-empty secret.');
        }
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            throw new \InvalidArgumentException('HMAC anonymization requires a scalar database value.');
        }

        $hash = hash_hmac($rule->algorithm, (string) $value, $secret);

        return $rule->length === null ? $hash : substr($hash, 0, $rule->length);
    }

    private function getCustomAnonymizer(string $anonymizer): FieldAnonymizerInterface
    {
        if ($this->customAnonymizers !== null && $this->customAnonymizers->has($anonymizer)) {
            $service = $this->customAnonymizers->get($anonymizer);
            if ($service instanceof FieldAnonymizerInterface) {
                return $service;
            }

            throw new \InvalidArgumentException(sprintf('Custom anonymizer service "%s" must implement %s.', $anonymizer, FieldAnonymizerInterface::class));
        }

        if (class_exists($anonymizer) && is_subclass_of($anonymizer, FieldAnonymizerInterface::class)) {
            return new $anonymizer();
        }

        throw new \InvalidArgumentException(sprintf('Custom anonymizer "%s" is neither a registered anonymizer service nor an instantiable %s class.', $anonymizer, FieldAnonymizerInterface::class));
    }

    private function toDatabaseValue(mixed $value, mixed $mapping, EntityManagerInterface $entityManager, object $platform): mixed
    {
        $typeName = $this->mappingAccessor->value($mapping, 'type');
        if (!is_string($typeName) || $typeName === '') {
            return $value;
        }

        return Type::getType($typeName)->convertToDatabaseValue($value, $platform);
    }

    private function metadataForEntity(EntityManagerInterface $entityManager, object $entity): object
    {
        $class = $entity::class;
        $metadataFactory = $entityManager->getMetadataFactory();
        while ($metadataFactory->isTransient($class)) {
            $parent = get_parent_class($class);
            if ($parent === false) {
                throw new \InvalidArgumentException(sprintf('No mapped entity metadata was found for "%s".', $entity::class));
            }
            $class = $parent;
        }

        return $entityManager->getClassMetadata($class);
    }

    private function initialize(EntityManagerInterface $entityManager, object $entity): void
    {
        if (method_exists($entityManager, 'initializeObject')) {
            $entityManager->initializeObject($entity);
        } elseif (method_exists($entity, '__load')) {
            $entity->__load();
        }
    }

    /**
     * Maps lowercase column names to the actual names. The first match wins, like the former linear strcasecmp scan.
     *
     * @param array<string, mixed> $columns
     * @return array<string, string>
     */
    private function columnsByLowerName(array $columns): array
    {
        $byLowerName = [];
        foreach (array_keys($columns) as $column) {
            $byLowerName[strtolower((string) $column)] ??= (string) $column;
        }

        return $byLowerName;
    }

    private function stringValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_resource($value)) {
            return (string) stream_get_contents($value);
        }
        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }
        if (is_array($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        throw new \InvalidArgumentException('Anonymization template values must be scalar or stringable.');
    }
}