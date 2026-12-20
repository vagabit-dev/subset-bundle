<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump\Copy;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Output\OutputInterface;
use Vagabit\SubsetBundle\FullDump\DbalNames;

final class SqliteCopier implements DatabaseCopierInterface
{
    public function supports(Connection $source, Connection $target): bool
    {
        return str_contains(DbalNames::platform($source->getDatabasePlatform()), 'sqlite')
            && str_contains(DbalNames::platform($target->getDatabasePlatform()), 'sqlite');
    }

    public function copy(Connection $source, Connection $target, OutputInterface $output): void
    {
        $targetPath = $this->path($target);
        if ($targetPath === '' || $targetPath === ':memory:' || str_starts_with($targetPath, 'file::memory:')) {
            throw new \InvalidArgumentException('SQLite copy requires a file-backed target database.');
        }
        if ($source->isTransactionActive()) {
            throw new \RuntimeException('SQLite copy cannot run while the source connection has an active transaction.');
        }
        $directory = dirname($targetPath);
        if (!is_dir($directory)) {
            throw new \RuntimeException(sprintf('SQLite target directory "%s" does not exist.', $directory));
        }

        $temporaryPath = $targetPath.'.vagabit-copy-'.bin2hex(random_bytes(8));
        $target->close();
        foreach (['-wal', '-shm', '-journal'] as $sidecarSuffix) {
            if (is_file($targetPath.$sidecarSuffix)) {
                throw new \RuntimeException(sprintf(
                    'SQLite target "%s" has active journal files; close other connections and retry the copy.',
                    $targetPath,
                ));
            }
        }
        try {
            $output->writeln('Creating a SQLite copy with VACUUM INTO.');
            $source->executeStatement('VACUUM INTO '.$source->getDatabasePlatform()->quoteStringLiteral($temporaryPath));
            if (!@chmod($temporaryPath, 0600)) {
                throw new \RuntimeException(sprintf('Unable to restrict permissions on temporary SQLite copy "%s".', $temporaryPath));
            }
            if (!@rename($temporaryPath, $targetPath)) {
                throw new \RuntimeException(sprintf('Unable to move the SQLite copy into "%s".', $targetPath));
            }
        } finally {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }

    private function path(Connection $connection): string
    {
        $params = $connection->getParams();
        if (isset($params['primary']) && is_array($params['primary'])) {
            $params = $params['primary'];
        }

        return (string) ($params['path'] ?? $params['dbname'] ?? '');
    }
}