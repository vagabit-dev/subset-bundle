<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

use Vagabit\SubsetBundle\Dumper\Record;

final class CsvDumpExporter extends AbstractTableDumpExporter implements StreamingDumpExporterInterface
{
    /** @var array<string, resource> */
    private array $handles = [];

    /** @var array<string, string> */
    private array $filePaths = [];

    private string $currentFile = '';

    private string $currentTable = '';

    private ?ExportContext $currentContext = null;

    /** @var list<string> */
    private array $currentColumns = [];

    /** @var array<string, true> */
    private array $updateKeys = [];

    /** @var array<string, true> */
    private array $usedFileNames = [];

    /** @var resource|null */
    private $streamHandle = null;

    /** @var array<string, string> */
    private array $streamFilePaths = [];

    /** @var array<string, true> */
    private array $streamHeadersWritten = [];

    private ?string $streamCurrentTable = null;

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

    public function begin(ExportContext $context): void
    {
        if ($this->currentContext !== null) {
            throw new \LogicException('The CSV exporter already has an active export.');
        }
        $this->closeStreamingTable();
        $this->streamFilePaths = [];
        $this->streamHeadersWritten = [];
        $this->ensureDirectory($context->outputPath, 'Unable to create CSV dump directory "%s".');
        $this->usedFileNames = [];
        $this->updateKeys = $context->updateKeys;
        $this->currentContext = $context;
    }

    public function writeRows(TableInfo $table, iterable $rows): void
    {
        $context = $this->currentContext();
        $tableKey = $table->name;
        if ($this->streamCurrentTable !== $tableKey) {
            $this->closeStreamingTable();
            $this->streamCurrentTable = $tableKey;
            if (!isset($this->streamFilePaths[$tableKey])) {
                $fileName = $this->fileName($table->name, false);
                $this->streamFilePaths[$tableKey] = rtrim($context->outputPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$fileName;
            }
            $this->currentFile = $this->streamFilePaths[$tableKey];
            $this->currentColumns = $table->columns;
            if (!isset($this->streamHeadersWritten[$tableKey])) {
                $this->streamHandle = $this->openFile($this->currentFile, 'Unable to write CSV dump to "%s".');
                $this->writeCsvRow($table->columns, $this->streamHandle, $this->currentFile);
                $this->streamHeadersWritten[$tableKey] = true;
            } else {
                $this->streamHandle = $this->openAppendFile($this->currentFile);
            }
        }

        if ($this->streamHandle === null) {
            throw new \LogicException('The CSV streaming table was not initialized.');
        }
        foreach ($rows as $row) {
            $values = [];
            foreach ($table->columns as $column) {
                $values[] = $this->encodeValue($row[$column] ?? null, $table->isBinary($column));
            }
            $this->writeCsvRow($values, $this->streamHandle, $this->currentFile);
        }
    }

    public function finish(): void
    {
        $this->closeStreamingTable();
        if ($this->currentContext !== null) {
            $this->end($this->currentContext);
        }
        $this->streamCurrentTable = null;
        $this->streamFilePaths = [];
        $this->streamHeadersWritten = [];
    }

    protected function beginTable(TableInfo $table, ExportContext $context): void
    {
        $this->currentTable = $table->name;
        $this->currentColumns = $table->columns;
        $this->handles = [];
        $this->filePaths = [];
    }

    protected function writeRow(array $row, Record $record, TableInfo $table): void
    {
        $isUpdate = isset($this->updateKeys[$record->key]);
        $bucket = $isUpdate ? 'updates' : 'rows';
        if (!isset($this->handles[$bucket])) {
            $context = $this->currentContext();
            $fileName = $this->fileName($this->currentTable, $isUpdate);
            $this->currentFile = rtrim($context->outputPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$fileName;
            $this->handles[$bucket] = $this->openFile($this->currentFile, 'Unable to write CSV dump to "%s".');
            $this->filePaths[$bucket] = $this->currentFile;
            $this->writeCsvRow($this->currentColumns, $this->handles[$bucket], $this->currentFile);
        }

        $values = [];
        foreach ($table->columns as $column) {
            $values[] = $this->encodeValue($row[$column] ?? null, $table->isBinary($column));
        }
        $this->currentFile = $this->filePaths[$bucket];
        $this->writeCsvRow($values, $this->handles[$bucket], $this->currentFile);
    }

    protected function endTable(TableInfo $table): void
    {
        foreach ($this->handles as $handle) {
            if (is_resource($handle)) {
                $this->closeFile($handle);
            }
        }
        $this->handles = [];
        $this->filePaths = [];
        $this->currentFile = '';
        $this->currentTable = '';
        $this->currentColumns = [];
    }

    private function fileName(string $table, bool $updates): string
    {
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $table) ?? '';
        $base = trim($base, '._-');
        if ($base === '') {
            $base = 'table';
        }

        $fileSuffix = $updates ? '.updates.csv' : '.csv';
        $fileName = $base.$fileSuffix;
        $suffix = 2;
        while (isset($this->usedFileNames[strtolower($fileName)])) {
            $fileName = $base.'-'.$suffix.$fileSuffix;
            ++$suffix;
        }
        $this->usedFileNames[strtolower($fileName)] = true;

        return $fileName;
    }

    /** @param list<string> $row @param resource $handle */
    private function writeCsvRow(array $row, $handle, string $file): void
    {
        if (!is_resource($handle) || fputcsv($handle, $row, ',', '"', '') === false) {
            throw new \RuntimeException(sprintf('Unable to write CSV dump to "%s".', $file));
        }
    }

    private function currentContext(): ExportContext
    {
        if ($this->currentContext === null) {
            throw new \LogicException('The CSV exporter has no active export context.');
        }

        return $this->currentContext;
    }

    protected function end(ExportContext $context): void
    {
        $this->closeStreamingTable();
        $this->currentContext = null;
        $this->updateKeys = [];
    }

    private function closeStreamingTable(): void
    {
        if (is_resource($this->streamHandle)) {
            $this->closeFile($this->streamHandle);
        }
        $this->streamHandle = null;
        $this->streamCurrentTable = null;
    }

    /** @return resource */
    private function openAppendFile(string $file)
    {
        $handle = @fopen($file, 'ab');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw new \RuntimeException(sprintf('Unable to write CSV dump to "%s".', $file));
        }

        return $handle;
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