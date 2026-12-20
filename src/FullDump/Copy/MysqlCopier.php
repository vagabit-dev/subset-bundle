<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump\Copy;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Output\OutputInterface;
use Vagabit\SubsetBundle\FullDump\DbalNames;

final class MysqlCopier implements DatabaseCopierInterface
{
    public function __construct(private readonly ProcessRunnerInterface $processRunner)
    {
    }

    public function supports(Connection $source, Connection $target): bool
    {
        return str_contains(DbalNames::platform($source->getDatabasePlatform()), 'mysql')
            && str_contains(DbalNames::platform($target->getDatabasePlatform()), 'mysql');
    }

    public function copy(Connection $source, Connection $target, OutputInterface $output): void
    {
        $sourceParams = $this->connectionParams($source);
        $targetParams = $this->connectionParams($target);
        $sourceDatabase = (string) ($sourceParams['dbname'] ?? '');
        $targetDatabase = (string) ($targetParams['dbname'] ?? '');
        if ($sourceDatabase === '' || $targetDatabase === '') {
            throw new \InvalidArgumentException('MySQL copy requires source and target database names.');
        }
        $this->requireEmptyTarget($target);

        $dumpFile = tempnam(sys_get_temp_dir(), 'vagabit-mysql-copy-');
        if ($dumpFile === false) {
            throw new \RuntimeException('Unable to create a temporary MySQL copy file.');
        }
        @chmod($dumpFile, 0600);

        try {
            $output->writeln('Creating a MySQL/MariaDB copy with mysqldump.');
            $this->processRunner->run(
                array_merge(
                    ['mysqldump', '--single-transaction', '--routines', '--triggers', '--events', '--hex-blob'],
                    $this->clientOptions($sourceParams),
                    ['--result-file='.$dumpFile, $sourceDatabase],
                ),
                $this->environment($sourceParams),
                $output,
            );
            $output->writeln('Loading the MySQL/MariaDB copy with mysql.');
            $this->processRunner->run(
                array_merge(
                    ['mysql', '--binary-mode'],
                    $this->clientOptions($targetParams),
                    ['--database='.$targetDatabase],
                ),
                $this->environment($targetParams),
                $output,
                $dumpFile,
            );
        } finally {
            @unlink($dumpFile);
        }
    }

    /** @return array<string, mixed> */
    private function connectionParams(Connection $connection): array
    {
        $params = $connection->getParams();

        return isset($params['primary']) && is_array($params['primary']) ? $params['primary'] : $params;
    }

    /** @param array<string, mixed> $params @return list<string> */
    private function clientOptions(array $params): array
    {
        $options = [];
        if (isset($params['host']) && (string) $params['host'] !== '') {
            $options[] = '--host='.(string) $params['host'];
        }
        if (isset($params['port'])) {
            $options[] = '--port='.(string) $params['port'];
        }
        if (isset($params['user'])) {
            $options[] = '--user='.(string) $params['user'];
        }
        if (isset($params['unix_socket'])) {
            $options[] = '--socket='.(string) $params['unix_socket'];
        }

        return $options;
    }

    /** @param array<string, mixed> $params @return array<string, string|null> */
    private function environment(array $params): array
    {
        return [
            'MYSQL_PWD' => isset($params['password']) ? (string) $params['password'] : null,
        ];
    }

    private function requireEmptyTarget(Connection $target): void
    {
        $tables = $target->createSchemaManager()->listTableNames();
        if ($tables !== []) {
            throw new \InvalidArgumentException(sprintf(
                'MySQL/MariaDB copy requires an empty target database; found tables: %s.',
                implode(', ', $tables),
            ));
        }
    }
}