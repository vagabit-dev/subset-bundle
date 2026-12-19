<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Incremental;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Incremental\ChangeStatus;
use Vagabit\SubsetBundle\Incremental\DumpConfigHasher;
use Vagabit\SubsetBundle\Incremental\IncrementalMode;
use Vagabit\SubsetBundle\Incremental\IncrementalPlanner;
use Vagabit\SubsetBundle\Incremental\Manifest;
use Vagabit\SubsetBundle\Incremental\ManifestEntry;

final class IncrementalPlannerTest extends TestCase
{
    private const ORDER_CLASS = 'App\\Entity\\Order';

    public function testFirstRunClassifiesEverythingAsNewAndLaterNoChangeIsEmpty(): void
    {
        $dump = new DumpConfig('sample', entities: [self::ORDER_CLASS]);
        $graph = $this->graph($this->record(1, 'hash-1'), $this->record(2, 'hash-2'));
        $planner = new IncrementalPlanner();

        $first = $planner->plan($dump, $graph, null, IncrementalMode::Changes);
        self::assertSame([
            $this->key(1) => ChangeStatus::New,
            $this->key(2) => ChangeStatus::New,
        ], $first->changes->statuses);
        self::assertSame(2, $first->graph->count());
        self::assertStringContainsString('No previous manifest', $first->changes->warnings[0]);

        $second = $planner->plan($dump, $graph, $first->nextManifest, IncrementalMode::Changes);
        self::assertSame([
            $this->key(1) => ChangeStatus::Unchanged,
            $this->key(2) => ChangeStatus::Unchanged,
        ], $second->changes->statuses);
        self::assertSame(0, $second->graph->count());
        self::assertSame([], $second->updateKeys);
        self::assertFalse($second->changes->hasChanges());

        $report = $planner->plan($dump, $graph, $first->nextManifest, IncrementalMode::Report);
        self::assertSame(0, $report->graph->count());
        self::assertSame($second->changes->statuses, $report->changes->statuses);
    }

    public function testChangesModeSelectsNewAndModifiedAndDropsUnchangedDependencies(): void
    {
        $dump = new DumpConfig('sample', entities: [self::ORDER_CLASS]);
        $graph = $this->graph(
            $this->record(1, 'hash-1-modified'),
            $this->record(2, 'hash-2'),
            $this->record(3, 'hash-3'),
        );
        $graph->addDependency($this->key(3), $this->key(2));
        $previous = $this->manifest($dump, [
            $this->key(1) => new ManifestEntry(self::ORDER_CLASS, 'hash-1', null),
            $this->key(2) => new ManifestEntry(self::ORDER_CLASS, 'hash-2', null),
            $this->key(4) => new ManifestEntry(self::ORDER_CLASS, 'hash-4', null),
        ]);

        $plan = (new IncrementalPlanner())->plan($dump, $graph, $previous, IncrementalMode::Changes);

        self::assertSame(ChangeStatus::Modified, $plan->changes->statuses[$this->key(1)]);
        self::assertSame(ChangeStatus::Unchanged, $plan->changes->statuses[$this->key(2)]);
        self::assertSame(ChangeStatus::New, $plan->changes->statuses[$this->key(3)]);
        self::assertSame(ChangeStatus::Gone, $plan->changes->statuses[$this->key(4)]);
        self::assertSame([
            'new' => 1,
            'modified' => 1,
            'unchanged' => 1,
            'gone' => 1,
        ], $plan->changes->countsForEntity(self::ORDER_CLASS));
        self::assertSame([$this->key(1) => true], $plan->updateKeys);
        self::assertSame([$this->key(1), $this->key(3)], array_keys($plan->graph->records()));
        self::assertSame([], $plan->graph->records()[$this->key(3)]->dependencies);
        self::assertSame([$this->key(1), $this->key(2), $this->key(3)], array_keys($plan->nextManifest->entries));
        self::assertStringContainsString('depend on unchanged records', implode(' ', $plan->changes->warnings));
    }

    public function testNewModeDoesNotAdvanceModifiedManifestEntries(): void
    {
        $dump = new DumpConfig('sample', entities: [self::ORDER_CLASS]);
        $graph = $this->graph($this->record(1, 'updated-hash'));
        $previous = $this->manifest($dump, [
            $this->key(1) => new ManifestEntry(self::ORDER_CLASS, 'original-hash', 'version-1'),
        ]);
        $planner = new IncrementalPlanner();

        $first = $planner->plan($dump, $graph, $previous, IncrementalMode::New);
        self::assertSame(ChangeStatus::Modified, $first->changes->statuses[$this->key(1)]);
        self::assertSame(0, $first->graph->count());
        self::assertSame('original-hash', $first->nextManifest->entries[$this->key(1)]->fingerprint);
        self::assertSame('version-1', $first->nextManifest->entries[$this->key(1)]->version);

        $second = $planner->plan($dump, $graph, $first->nextManifest, IncrementalMode::New);
        self::assertSame(ChangeStatus::Modified, $second->changes->statuses[$this->key(1)]);
    }

