<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Dumper;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;

final class DumpGraphTest extends TestCase
{
    public function testCanonicalOrderIsIndependentOfInsertionOrderAndSortsNumericIds(): void
    {
        $records = [
            new Record('orders:10', 'orders', ['id' => 10], identifierColumns: ['id']),
            new Record('users:2', 'users', ['id' => '2'], identifierColumns: ['id']),
            new Record('orders:2', 'orders', ['id' => 2], identifierColumns: ['id']),
            new Record('users:1', 'users', ['id' => '1'], identifierColumns: ['id']),
        ];
        $first = new DumpGraph(canonicalOrder: true);
        foreach ($records as $record) {
            $first->add($record);
        }
        $second = new DumpGraph(canonicalOrder: true);
        foreach (array_reverse($records) as $record) {
            $second->add($record);
        }

        $firstOrder = array_map(static fn (Record $record): string => $record->key, $first->orderedRecords());
        $secondOrder = array_map(static fn (Record $record): string => $record->key, $second->orderedRecords());

        self::assertSame(['orders:2', 'orders:10', 'users:1', 'users:2'], $firstOrder);
        self::assertSame($firstOrder, $secondOrder);
        self::assertSame($firstOrder, array_map(
            static fn (Record $record): string => $record->key,
            $first->subset(array_fill_keys($firstOrder, true))->orderedRecords(),
        ));
    }

    public function testCanonicalOrderStillRespectsDependencies(): void
    {
        $graph = new DumpGraph(canonicalOrder: true);
        $graph->add(new Record('child:1', 'a_child', ['id' => 1], ['parent:1'], ['id']));
        $graph->add(new Record('parent:1', 'z_parent', ['id' => 1], identifierColumns: ['id']));

        self::assertSame(['parent:1', 'child:1'], array_map(
            static fn (Record $record): string => $record->key,
            $graph->orderedRecords(),
        ));
    }

    public function testCanonicalOrderSortsCompositeIdentifierTuples(): void
    {
        $graph = new DumpGraph(canonicalOrder: true);
        $graph->add(new Record('composite:2:10', 'composite', ['tenant_id' => 2, 'id' => 10], identifierColumns: ['tenant_id', 'id']));
        $graph->add(new Record('composite:2:2', 'composite', ['tenant_id' => 2, 'id' => 2], identifierColumns: ['tenant_id', 'id']));
        $graph->add(new Record('composite:1:20', 'composite', ['tenant_id' => 1, 'id' => 20], identifierColumns: ['tenant_id', 'id']));

        self::assertSame(['composite:1:20', 'composite:2:2', 'composite:2:10'], array_map(
            static fn (Record $record): string => $record->key,
            $graph->orderedRecords(),
        ));
    }

    public function testInsertionOrderRemainsTheDefault(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('row:10', 'rows', ['id' => 10], identifierColumns: ['id']));
        $graph->add(new Record('row:2', 'rows', ['id' => 2], identifierColumns: ['id']));

        self::assertSame(['row:10', 'row:2'], array_map(
            static fn (Record $record): string => $record->key,
            $graph->orderedRecords(),
        ));
    }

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

    public function testSubsetKeepsSelectedDependenciesAndNullableCycleMetadata(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('a', 'items', ['id' => 1, 'b_id' => 2], [], ['id'], false, ['payload'], 'quoted_a', ['id' => '"id"'], 'fingerprint-a', 'version-a'));
        $graph->add(new Record('b', 'items', ['id' => 2, 'a_id' => 1], [], ['id'], false, [], 'quoted_b', [], 'fingerprint-b', 'version-b'));
        $graph->add(new Record('unchanged', 'items', ['id' => 3]));
        $graph->addDependency('a', 'b', [], true);
        $graph->addDependency('b', 'a', ['a_id'], true);
        $graph->addDependency('a', 'unchanged');
        $graph->addWarning('Collection warning.');

        $subset = $graph->subset(['a' => true, 'b' => true]);
        $records = $subset->records();

        self::assertSame(['a', 'b'], array_keys($records));
        self::assertSame(['b'], $records['a']->dependencies);
        self::assertSame(['a'], $records['b']->dependencies);
        self::assertSame('fingerprint-a', $records['a']->fingerprint);
        self::assertSame('version-a', $records['a']->version);
        self::assertSame(['payload'], $records['a']->binaryColumns);
        self::assertSame('quoted_a', $records['a']->sqlTableName);
        self::assertSame([], $subset->findCycles());
        self::assertCount(1, $subset->deferredUpdates());
        self::assertSame(['a_id' => 1], $subset->deferredUpdates()[0]->columns);
        self::assertSame(['Collection warning.'], $subset->warnings());
        self::assertSame(0, $graph->subset([])->count());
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