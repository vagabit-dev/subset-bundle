<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scan;

use Symfony\Component\Yaml\Yaml;
use Vagabit\SubsetBundle\Anonymization\FieldRule;
use Vagabit\SubsetBundle\Anonymization\Profile\FieldClassification;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileField;

final class YamlDumper
{
    /** @param array<string, ProfileField> $fields */
    public function entityFile(string $class, array $fields): string
    {
        ksort($fields, SORT_STRING);
        $definitions = [];
        foreach ($fields as $name => $field) {
            $definitions[$name] = $this->fieldDefinition($field);
        }

        return $this->dump(['entity' => $class, 'fields' => $definitions]);
    }

    /** @param array{added?: array<string, array<string, mixed>>, removed?: list<string>, changed?: array<string, array<string, mixed>>} $changes */
    public function pendingEntityFile(string $class, array $changes): string
    {
        $data = ['entity' => $class];
        foreach (['added', 'removed', 'changed'] as $key) {
            if (($changes[$key] ?? []) !== []) {
                $data[$key] = $changes[$key];
            }
        }

        return $this->dump($data);
    }

    /** @param array<string, array<string, ProfileField>> $tables */
    public function tableFile(array $tables): string
    {
        ksort($tables, SORT_STRING);
        $definitions = [];
        foreach ($tables as $table => $columns) {
            ksort($columns, SORT_STRING);
            foreach ($columns as $column => $field) {
                $definitions[$table][$column] = $this->fieldDefinition($field);
            }
        }

        return $this->dump(['tables' => $definitions]);
    }

    /** @param array<string, array<string, mixed>> $changes */
    public function pendingTableFile(array $changes): string
    {
        return $this->dump(['tables' => $changes]);
    }

    /** @param array<string, array<string, array<string, mixed>>> $profiles @param array<string, mixed> $otherConfig */
    public function configFile(array $profiles, array $otherConfig = []): string
    {
        ksort($profiles, SORT_STRING);
        foreach ($profiles as &$profile) {
            foreach (['entities', 'tables'] as $key) {
                if (!isset($profile[$key]) || !is_array($profile[$key])) {
                    continue;
                }
                ksort($profile[$key], SORT_STRING);
                if ($key === 'entities') {
                    foreach ($profile[$key] as &$fields) {
                        if (is_array($fields)) {
                            ksort($fields, SORT_STRING);
                        }
                    }
                    unset($fields);
                } else {
                    foreach ($profile[$key] as &$columns) {
                        if (is_array($columns)) {
                            ksort($columns, SORT_STRING);
                        }
                    }
                    unset($columns);
                }
            }
        }
        unset($profile);

        $otherConfig['anonymization_profiles'] = $profiles;
        ksort($otherConfig, SORT_STRING);

        return $this->dump(['vagabit_subset' => $otherConfig]);
    }

    /** @return array<string, mixed> */
    public function fieldDefinition(ProfileField $field): array
    {
        $definition = ['type' => $field->type];
        if ($field->classification === FieldClassification::Keep) {
            $definition['keep'] = true;
        } elseif ($field->classification === FieldClassification::Review) {
            $definition['rule'] = null;
        } elseif ($field->rule !== null) {
            $definition += $this->ruleDefinition($field->rule);
        }

        return $definition;
    }

    /** @return array<string, mixed> */
    public function ruleDefinition(FieldRule $rule): array
    {
        $definition = ['strategy' => $rule->strategy];
        if ($rule->strategy === 'fixed') {
            $definition['value'] = $rule->value;
        } elseif ($rule->strategy === 'field') {
            $definition['field'] = $rule->field;
        } elseif ($rule->strategy === 'template') {
            $definition['template'] = $rule->template;
        } elseif ($rule->strategy === 'hmac') {
            if ($rule->secret !== null) {
                $definition['secret'] = $rule->secret;
            }
            $definition['algorithm'] = $rule->algorithm;
            if ($rule->length !== null) {
                $definition['length'] = $rule->length;
            }
        } elseif ($rule->strategy === 'custom') {
            $definition['anonymizer'] = $rule->anonymizer;
            if ($rule->options !== []) {
                $definition['options'] = $this->sortRecursive($rule->options);
            }
        }

        return $definition;
    }

    /** @param array<string, mixed> $data */
    private function dump(array $data): string
    {
        $yaml = Yaml::dump($data, 3, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        $yaml = preg_replace('/(:\s+)null(?=\s*(?:\n|$))/', '$1~', $yaml) ?? $yaml;

        return rtrim($yaml, "\n")."\n";
    }

    private function sortRecursive(array $values): array
    {
        if (!array_is_list($values)) {
            ksort($values, SORT_STRING);
        }
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->sortRecursive($value);
            }
        }

        return $values;
    }
}