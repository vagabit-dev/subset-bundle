<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;

final class IncrementalPlanner
{
    public function __construct(private readonly DumpConfigHasher $configHasher = new DumpConfigHasher())
    {
    }

    public function plan(
        DumpConfig $dump,
        DumpGraph $full,
        ?Manifest $previous,
        IncrementalMode $mode,
        ?AnonymizationConfig $effectiveAnonymization = null,
    ): IncrementalPlan
    {
        if ($previous !== null && $previous->dump !== $dump->name) {
            throw new \InvalidArgumentException(sprintf('Manifest for dump "%s" cannot be used to plan dump "%s".', $previous->dump, $dump->name));
        }

        $records = $full->records();
        $configHash = $this->configHasher->hash($dump, $effectiveAnonymization);
        $statuses = [];
        $entitiesByKey = [];
        $currentEntries = [];
        foreach ($records as $key => $record) {
            $entity = $this->entityLabel($record);
            $entitiesByKey[$key] = $entity;
            $previousEntry = $previous?->entries[$key] ?? null;
            if ($previousEntry === null) {
                $status = ChangeStatus::New;
            } else {
                $status = $this->isModified($dump, $record, $previousEntry)
                    ? ChangeStatus::Modified
                    : ChangeStatus::Unchanged;
            }
            $statuses[$key] = $status;
            $currentEntries[$key] = new ManifestEntry($entity, $record->fingerprint, $record->version);
        }

        if ($previous !== null) {
            foreach ($previous->entries as $key => $entry) {
                if (isset($records[$key])) {
                    continue;
                }
                $statuses[$key] = ChangeStatus::Gone;
                $entitiesByKey[$key] = $entry->entity;
            }
        }

        $warnings = [];
        if ($previous === null) {
            $warnings[] = 'No previous manifest was found; every current record is classified as new.';
        } elseif ($previous->configHash !== $configHash) {
            $warnings[] = 'The dump configuration differs from the previous manifest; gone-record results may be misleading.';
        }

        $selectedKeys = [];
        $updateKeys = [];
        foreach ($records as $key => $_record) {
            $status = $statuses[$key];
            if ($mode === IncrementalMode::New && $status === ChangeStatus::New) {
                $selectedKeys[$key] = true;
            } elseif ($mode === IncrementalMode::Changes && in_array($status, [ChangeStatus::New, ChangeStatus::Modified], true)) {
                $selectedKeys[$key] = true;
            }
            if ($mode === IncrementalMode::Changes && $status === ChangeStatus::Modified) {
                $updateKeys[$key] = true;
            }
        }

        $hasUnchangedDependency = false;
        foreach ($selectedKeys as $recordKey => $_) {
            foreach ($records[$recordKey]->dependencies as $dependencyKey) {
                if (($statuses[$dependencyKey] ?? null) === ChangeStatus::Unchanged) {
                    $hasUnchangedDependency = true;
                    break 2;
                }
            }
        }
        if ($hasUnchangedDependency) {
            $warnings[] = 'Some exported records depend on unchanged records omitted from the delta; the target must already contain those dependencies.';
        }

        $delta = $full->subset($selectedKeys);
        foreach ($warnings as $warning) {
            $delta->addWarning($warning);
        }

        $nextEntries = [];
        foreach ($currentEntries as $key => $entry) {
            if ($mode === IncrementalMode::New && $statuses[$key] === ChangeStatus::Modified) {
                $nextEntries[$key] = $previous->entries[$key];
            } else {
                $nextEntries[$key] = $entry;
            }
        }

        return new IncrementalPlan(
            $delta,
            new ChangeSet($statuses, $entitiesByKey, $warnings),
            new Manifest($dump->name, new \DateTimeImmutable(), $configHash, $nextEntries),
            $updateKeys,
        );
    }

    private function isModified(DumpConfig $dump, Record $record, ManifestEntry $previous): bool
    {
        $entityClass = $this->entityClass($record);
        $selection = $entityClass === null ? null : $this->selectionForClass($dump, $entityClass);
        $strategy = $selection?->changeDetection ?? 'hash';

        return match ($strategy) {
            'timestamp' => $record->version !== $previous->version,
            'both' => $record->fingerprint !== $previous->fingerprint && $this->versionAdvanced($record->version, $previous->version),
            default => $record->fingerprint !== $previous->fingerprint,
        };
    }

    private function selectionForClass(DumpConfig $dump, string $entityClass): ?EntitySelection
    {
        $fallback = null;
        foreach ($dump->entities as $selection) {
            if ($selection->class === $entityClass) {
                return $selection;
            }
            if ($fallback === null && is_a($entityClass, $selection->class, true)) {
                $fallback = $selection;
            }
        }

        return $fallback;
    }

    private function versionAdvanced(?string $current, ?string $previous): bool
    {
        if ($current === null || $current === $previous) {
            return false;
        }
        if ($previous === null) {
            return true;
        }
        if (is_numeric($current) && is_numeric($previous)) {
            return (float) $current > (float) $previous;
        }
        if (preg_match('/^[vV]?\d+(?:\.\d+)*(?:[-+][0-9A-Za-z.-]+)?$/', $current) === 1
            && preg_match('/^[vV]?\d+(?:\.\d+)*(?:[-+][0-9A-Za-z.-]+)?$/', $previous) === 1
        ) {
            return version_compare($current, $previous, '>');
        }

        try {
            return new \DateTimeImmutable($current) > new \DateTimeImmutable($previous);
        } catch (\Throwable) {
            return strcmp($current, $previous) > 0;
        }
    }

    private function entityLabel(Record $record): string
    {
        if (str_starts_with($record->key, 'join:')) {
            return 'join table '.$record->table;
        }
        if (str_starts_with($record->key, 'table:')) {
            return 'table '.$record->table;
        }

        return $this->entityClass($record) ?? $record->table;
    }

    private function entityClass(Record $record): ?string
    {
        if (str_starts_with($record->key, 'join:') || str_starts_with($record->key, 'table:')) {
            return null;
        }
        $separator = strpos($record->key, ':');

        return $separator === false ? null : substr($record->key, 0, $separator);
    }
}