<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump\Copy;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Output\OutputInterface;
use Vagabit\SubsetBundle\FullDump\DbalNames;

final class PostgresCopier implements DatabaseCopierInterface
{
    public function __construct(private readonly ProcessRunnerInterface $processRunner)
    {
    }

    public function supports(Connection $source, Connection $target): bool
    {
        return str_contains(DbalNames::platform($source->getDatabasePlatform()), 'postgres')
            && str_contains(DbalNames::platform($target->getDatabasePlatform()), 'postgres');
    }

    public function copy(Connection $source, Connection $target, OutputInterface $output): void
    {
        $sourceParams = $this->connectionParams($source);
        $targetParams = $this->connectionParams($target);
        if (empty($sourceParams['dbname']) || empty($targetParams['dbname'])) {
            throw new \InvalidArgumentException('PostgreSQL copy requires source and target database names.');
        }
        $this->requireEmptyTarget($target);
        $dumpFile = tempnam(sys_get_temp_dir(), 'vagabit-pg-copy-');
        if ($dumpFile === false) {
            throw new \RuntimeException('Unable to create a temporary PostgreSQL copy file.');
        }
        @chmod($dumpFile, 0600);

        try {
            $output->writeln('Creating a PostgreSQL copy with pg_dump.');
            $this->processRunner->run(
                ['pg_dump', '--format=custom', '--no-owner', '--no-acl', '--file='.$dumpFile],
                $this->environment($sourceParams),
                $output,
            );
            $output->writeln('Restoring the PostgreSQL copy with pg_restore.');
            $this->processRunner->run(
                [
                    'pg_restore',
                    '--clean',
                    '--if-exists',
                    '--no-owner',
                    '--no-acl',
                    '--exit-on-error',
                    '--dbname='.(string) ($targetParams['dbname'] ?? ''),
                    $dumpFile,
                ],
                $this->environment($targetParams),
                $output,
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

    /** @param array<string, mixed> $params @return array<string, string|null> */
    private function environment(array $params): array
    {
        return [
            'PGHOST' => isset($params['host']) ? (string) $params['host'] : null,
            'PGPORT' => isset($params['port']) ? (string) $params['port'] : null,
            'PGUSER' => isset($params['user']) ? (string) $params['user'] : null,
            'PGDATABASE' => isset($params['dbname']) ? (string) $params['dbname'] : null,
            'PGPASSWORD' => isset($params['password']) ? (string) $params['password'] : null,
            'PGSSLMODE' => isset($params['sslmode']) ? (string) $params['sslmode'] : null,
            'PGSERVICE' => null,
            'PGSERVICEFILE' => null,
        ];
    }

    private function requireEmptyTarget(Connection $target): void
    {
        $tables = $target->createSchemaManager()->listTableNames();
        if ($tables !== []) {
            throw new \InvalidArgumentException(sprintf(
                'PostgreSQL copy requires an empty target database; found tables: %s.',
                implode(', ', $tables),
            ));
        }
    }
}