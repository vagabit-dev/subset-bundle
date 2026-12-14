<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization;

final class AnonymizationConfig
{
    /** @param array<string, array<string, FieldRule|null>> $entities */
    public function __construct(
        public readonly ?string $secret = null,
        public readonly ?FieldRule $defaultRule = null,
        public readonly array $entities = [],
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function fromArray(array $config): self
    {
        $entities = [];
        foreach ((array) ($config['entities'] ?? []) as $class => $fields) {
            if (!is_array($fields)) {
                throw new \InvalidArgumentException(sprintf('Anonymization rules for "%s" must be a field map.', $class));
            }
            foreach ($fields as $field => $rule) {
                if (is_int($field)) {
                    if (!is_string($rule)) {
                        throw new \InvalidArgumentException(sprintf('Anonymization fields for "%s" must be strings.', $class));
                    }
                    $field = $rule;
                    $rule = null;
                } elseif ($rule === []) {
                    $rule = null;
                } elseif ($rule === null) {
                    $rule = FieldRule::fromConfig('null');
                }

                if ($rule !== null && !$rule instanceof FieldRule) {
                    if (!is_string($rule) && !is_array($rule)) {
                        throw new \InvalidArgumentException(sprintf('Anonymization rule for "%s::%s" must be a strategy name or rule map.', $class, $field));
                    }
                    $rule = FieldRule::fromConfig($rule);
                }
                $entities[(string) $class][(string) $field] = $rule;
            }
        }

        $default = $config['default_strategy'] ?? null;
        if ($default !== null && !$default instanceof FieldRule) {
            if (!is_string($default) && !is_array($default)) {
                throw new \InvalidArgumentException('The default anonymization strategy must be a strategy name or rule map.');
            }
            $default = FieldRule::fromConfig($default);
        }

        return new self(
            isset($config['secret']) ? (string) $config['secret'] : null,
            $default,
            $entities,
        );
    }

    public function merge(self $override): self
    {
        $entities = $this->entities;
        foreach ($override->entities as $class => $fields) {
            $entities[$class] = array_replace($entities[$class] ?? [], $fields);
        }

        return new self(
            $override->secret ?? $this->secret,
            $override->defaultRule ?? $this->defaultRule,
            $entities,
        );
    }

    /** @param list<string> $classes @return array<string, FieldRule|null> */
    public function rulesFor(array $classes): array
    {
        $rules = [];
        foreach ($classes as $class) {
            $rules = array_replace($rules, $this->entities[$class] ?? []);
        }

        return $rules;
    }
}