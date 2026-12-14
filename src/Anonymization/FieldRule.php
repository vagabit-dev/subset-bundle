<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization;

final class FieldRule
{
    private const STRATEGIES = ['fixed', 'field', 'template', 'null', 'hmac', 'custom'];

    public function __construct(
        public readonly string $strategy,
        public readonly ?string $value = null,
        public readonly ?string $field = null,
        public readonly ?string $template = null,
        public readonly ?string $secret = null,
        public readonly string $algorithm = 'sha256',
        public readonly ?int $length = null,
        public readonly ?string $anonymizer = null,
        public readonly array $options = [],
    ) {
        if (!in_array($strategy, self::STRATEGIES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown anonymization strategy "%s".', $strategy));
        }
        if ($strategy === 'fixed' && $value === null) {
            throw new \InvalidArgumentException('The fixed anonymization strategy requires a value.');
        }
        if ($strategy === 'field' && ($field === null || $field === '')) {
            throw new \InvalidArgumentException('The field anonymization strategy requires a source field path.');
        }
        if ($strategy === 'template' && $template === null) {
            throw new \InvalidArgumentException('The template anonymization strategy requires a template.');
        }
        if ($strategy === 'hmac' && !in_array($algorithm, hash_hmac_algos(), true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported HMAC algorithm "%s".', $algorithm));
        }
        if ($strategy === 'custom' && ($anonymizer === null || $anonymizer === '')) {
            throw new \InvalidArgumentException('The custom anonymization strategy requires an anonymizer service or class.');
        }
        if ($length !== null && $length < 1) {
            throw new \InvalidArgumentException('The HMAC output length must be greater than zero.');
        }
    }

    /** @param string|array<string, mixed> $config */
    public static function fromConfig(string|array $config): self
    {
        $rule = is_string($config) ? ['strategy' => $config] : $config;
        $strategy = (string) ($rule['strategy'] ?? (isset($rule['anonymizer']) ? 'custom' : ''));

        return new self(
            $strategy,
            isset($rule['value']) && is_scalar($rule['value']) ? (string) $rule['value'] : null,
            isset($rule['field']) ? (string) $rule['field'] : null,
            isset($rule['template']) ? (string) $rule['template'] : null,
            isset($rule['secret']) ? (string) $rule['secret'] : null,
            (string) ($rule['algorithm'] ?? 'sha256'),
            isset($rule['length']) ? (int) $rule['length'] : null,
            isset($rule['anonymizer']) ? (string) $rule['anonymizer'] : null,
            (array) ($rule['options'] ?? []),
        );
    }
}