<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;

final class DumpConfigHasher
{
    public function hash(DumpConfig $dump, ?AnonymizationConfig $effectiveAnonymization = null): string
    {
        $configuration = [
            'dump' => $dump->name,
            'entity_manager' => $dump->entityManager,
            'entities' => $dump->entities,
            'tables' => $dump->tables,
            'options' => $dump->options,
            'anonymization' => $effectiveAnonymization ?? $dump->anonymization,
        ];
        $json = json_encode(
            $this->normalize($configuration),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );

        return hash('sha256', $json);
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof DumpOptions) {
            $properties = get_object_vars($value);
            unset($properties['header']);

            return ['__class' => $value::class, 'properties' => $this->normalize($properties)];
        }
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalize($item);
            }
            if (!array_is_list($normalized)) {
                ksort($normalized, SORT_STRING);
            }

            return $normalized;
        }

        if ($value instanceof \DateTimeInterface) {
            return ['__datetime' => $value->format('Y-m-d\TH:i:s.uP')];
        }
        if ($value instanceof \BackedEnum) {
            return ['__enum' => $value::class, 'value' => $this->normalize($value->value)];
        }
        if ($value instanceof \UnitEnum) {
            return ['__enum' => $value::class, 'value' => $value->name];
        }
        if ($value instanceof \JsonSerializable) {
            return ['__class' => $value::class, 'value' => $this->normalize($value->jsonSerialize())];
        }
        if (is_object($value)) {
            $properties = get_object_vars($value);
            if ($properties === [] && $value instanceof \Stringable) {
                return ['__class' => $value::class, 'value' => (string) $value];
            }

            return ['__class' => $value::class, 'properties' => $this->normalize($properties)];
        }
        if (is_float($value) && !is_finite($value)) {
            return ['__float' => is_nan($value) ? 'nan' : ($value > 0 ? 'infinity' : '-infinity')];
        }
        if (is_string($value) && preg_match('//u', $value) !== 1) {
            return ['__binary' => ['length' => strlen($value), 'sha256' => hash('sha256', $value)]];
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new \UnexpectedValueException(sprintf('Cannot hash dump configuration value of type "%s".', get_debug_type($value)));
    }
}