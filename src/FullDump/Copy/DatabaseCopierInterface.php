<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump\Copy;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Output\OutputInterface;

interface DatabaseCopierInterface
{
    public function supports(Connection $source, Connection $target): bool;

    public function copy(Connection $source, Connection $target, OutputInterface $output): void;
}