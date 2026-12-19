<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

final class JsonFileManifestStore implements ManifestStoreInterface
{
    public function __construct(private readonly string $directory)
    {
        if (trim($directory) === '') {
            throw new \InvalidArgumentException('The manifest directory cannot be empty.');
        }
    }

    public function load(string $dump): ?Manifest
    {
        $path = $this->pathFor($dump);
        if (!file_exists($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Unable to read subset manifest "%s".', $path));
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException(sprintf('Subset manifest "%s" contains invalid JSON.', $path), 0, $exception);
        }

        if (!is_array($data)) {
            throw new \UnexpectedValueException(sprintf('Subset manifest "%s" must contain a JSON object.', $path));
        }
        if (!isset($data['format']) || !is_int($data['format'])) {
            throw new \UnexpectedValueException(sprintf('Subset manifest "%s" has no valid format version.', $path));
        }
        if ($data['format'] !== Manifest::FORMAT_VERSION) {
            throw new \UnexpectedValueException(sprintf(
                'Subset manifest "%s" uses unsupported format version %d; supported version is %d.',
                $path,
                $data['format'],
                Manifest::FORMAT_VERSION,
            ));
        }

        $manifestDump = $data['dump'] ?? null;
        $createdAt = $data['created_at'] ?? null;
        $configHash = $data['config_hash'] ?? null;
        $entriesData = $data['entries'] ?? null;
        if (!is_string($manifestDump) || $manifestDump !== $dump || !is_string($createdAt) || !is_string($configHash) || $configHash === '' || !is_array($entriesData)) {
            throw new \UnexpectedValueException(sprintf('Subset manifest "%s" has an invalid structure.', $path));
        }

        try {
            $createdAt = new \DateTimeImmutable($createdAt);
        } catch (\Throwable $exception) {
            throw new \UnexpectedValueException(sprintf('Subset manifest "%s" has an invalid created_at value.', $path), 0, $exception);
        }

        $entries = [];
        foreach ($entriesData as $key => $entryData) {
            if (!is_string($key) || $key === '' || !is_array($entryData)) {
                throw new \UnexpectedValueException(sprintf('Subset manifest "%s" contains an invalid entry.', $path));
            }
            $entity = $entryData['e'] ?? null;
            $fingerprint = $entryData['h'] ?? null;
            $version = $entryData['v'] ?? null;
            if (!is_string($entity) || $entity === '' || ($fingerprint !== null && !is_string($fingerprint)) || ($version !== null && !is_string($version))) {
                throw new \UnexpectedValueException(sprintf('Subset manifest "%s" contains an invalid entry for key "%s".', $path, $key));
            }
            $entries[$key] = new ManifestEntry($entity, $fingerprint, $version);
        }

        return new Manifest($manifestDump, $createdAt, $configHash, $entries);
    }

    public function save(Manifest $manifest): void
    {
        $path = $this->pathFor($manifest->dump);
        if (!is_dir($this->directory) && !mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(sprintf('Unable to create manifest directory "%s".', $this->directory));
        }

        $entries = [];
        foreach ($manifest->entries as $key => $entry) {
            $entries[$key] = ['e' => $entry->entity, 'h' => $entry->fingerprint, 'v' => $entry->version];
        }
        $json = json_encode([
            'format' => Manifest::FORMAT_VERSION,
            'dump' => $manifest->dump,
            'created_at' => $manifest->createdAt->format('Y-m-d\TH:i:s.uP'),
            'config_hash' => $manifest->configHash,
            'entries' => (object) $entries,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        $temporaryPath = tempnam($this->directory, '.manifest-');
        if ($temporaryPath === false) {
            throw new \RuntimeException(sprintf('Unable to create a temporary manifest file in "%s".', $this->directory));
        }

        try {
            $written = file_put_contents($temporaryPath, $json, LOCK_EX);
            if ($written !== strlen($json)) {
                throw new \RuntimeException(sprintf('Unable to write the complete subset manifest "%s".', $temporaryPath));
            }
            if (!rename($temporaryPath, $path)) {
                throw new \RuntimeException(sprintf('Unable to atomically replace subset manifest "%s".', $path));
            }
        } finally {
            if (file_exists($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }

    private function pathFor(string $dump): string
    {
        if ($dump === '' || $dump === '.' || $dump === '..' || str_contains($dump, '/') || str_contains($dump, '\\') || str_contains($dump, "\0")) {
            throw new \InvalidArgumentException(sprintf('Invalid dump name "%s" for a subset manifest.', $dump));
        }

        return rtrim($this->directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$dump.'.manifest.json';
    }
}