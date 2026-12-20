<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\FieldRule;

final class SqlUpdateGenerator
{
    /** @return array{sql: string, params: list<mixed>}|null */
    public function generate(TablePlan $table, AbstractPlatform $platform, AnonymizationConfig $config): ?array
    {
        if ($table->sqlRules === []) {
            return null;
        }

        $parameters = [];
        $set = [];
        foreach ($table->sqlRules as $column => $rule) {
            $expression = $this->expression($column, $rule, $table, $platform, $config, $parameters, false);
            $set[] = $platform->quoteIdentifier($column).' = '.$expression;
        }

        return [
            'sql' => 'UPDATE '.$this->quoteTable($table->table, $platform).' SET '.implode(', ', $set),
            'params' => $parameters,
        ];
    }

    public function renderScript(TablePlan $table, AbstractPlatform $platform, AnonymizationConfig $config): ?string
    {
        if ($table->sqlRules === []) {
            return null;
        }

        $unusedParameters = [];
        $set = [];
        foreach ($table->sqlRules as $column => $rule) {
            $expression = $this->expression($column, $rule, $table, $platform, $config, $unusedParameters, true);
            $set[] = $platform->quoteIdentifier($column).' = '.$expression;
        }

        return 'UPDATE '.$this->quoteTable($table->table, $platform).' SET '.implode(', ', $set).';';
    }

    /** @param list<mixed> $parameters */
    private function expression(
        string $targetColumn,
        FieldRule $rule,
        TablePlan $table,
        AbstractPlatform $platform,
        AnonymizationConfig $config,
        array &$parameters,
        bool $inlineParameters,
    ): string {
        return match ($rule->strategy) {
            'fixed' => $this->parameter(
                $this->convertFixedValue($rule->value, $targetColumn, $table, $platform),
                $platform,
                $parameters,
                $inlineParameters,
            ),
            'null' => 'NULL',
            'hmac' => $this->hmacExpression($targetColumn, $rule, $config, $platform, $parameters, $inlineParameters),
            'field' => $this->fieldExpression($rule, $table, $platform),
            'template' => $this->templateExpression($rule, $table, $platform),
            default => throw new \LogicException(sprintf('The "%s" strategy cannot be rendered as SQL.', $rule->strategy)),
        };
    }

    /** @param list<mixed> $parameters */
    private function hmacExpression(
        string $column,
        FieldRule $rule,
        AnonymizationConfig $config,
        AbstractPlatform $platform,
        array &$parameters,
        bool $inlineParameters,
    ): string {
        if (!str_contains(strtolower($platform->getName()), 'postgres')) {
            throw new \LogicException('SQL HMAC rendering is supported only on PostgreSQL.');
        }
        $secret = $rule->secret ?? $config->secret;
        if ($secret === null || $secret === '') {
            throw new \InvalidArgumentException('The HMAC anonymization strategy requires a non-empty secret.');
        }

        $quotedColumn = $platform->quoteIdentifier($column);
        $secretExpression = $this->parameter($secret, $platform, $parameters, $inlineParameters);
        $algorithm = $platform->quoteStringLiteral($rule->algorithm);
        $hash = 'encode(hmac('.$quotedColumn.'::text, '.$secretExpression.', '.$algorithm.'), \'hex\')';

        return $rule->length === null ? $hash : 'substr('.$hash.', 1, '.$rule->length.')';
    }

    private function fieldExpression(FieldRule $rule, TablePlan $table, AbstractPlatform $platform): string
    {
        $source = $this->fieldColumn($rule->field ?? '', $table);

        return $platform->quoteIdentifier($source);
    }

    private function templateExpression(FieldRule $rule, TablePlan $table, AbstractPlatform $platform): string
    {
        $template = $rule->template ?? '';
        preg_match_all('/\{([A-Za-z0-9_.]+)\}/', $template, $matches, PREG_OFFSET_CAPTURE);
        $parts = [];
        $offset = 0;
        foreach ($matches[0] as $index => [$placeholder, $placeholderOffset]) {
            $literal = substr($template, $offset, $placeholderOffset - $offset);
            if ($literal !== '') {
                $parts[] = $platform->quoteStringLiteral($literal);
            }
            $path = $matches[1][$index][0];
            if ($path === 'key') {
                $keyColumn = $table->primaryKey[0] ?? throw new \LogicException('A SQL template requires a single-column primary key.');
                $parts[] = 'COALESCE('.$this->castToString($platform->quoteIdentifier($keyColumn), $platform).", '')";
            } else {
                $parts[] = 'COALESCE('.$platform->quoteIdentifier($this->fieldColumn($path, $table)).", '')";
            }
            $offset = $placeholderOffset + strlen($placeholder);
        }
        $literal = substr($template, $offset);
        if ($literal !== '') {
            $parts[] = $platform->quoteStringLiteral($literal);
        }
        if ($parts === []) {
            return $platform->quoteStringLiteral($template);
        }

        return str_contains(strtolower($platform->getName()), 'mysql')
            ? 'CONCAT('.implode(', ', $parts).')'
            : '('.implode(' || ', $parts).')';
    }

    private function fieldColumn(string $field, TablePlan $table): string
    {
        foreach ($table->fieldMappings as $column => $mappedField) {
            if ($mappedField === $field) {
                return $column;
            }
        }

        throw new \LogicException(sprintf('Field "%s" is not mapped to a column in table "%s".', $field, $table->table));
    }

    private function castToString(string $expression, AbstractPlatform $platform): string
    {
        $name = strtolower($platform->getName());

        return str_contains($name, 'postgres')
            ? 'CAST('.$expression.' AS TEXT)'
            : (str_contains($name, 'mysql') ? 'CAST('.$expression.' AS CHAR)' : 'CAST('.$expression.' AS TEXT)');
    }

    private function convertFixedValue(mixed $value, string $column, TablePlan $table, AbstractPlatform $platform): mixed
    {
        $type = $table->columnTypes[strtolower($column)] ?? '';
        if ($value === null || $type === '') {
            return $value;
        }

        return Type::getType($type)->convertToDatabaseValue($value, $platform);
    }

    /** @param list<mixed> $parameters */
    private function parameter(mixed $value, AbstractPlatform $platform, array &$parameters, bool $inlineParameters): string
    {
        if ($inlineParameters) {
            if (!is_scalar($value) && $value !== null) {
                throw new \InvalidArgumentException('SQL anonymization values must be scalar or null.');
            }

            return $value === null ? 'NULL' : $platform->quoteStringLiteral((string) $value);
        }

        $parameters[] = $value;

        return '?';
    }

    private function quoteTable(string $table, AbstractPlatform $platform): string
    {
        return implode('.', array_map($platform->quoteIdentifier(...), explode('.', $table)));
    }
}