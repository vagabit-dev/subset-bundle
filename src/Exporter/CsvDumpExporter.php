<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

use Vagabit\SubsetBundle\Dumper\Record;

final class CsvDumpExporter extends AbstractTableDumpExporter
{
    /** @var resource|null */
    private $handle = null;

    private string $currentFile = '';

    /** @var array<string, true> */
    private array $usedFileNames = [];

    public function __construct(private readonly string $nullValue = '')
    {
    }

    public function getFormat(): string
    {
        return 'csv';
    }

    public function getOutputPath(string $directory, string $dumpName): string
    {
        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$dumpName;
    }

    protected function validateDestination(ExportContext $context): void
    {
        if (file_exists($context->outputPath) && !is_dir($context->outputPath)) {
            throw new \RuntimeException(sprintf('CSV dump destination "%s" is not a directory.', $context->outputPath));
        }
    }

    protected function begin(ExportContext $context): void
    {
        $this->usedFileNames = [];
    }

    protected function beginTable(TableInfo $table, ExportContext $context): void
    {
        $fileName = $this->fileName($table->name);
        $this->currentFile = rtrim($context->outputPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$fileName;
        $this->handle = $this->openFile($this->currentFile, 'Unable to write CSV dump to "%s".');
        try {
            $this->writeCsvRow($table->columns);
        } catch (\Throwable $exception) {
            $this->closeFile($this->handle);
            $this->handle = null;
            throw $exception;
        }
    }

    protected function writeRow(array $row, Record $record, TableInfo $table): void
    {
        $values = [];
        foreach ($table->columns as $column) {
            $values[] = $this->encodeValue($row[$column] ?? null, $table->isBinary($column));
        }
        $this->writeCsvRow($values);
    }

    protected function endTable(TableInfo $table): void
    {
        if (is_resource($this->handle)) {
            $this->closeFile($this->handle);
        }
        $this->handle = null;
        $this->currentFile = '';
    }

    private function fileName(string $table): string
    {
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $table) ?? '';
        $base = trim($base, '._-');
        if ($base === '') {
            $base = 'table';
        }

        $fileName = $base.'.csv';
        $suffix = 2;
        while (isset($this->usedFileNames[strtolower($fileName)])) {
            $fileName = $base.'-'.$suffix.'.csv';
            ++$suffix;
        }
        $this->usedFileNames[strtolower($fileName)] = true;

        return $fileName;
    }

    /** @param list<string> $row */
    private function writeCsvRow(array $row): void
    {
        if (!is_resource($this->handle) || fputcsv($this->handle, $row, ',', '"', '') === false) {
            throw new \RuntimeException(sprintf('Unable to write CSV dump to "%s".', $this->currentFile));
        }
    }

    private function encodeValue(mixed $value, bool $binary): string
    {
        if ($value === null) {
            return $this->nullValue;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($binary && is_string($value)) {
            return bin2hex($value);
        }
        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        throw new \RuntimeException(sprintf('Cannot encode a non-scalar value in CSV dump "%s".', $this->currentFile));
    }
}