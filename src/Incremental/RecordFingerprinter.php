<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

final class RecordFingerprinter
{
    /** @param array<string, mixed> $row */
    public function fingerprint(array $row): string
    {
        $normalized = $this->normalize($row);
        $json = json_encode(
            $normalized,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );

        return hash('sha256', $json);
    }

    private function normalize(mixed $value): mixed
    {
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

        if (is_resource($value)) {
            return $this->normalizeResource($value);
        }

        if (is_float($value)) {
            return ['__float' => is_finite($value)
                ? json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
                : (is_nan($value) ? 'nan' : ($value > 0 ? 'infinity' : '-infinity'))];
        }

        if (is_string($value) && preg_match('//u', $value) !== 1) {
            return $this->binaryValue($value);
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

        if ($value instanceof \Stringable) {
            return ['__class' => $value::class, 'value' => (string) $value];
        }

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new \UnexpectedValueException(sprintf('Cannot fingerprint a value of type "%s".', get_debug_type($value)));
    }

    /** @param resource $resource @return array{__binary: array{length: int, sha256: string}} */
    private function normalizeResource($resource): array
    {
        $metadata = stream_get_meta_data($resource);
        $position = ftell($resource);
        if (!($metadata['seekable'] ?? false) || $position === false) {
            throw new \RuntimeException('Cannot fingerprint a non-seekable stream without consuming it.');
        }
        if (fseek($resource, 0) !== 0) {
            throw new \RuntimeException('Unable to rewind a stream while fingerprinting a record.');
        }

        try {
            $contents = stream_get_contents($resource);
            if ($contents === false) {
                throw new \RuntimeException('Unable to read a stream while fingerprinting a record.');
            }
        } finally {
            if (fseek($resource, $position) !== 0) {
                throw new \RuntimeException('Unable to restore a stream position after fingerprinting a record.');
            }
        }

        return $this->binaryValue($contents);
    }

    /** @return array{__binary: array{length: int, sha256: string}} */
    private function binaryValue(string $value): array
    {
        return ['__binary' => ['length' => strlen($value), 'sha256' => hash('sha256', $value)]];
    }
}