    public function testTimestampStrategyUsesVersionDifferences(): void
    {
        $dump = new DumpConfig('timestamp', entities: [new EntitySelection(self::ORDER_CLASS, changeDetection: 'timestamp', versionField: 'updatedAt')]);
        $previous = $this->manifest($dump, [
            $this->key(1) => new ManifestEntry(self::ORDER_CLASS, 'old-hash', '2024-05-01T10:00:00.000000+00:00'),
        ]);
        $changed = $this->graph($this->record(1, 'old-hash', '2024-05-02T10:00:00.000000+00:00'));
        $sameVersionDifferentHash = $this->graph($this->record(1, 'new-hash', '2024-05-01T10:00:00.000000+00:00'));
        $planner = new IncrementalPlanner();

        self::assertSame(ChangeStatus::Modified, $planner->plan($dump, $changed, $previous, IncrementalMode::Changes)->changes->statuses[$this->key(1)]);
        self::assertSame(ChangeStatus::Unchanged, $planner->plan($dump, $sameVersionDifferentHash, $previous, IncrementalMode::Changes)->changes->statuses[$this->key(1)]);
    }

    public function testBothStrategyRequiresAnAdvancedVersionAndChangedHash(): void
    {
        $dump = new DumpConfig('both', entities: [new EntitySelection(self::ORDER_CLASS, changeDetection: 'both', versionField: 'updatedAt')]);
        $previous = $this->manifest($dump, [
            $this->key(1) => new ManifestEntry(self::ORDER_CLASS, 'old-hash', '2024-05-01T10:00:00.000000+00:00'),
        ]);
        $planner = new IncrementalPlanner();

        $sameVersion = $planner->plan(
            $dump,
            $this->graph($this->record(1, 'new-hash', '2024-05-01T10:00:00.000000+00:00')),
            $previous,
            IncrementalMode::Changes,
        );
        $sameHash = $planner->plan(
            $dump,
            $this->graph($this->record(1, 'old-hash', '2024-05-02T10:00:00.000000+00:00')),
            $previous,
            IncrementalMode::Changes,
        );
        $changedAndAdvanced = $planner->plan(
            $dump,
            $this->graph($this->record(1, 'new-hash', '2024-05-02T10:00:00.000000+00:00')),
            $previous,
            IncrementalMode::Changes,
        );

        self::assertSame(ChangeStatus::Unchanged, $sameVersion->changes->statuses[$this->key(1)]);
        self::assertSame(ChangeStatus::Unchanged, $sameHash->changes->statuses[$this->key(1)]);
        self::assertSame(ChangeStatus::Modified, $changedAndAdvanced->changes->statuses[$this->key(1)]);
    }

    public function testConfigurationDriftAndMismatchedManifestDumpAreHandled(): void
    {
        $dump = new DumpConfig('sample', entities: [self::ORDER_CLASS]);
        $previous = new Manifest('sample', new \DateTimeImmutable(), str_repeat('f', 64), []);
        $plan = (new IncrementalPlanner())->plan($dump, $this->graph(), $previous, IncrementalMode::Report);

        self::assertStringContainsString('configuration differs', $plan->changes->warnings[0]);

        $this->expectException(\InvalidArgumentException::class);
        (new IncrementalPlanner())->plan(
            $dump,
            $this->graph(),
            new Manifest('other', new \DateTimeImmutable(), str_repeat('f', 64), []),
            IncrementalMode::Changes,
        );
    }

    private function graph(Record ...$records): DumpGraph
    {
        $graph = new DumpGraph();
        foreach ($records as $record) {
            $graph->add($record);
        }

        return $graph;
    }

    private function record(int $id, string $fingerprint, ?string $version = null): Record
    {
        return new Record($this->key($id), 'orders', ['id' => $id], identifierColumns: ['id'], fingerprint: $fingerprint, version: $version);
    }

    private function key(int $id): string
    {
        return self::ORDER_CLASS.':'.$id.'@orders';
    }

    /** @param array<string, ManifestEntry> $entries */
    private function manifest(DumpConfig $dump, array $entries): Manifest
    {
        return new Manifest($dump->name, new \DateTimeImmutable(), (new DumpConfigHasher())->hash($dump), $entries);
    }
}