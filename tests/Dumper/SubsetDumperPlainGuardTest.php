<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Dumper;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;

final class SubsetDumperPlainGuardTest extends TestCase
{
    public function testPlainExportIsRejectedUnlessExplicitlyAllowed(): void
    {
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->expects(self::never())->method('getManager');
        $dumper = new SubsetDumper(new GraphCollector(new MappingAccessor()), new SqlWriter(), $managerRegistry);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires allow_plain: true');

        $dumper->dump(new DumpConfig('plain', entities: ['App\\Entity\\Customer'], profile: 'none'));
    }
}