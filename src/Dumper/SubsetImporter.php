<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;

class SubsetImporter
{
    /** The dump is read in chunks of this size instead of being loaded into memory at once. */
    private const READ_CHUNK_SIZE = 1048576;

    /** Characters that can change the parser state outside of a quoted section. */
    private const SPECIAL_CHARACTERS = "'\"`[;-";

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly SubsetDumper $subsetDumper,
        private readonly SqlWriter $sqlWriter,
        private readonly ?SubsetProfiler $profiler = null,
    ) {
    }

    public function import(DumpConfig $dump, ?string $inputDirectory = null, bool $disableForeignKeys = true): ImportResult
    {
        return $this->profiled('import', fn (): ImportResult => $this->importDump($dump, $inputDirectory, $disableForeignKeys));
    }

    private function importDump(DumpConfig $dump, ?string $inputDirectory, bool $disableForeignKeys): ImportResult
    {
        $formats = $this->subsetDumper->resolveFormats($dump);
        if (!in_array('sql', $formats, true)) {
            throw new \InvalidArgumentException(sprintf('Cannot import dump "%s" in "%s" format; only SQL dumps can be imported.', $dump->name, implode(', ', $formats)));
        }

        $manager = $this->managerRegistry->getManager($dump->entityManager);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \RuntimeException(sprintf('Manager "%s" is not a Doctrine ORM entity manager.', $dump->entityManager));
        }

        $file = $this->subsetDumper->resolveOutputFile($dump, $inputDirectory, 'sql');
        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException(sprintf('SQL dump file "%s" does not exist or is not readable.', $file));
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Unable to read SQL dump file "%s".', $file));
        }

        try {
            $connection = $manager->getConnection();
            $platform = $connection->getDatabasePlatform();
            $tables = $this->platformName($platform) === 'sqlserver'
                ? $connection->createSchemaManager()->listTableNames()
                : [];
            $foreignKeyStatements = $disableForeignKeys
                ? $this->executableStatements($this->sqlWriter->foreignKeyToggleStatements($platform, $tables, true))
                : [];
            $restoreStatements = $disableForeignKeys
                ? $this->executableStatements($this->sqlWriter->foreignKeyToggleStatements($platform, $tables, false))
                : [];

            $statementCount = 0;
            try {
                foreach ($foreignKeyStatements as $statement) {
                    $connection->executeStatement($statement);
                }

                // In autocommit mode every INSERT is its own transaction, i.e. one disk sync per row on InnoDB or
                // PostgreSQL. Consecutive data statements are therefore wrapped in one transaction. Other statements
                // (DDL, PRAGMA, ...) end the current transaction first, because some databases commit implicitly on
                // DDL. Dumps that manage their own transaction (`transaction: true`) are executed as they are.
                $inTransaction = false;
                $wrapInTransaction = true;
                try {
                    // Statements are parsed lazily while the file is read, and executed as soon as they are complete.
                    foreach ($this->statements($handle) as $statement) {
                        if ($this->isForeignKeyToggle($statement)) {
                            continue;
                        }

                        if ($wrapInTransaction && $this->isTransactionControl($statement)) {
                            if ($inTransaction) {
                                $connection->commit();
                                $inTransaction = false;
                            }
                            $wrapInTransaction = false;
                        } elseif ($wrapInTransaction) {
                            $isDataStatement = $this->isDataStatement($statement);
                            if ($isDataStatement && !$inTransaction) {
                                $connection->beginTransaction();
                                $inTransaction = true;
                            } elseif (!$isDataStatement && $inTransaction) {
                                $connection->commit();
                                $inTransaction = false;
                            }
                        }

                        $connection->executeStatement($statement);
                        ++$statementCount;
                    }

                    if ($inTransaction) {
                        $inTransaction = false;
                        $connection->commit();
                    }
                } catch (\Throwable $exception) {
                    if ($inTransaction) {
                        try {
                            $connection->rollBack();
                        } catch (\Throwable) {
                            // Keep the original failure.
                        }
                    }

                    throw $exception;
                }
            } finally {
                foreach ($restoreStatements as $statement) {
                    $connection->executeStatement($statement);
                }
            }
        } finally {
            fclose($handle);
        }

        return new ImportResult($dump->name, $file, $statementCount);
    }

    private function profiled(string $phase, callable $operation): mixed
    {
        return $this->profiler === null ? $operation() : $this->profiler->measure($phase, $operation);
    }

    /**
     * Splits the SQL read from $handle into statements, with the same rules as before: `;` ends a statement outside
     * of '...', "...", `...` and [...] sections (a doubled closing character is an escape), and `--` comments
     * outside of these sections are replaced by a newline.
     *
     * The former parser appended the input to the statement one byte at a time and called in_array() for every
     * byte. This one jumps to the next interesting character with strcspn()/strpos() and appends whole substrings,
     * and it reads the file in chunks instead of loading it entirely. Whenever a decision needs a byte that has not
     * been read yet (the second `-` of a comment, the character after a closing quote), the buffer is refilled first.
     * The chunk size is a parameter so that tests can exercise every chunk boundary with tiny chunks.
     *
     * @param resource $handle
     * @return \Generator<int, string>
     */
    private function statements($handle, int $chunkSize = self::READ_CHUNK_SIZE): \Generator
    {
        $buffer = '';
        $offset = 0;
        $length = 0;
        $eof = false;
        $statement = '';
        $quote = null;
        $inComment = false;

        $refill = static function () use ($handle, $chunkSize, &$buffer, &$offset, &$length, &$eof): void {
            $chunk = fread($handle, max(1, $chunkSize));
            if ($chunk === false || $chunk === '') {
                $eof = true;
            }
            $buffer = substr($buffer, $offset).($chunk === false ? '' : $chunk);
            $offset = 0;
            $length = strlen($buffer);
        };

        while (true) {
            if ($offset >= $length) {
                if ($eof) {
                    break;
                }
                $refill();

                continue;
            }

            if ($inComment) {
                $newline = strpos($buffer, "\n", $offset);
                if ($newline === false) {
                    // The comment continues in the next chunk (or ends the file).
                    $offset = $length;

                    if ($eof) {
                        $statement .= "\n";
                        $inComment = false;
                    }

                    continue;
                }
                $statement .= "\n";
                $offset = $newline + 1;
                $inComment = false;

                continue;
            }

            if ($quote !== null) {
                $closing = $quote === '[' ? ']' : $quote;
                $position = strpos($buffer, $closing, $offset);
                if ($position === false) {
                    $statement .= substr($buffer, $offset);
                    $offset = $length;

                    continue;
                }
                if ($position + 1 >= $length && !$eof) {
                    // A doubled closing character may continue in the next chunk.
                    $statement .= substr($buffer, $offset, $position - $offset);
                    $offset = $position;
                    $refill();

                    continue;
                }
                $statement .= substr($buffer, $offset, $position - $offset + 1);
                if (($buffer[$position + 1] ?? null) === $closing) {
                    $statement .= $closing;
                    $offset = $position + 2;
                } else {
                    $quote = null;
                    $offset = $position + 1;
                }

                continue;
            }

            $span = strcspn($buffer, self::SPECIAL_CHARACTERS, $offset);
            if ($span > 0) {
                $statement .= substr($buffer, $offset, $span);
                $offset += $span;

                continue;
            }

            $character = $buffer[$offset];
            if ($character === '-') {
                if ($offset + 1 >= $length && !$eof) {
                    $refill();

                    continue;
                }
                if (($buffer[$offset + 1] ?? null) === '-') {
                    $inComment = true;
                    $offset += 2;
                } else {
                    $statement .= '-';
                    ++$offset;
                }

                continue;
            }

            if ($character === ';') {
                $statement = trim($statement);
                if ($statement !== '') {
                    yield $statement;
                }
                $statement = '';
                ++$offset;

                continue;
            }

            // Opening quote: ', ", ` or [.
            $quote = $character;
            $statement .= $character;
            ++$offset;
        }

        $statement = trim($statement);
        if ($statement !== '') {
            yield $statement;
        }
    }

    private function isTransactionControl(string $statement): bool
    {
        return preg_match('/\A(?:BEGIN|START\s+TRANSACTION|COMMIT|ROLLBACK|END|SET\s+TRANSACTION|SAVEPOINT|RELEASE)\b/i', $statement) === 1;
    }

    /** Statements that can safely share a transaction: plain data changes and the statements around them. */
    private function isDataStatement(string $statement): bool
    {
        return preg_match('/\A(?:INSERT|UPDATE|DELETE|REPLACE|MERGE|SELECT|SET\s+IDENTITY_INSERT)\b/i', $statement) === 1;
    }

    private function isForeignKeyToggle(string $statement): bool
    {
        return preg_match('/\ASET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]\s*\z/i', $statement) === 1
            || preg_match('/\APRAGMA\s+foreign_keys\s*=\s*(?:ON|OFF|0|1)\s*\z/i', $statement) === 1
            || preg_match('/\ASET\s+(?:SESSION\s+)?session_replication_role\s*=\s*(?:replica|origin)\s*\z/i', $statement) === 1
            || preg_match('/\ASET\s+CONSTRAINTS\s+ALL\s+(?:DEFERRED|IMMEDIATE)\s*\z/i', $statement) === 1
            || preg_match('/\AALTER\s+TABLE\b.*\b(?:NOCHECK|WITH\s+CHECK\s+CHECK)\s+CONSTRAINT\s+ALL\s*\z/is', $statement) === 1;
    }

    /** @param list<string> $statements @return list<string> */
    private function executableStatements(array $statements): array
    {
        return array_values(array_filter($statements, static fn (string $statement): bool => !str_starts_with(ltrim($statement), '--')));
    }

    private function platformName(object $platform): string
    {
        $name = strtolower((string) (method_exists($platform, 'getName') ? $platform->getName() : $platform::class));

        return str_contains($name, 'sqlserver') || str_contains($name, 'mssql') ? 'sqlserver' : $name;
    }
}