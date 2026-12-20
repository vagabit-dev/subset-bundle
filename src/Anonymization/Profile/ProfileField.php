<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Profile;

use Vagabit\SubsetBundle\Anonymization\FieldRule;

final class ProfileField
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly FieldClassification $classification,
        public readonly ?FieldRule $rule = null,
        public readonly ?int $line = null,
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(string $name, array $config): self
    {
        if (array_key_exists('keep', $config)) {
            return new self($name, (string) $config['type'], FieldClassification::Keep);
        }
        if (array_key_exists('rule', $config)) {
            return new self($name, (string) $config['type'], FieldClassification::Review);
        }

        $rule = $config;
        unset($rule['type']);
        if (is_array($rule['strategy'] ?? null)) {
            $nested = $rule['strategy'];
            unset($rule['strategy']);
            $rule = array_replace($nested, $rule);
        }

        return new self($name, (string) $config['type'], FieldClassification::Rule, FieldRule::fromConfig($rule));
    }
}