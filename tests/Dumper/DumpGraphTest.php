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

    public function testGroupsReadyRowsByTableToAllowMultiRowInserts(): void
    {
        $graph = new DumpGraph();
        for ($index = 1; $index <= 3; ++$index) {
            $graph->add(new Record('country:'.$index, 'country', ['id' => $index]));
            $graph->add(new Record('user:'.$index, 'user', ['id' => $index], ['country:'.$index]));
            $graph->add(new Record('order:'.$index, 'order', ['id' => $index], ['user:'.$index]));
        }

        self::assertSame(
            ['country:1', 'country:2', 'country:3', 'user:1', 'user:2', 'user:3', 'order:1', 'order:2', 'order:3'],
            array_map(static fn (Record $record): string => $record->key, $graph->orderedRecords()),
        );
    }

    public function testOrdersRowsAroundAnUnresolvableCycle(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('child:1', 'child', ['id' => 1], ['one']));
        $graph->add(new Record('one', 'items', ['id' => 1], ['two', 'base:1']));
        $graph->add(new Record('two', 'items', ['id' => 2], ['one']));
        $graph->add(new Record('base:1', 'base', ['id' => 1]));
        $graph->add(new Record('child:2', 'child', ['id' => 2], ['two']));

        $order = array_map(static fn (Record $record): string => $record->key, $graph->orderedRecords());
        self::assertSame(['base:1', 'two', 'one', 'child:1', 'child:2'], $order);
        self::assertSame([
            'Unresolvable foreign-key cycle (non-nullable columns): one -> two -> one. Import with foreign-key checks disabled.',
        ], $graph->warnings());
    }

    public function testKeepsNullabilityOfMergedDependencies(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('a', 't', ['id' => 1, 'b_id' => 2], [], ['id']));
        $graph->add(new Record('b', 't', ['id' => 2, 'a_id' => 1], [], ['id']));
        // Nullable edge without columns: ignored by findCycles(), but cannot be deferred.
        $graph->addDependency('a', 'b', [], true);
        $graph->addDependency('b', 'a', ['a_id'], true);
        self::assertSame([], $graph->findCycles());
        self::assertCount(1, $graph->deferredUpdates());
        self::assertSame(['a_id' => 1], $graph->deferredUpdates()[0]->columns);

        // A later non-nullable link makes the edge non-nullable for good.
        $graph->addDependency('b', 'a', ['a_id'], false);
        $graph->addDependency('b', 'a', ['a_id'], true);
        self::assertSame([], $graph->deferredUpdates());
        self::assertNotSame([], $graph->warnings());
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

    public function testKeepsExplicitWarningsAcrossOrderingAndGraphChanges(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'items', ['id' => 1], ['two']));
        $graph->addWarning('Added before the graph was complete.');
        $graph->add(new Record('two', 'items', ['id' => 2], ['one']));
        $graph->orderedRecords();
        $graph->addWarning('Added after ordering.');
        $graph->addWarning('Added after ordering.');

        $cycleWarning = 'Unresolvable foreign-key cycle (non-nullable columns): one -> two -> one. Import with foreign-key checks disabled.';
        self::assertSame([
            $cycleWarning,
            'Added before the graph was complete.',
            'Added after ordering.',
        ], $graph->warnings());

        $graph->add(new Record('three', 'items', ['id' => 3]));
        $graph->addDependency('three', 'one');
        self::assertSame([
            $cycleWarning,
            'Added before the graph was complete.',
            'Added after ordering.',
        ], $graph->warnings());
    }
}