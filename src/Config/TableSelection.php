<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Config;

final class TableSelection
{
    /** @param list<scalar|array<string, scalar>> $ids @param bool|list<string> $linked */
    public function __construct(
        public readonly string $table,
        public readonly array $ids = [],
        public readonly ?string $idsFile = null,
        public readonly ?string $where = null,
        public readonly ?int $limit = null,
        public readonly bool|array $linked = false,
    ) {
        if (trim($table) === '') {
            throw new \InvalidArgumentException('A table name cannot be empty.');
        }
        if (!array_is_list($ids)) {
            throw new \InvalidArgumentException('Table IDs must be a list of scalar values or primary-key maps.');
        }
        foreach ($ids as $id) {
            if (is_scalar($id)) {
                continue;
            }
            if (!is_array($id) || $id === [] || array_is_list($id)) {
                throw new \InvalidArgumentException('Table IDs must be scalar values or non-empty primary-key maps.');
            }
            foreach ($id as $column => $value) {
                if (!is_string($column) || trim($column) === '' || !is_scalar($value)) {
                    throw new \InvalidArgumentException('Table ID maps must contain non-empty column names and scalar values.');
                }
            }
        }
        if ($idsFile === '') {
            throw new \InvalidArgumentException('A table IDs file path cannot be empty.');
        }
        if ($where === '') {
            throw new \InvalidArgumentException('A table where condition cannot be empty.');
        }
        if ($limit !== null && $limit < 1) {
            throw new \InvalidArgumentException('A table selection limit must be greater than zero.');
        }
        if (is_array($linked)) {
            if (!array_is_list($linked)) {
                throw new \InvalidArgumentException('Linked table names must be a list of non-empty strings.');
            }
            foreach ($linked as $linkedTable) {
                if (!is_string($linkedTable) || trim($linkedTable) === '') {
                    throw new \InvalidArgumentException('Linked table names must be a list of non-empty strings.');
                }
            }
        }
    }

    /** @param string|array<string, mixed> $config */
    public static function fromConfig(string|array $config): self
    {
        if (is_string($config)) {
            return new self($config);
        }

        $table = $config['table'] ?? null;
        if (!is_string($table)) {
            throw new \InvalidArgumentException('A table selection must specify a table name.');
        }
        $ids = $config['ids'] ?? [];
        if (!is_array($ids)) {
            throw new \InvalidArgumentException('Table IDs must be a list of scalar values or primary-key maps.');
        }
        $idsFile = $config['ids_file'] ?? null;
        if ($idsFile !== null && !is_string($idsFile)) {
            throw new \InvalidArgumentException('A table IDs file path must be a string or null.');
        }
        $where = $config['where'] ?? null;
        if ($where !== null && !is_string($where)) {
            throw new \InvalidArgumentException('A table where condition must be a string or null.');
        }
        $limit = $config['limit'] ?? null;
        if ($limit !== null && !is_int($limit)) {
            throw new \InvalidArgumentException('A table selection limit must be an integer or null.');
        }
        $linked = $config['linked'] ?? false;
        if (is_string($linked)) {
            $linked = [$linked];
        }
        if (!is_bool($linked) && !is_array($linked)) {
            throw new \InvalidArgumentException('The linked option must be a boolean or a list of table names.');
        }

        return new self($table, $ids, $idsFile, $where, $limit, $linked);
    }

    public function isWholeTable(): bool
    {
        return $this->ids === []
            && $this->idsFile === null
            && $this->where === null
            && $this->limit === null
            && $this->linked === false;
    }
}