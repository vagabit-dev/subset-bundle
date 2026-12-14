<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Selection;

final class IdFileReader
{
    /** @return list<mixed> */
    public function read(string $file): array
    {
        $this->assertReadable($file);

        return match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'json' => $this->readJson($file),
            'csv' => $this->readCsv($file),
            default => $this->readLines($file),
        };
    }

    /** @return list<mixed> */
    private function readJson(string $file): array
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Unable to read ID file "%s".', $file));
        }

        // JSON strings cannot span lines, so a line starting with "#" is always a comment.
        $contents = preg_replace('/^[ \t]*#.*$/m', '', $contents) ?? $contents;

        try {
            $ids = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException(sprintf('ID file "%s" contains invalid JSON.', $file), 0, $exception);
        }
        if (!is_array($ids) || !array_is_list($ids)) {
            throw new \RuntimeException(sprintf('JSON ID file "%s" must contain a top-level array.', $file));
        }

        return $ids;
    }

    /** @return list<mixed> */
    private function readLines(string $file): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new \RuntimeException(sprintf('Unable to read ID file "%s".', $file));
        }

        $ids = [];
        foreach ($lines as $line) {
            $id = trim($this->stripComment($line));
            if ($id === '') {
                continue;
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /** @return list<mixed> */
    private function readCsv(string $file): array
    {
        [$header, $rows] = $this->parseCsv($file);
        if ($header === []) {
            return [];
        }
        if (count($header) === 1) {
            return array_map(static fn (array $row): string => $row[$header[0]], $rows);
        }

        return $rows;
    }

    /**
     * Parses a CSV file into its trimmed header row and associative data rows.
     *
     * @return array{0: list<string>, 1: list<array<string, string>>}
     */
    private function parseCsv(string $file): array
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Unable to read ID file "%s".', $file));
        }

        try {
            $header = $this->readCsvHeader($handle, $file);
            if ($header === null) {
                return [[], []];
            }

            $rows = [];
            while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                if ($row === [null] || $row === [] || $this->isCommentRow($row)) {
                    continue;
                }
                if (count($row) !== count($header)) {
                    throw new \RuntimeException(sprintf('CSV ID file "%s" contains a row with an unexpected number of columns.', $file));
                }
                $rows[] = array_combine($header, $row);
            }

            return [$header, $rows];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Reads the header row, skipping leading blank and "#" comment rows and a UTF-8 BOM.
     *
     * @param resource $handle
     *
     * @return list<string>|null the trimmed column names, or null when the file has no header row
     */
    private function readCsvHeader($handle, string $file): ?array
    {
        do {
            $header = fgetcsv($handle, null, ',', '"', '\\');
            if ($header === false) {
                return null;
            }
            if ($header !== [null]) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? (string) $header[0];
            }
        } while ($header === [null] || $this->isCommentRow($header));
        $header = array_map(static fn (mixed $column): string => trim((string) $column), $header);
        if (in_array('', $header, true) || count(array_unique($header)) !== count($header)) {
            throw new \RuntimeException(sprintf('CSV ID file "%s" must have unique, non-empty column names.', $file));
        }

        return $header;
    }

    private function assertReadable(string $file): void
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException(sprintf('ID file "%s" does not exist or is not readable.', $file));
        }
    }

    /** Removes a "#" comment that starts the line or follows whitespace, so IDs may still contain "#". */
    private function stripComment(string $line): string
    {
        return preg_replace('/(^|\s)#.*$/', '', $line) ?? $line;
    }

    /** @param array<int, string|null> $row */
    private function isCommentRow(array $row): bool
    {
        return str_starts_with(ltrim((string) ($row[0] ?? '')), '#');
    }
}