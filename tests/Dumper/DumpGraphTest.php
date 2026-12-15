<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Dumper;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;

final class DumpGraphTest extends TestCase
{
    public function testOrdersReferencedRowsBeforeDependentRows(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('country:1', 'country', ['id' => 1]));
        $graph->add(new Record('address:1', 'address', ['id' => 1], ['country:1']));
        $graph->add(new Record('user:1', 'user', ['id' => 1], ['address:1']));

        self::assertSame(['country:1', 'address:1', 'user:1'], array_map(
            static fn (Record $record): string => $record->key,
            $graph->orderedRecords(),
        ));
    }

    public function testFindCyclesDescribesEachCycleOnce(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('a', 't', ['id' => 1], ['b']));
        $graph->add(new Record('b', 't', ['id' => 2], ['c']));
        $graph->add(new Record('c', 't', ['id' => 3], ['a', 'd']));
        $graph->add(new Record('d', 't', ['id' => 4]));
        $graph->add(new Record('self', 't', ['id' => 5], ['self']));

        self::assertSame([['a', 'b', 'c']], $graph->findCycles());

        $acyclic = new DumpGraph();
        $acyclic->add(new Record('x', 't', ['id' => 1]));
        $acyclic->add(new Record('y', 't', ['id' => 2], ['x']));
        self::assertSame([], $acyclic->findCycles());
    }

    public function testDoesNotTreatSelfDependencyAsACycle(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('self', 'items', ['id' => 1], ['self']));

        self::assertSame(['self'], array_map(
            static fn (Record $record): string => $record->key,
            $graph->orderedRecords(),
        ));
        self::assertSame([], $graph->findCycles());
        self::assertSame([], $graph->warnings());
    }

    public function testBreaksNullableCyclesWithDeferredUpdates(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('a', 'accounts', ['id' => 1, 'manager_id' => 2], [], ['id']));
        $graph->add(new Record('b', 'accounts', ['id' => 2, 'manager_id' => 1], [], ['id']));
        $graph->addDependency('a', 'b', ['manager_id'], true);
        $graph->addDependency('b', 'a', ['manager_id'], true);

        $records = $graph->orderedRecords();
        self::assertSame(['a', 'b'], array_map(static fn (Record $record): string => $record->key, $records));
        self::assertSame([null, null], array_map(static fn (Record $record): mixed => $record->columns['manager_id'], $records));
        self::assertSame([], $graph->findCycles());
        self::assertSame([], $graph->warnings());

        $updates = $graph->deferredUpdates();
        self::assertCount(2, $updates);
        self::assertSame(['manager_id' => 2], $updates[0]->columns);
        self::assertSame(['manager_id' => 1], $updates[1]->columns);
    }

    public function testCachesOrderingAndInvalidatesAfterGraphChanges(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('a', 'accounts', ['id' => 1, 'manager_id' => 2], [], ['id']));
        $graph->add(new Record('b', 'accounts', ['id' => 2, 'manager_id' => 1], [], ['id']));
        $graph->addDependency('a', 'b', ['manager_id'], true);
        $graph->addDependency('b', 'a', ['manager_id'], true);
        $firstOrder = $graph->orderedRecords();
        $firstUpdates = $graph->deferredUpdates();
        $firstWarnings = $graph->warnings();

        self::assertSame($firstOrder, $graph->orderedRecords());
        self::assertSame($firstUpdates, $graph->deferredUpdates());
        self::assertSame($firstWarnings, $graph->warnings());
        self::assertCount(2, $firstUpdates);
        self::assertSame([], $firstWarnings);

        $graph->add(new Record('c', 'items', ['id' => 3]));
        self::assertCount(3, $graph->orderedRecords());

        $acyclic = new DumpGraph();
        $acyclic->add(new Record('x', 'items', ['id' => 1]));
        $acyclic->add(new Record('y', 'items', ['id' => 2]));
        $acyclic->orderedRecords();
        $acyclic->addDependency('x', 'y');
        self::assertSame(['y', 'x'], array_map(
            static fn (Record $record): string => $record->key,
            $acyclic->orderedRecords(),
        ));
    }

    public function testMaterializesDependenciesInInsertionOrderWithoutDuplicates(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('a', 't', ['id' => 1]));
        $graph->add(new Record('b', 't', ['id' => 2]));
        $graph->add(new Record('c', 't', ['id' => 3]));
        $graph->add(new Record('owner', 't', ['id' => 4], ['c', 'c', 'owner']));
        $graph->addDependency('owner', 'b', ['b_id'], true);
        $graph->addDependency('owner', 'c');
        $graph->addDependency('owner', 'a');
        $graph->addDependency('owner', 'b', ['other_b_id'], false);
        $graph->addDependency('owner', 'missing');

        self::assertSame(4, $graph->count());
        self::assertSame(['c', 'b', 'a'], $graph->records()['owner']->dependencies);
        self::assertSame(['id' => 4], $graph->columnsOf('owner'));
        self::assertSame([], $graph->columnsOf('missing'));
        self::assertSame(['a', 'b', 'c', 'owner'], array_map(
            static fn (Record $record): string => $record->key,
            $graph->orderedRecords(),
        ));
    }

    public function testMaterializesResourceValuesOnceAndMarksThemBinary(): void
    {
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, "\x00\xFF");
        rewind($stream);

        $graph = new DumpGraph();
        $graph->add(new Record('binary', 'documents', ['payload' => $stream]));
        fclose($stream);

        $record = $graph->records()['binary'];
        self::assertSame("\x00\xFF", $record->columns['payload']);
        self::assertSame(['payload'], $record->binaryColumns);
    }

    public function testReportsDependencyCyclesAndStillReturnsEveryRecordOnce(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('debug')
            ->with(self::stringStartsWith('Dependency cycle detected:'), self::anything());

        $graph = new DumpGraph($logger);
        $graph->add(new Record('one', 'items', ['id' => 1], ['two']));
        $graph->add(new Record('two', 'items', ['id' => 2], ['one']));

        self::assertCount(2, $graph->orderedRecords());
        self::assertCount(2, $graph->orderedRecords());
        self::assertSame([
            'Unresolvable foreign-key cycle (non-nullable columns): one -> two -> one. Import with foreign-key checks disabled.',
        ], $graph->warnings());
    }
}