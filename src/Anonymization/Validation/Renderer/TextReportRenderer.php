<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Validation\Renderer;

use Vagabit\SubsetBundle\Anonymization\Validation\ValidationIssue;
use Vagabit\SubsetBundle\Anonymization\Validation\ValidationReport;

final class TextReportRenderer
{
    public function render(ValidationReport $report): string
    {
        $lines = [sprintf(
            'Anonymization profile "%s" is %s for dump "%s" (%d entities, %d issues)',
            $report->profile,
            $report->hasIssues() ? 'not valid' : 'valid',
            $report->dump,
            $report->entityCount,
            count($report->issues),
        )];

        $grouped = [];
        foreach ($report->issues as $issue) {
            $grouped[$issue->entity][] = $issue;
        }
        ksort($grouped, SORT_STRING);

        foreach ($grouped as $entity => $issues) {
            $file = $issues[0]->file;
            $lines[] = sprintf('%s  (%s)', $entity, $file ?? 'profile file not found');
            usort($issues, static fn (ValidationIssue $left, ValidationIssue $right): int => [
                $left->field ?? '', $left->type->value,
            ] <=> [
                $right->field ?? '', $right->type->value,
            ]);
            foreach ($issues as $issue) {
                $lines[] = '  '.$this->renderIssue($issue, $file);
            }
        }

        if ($report->hasIssues()) {
            $lines[] = '';
            $lines[] = 'Fix: run  bin/console vagabit:subset:anonymization:scan '.$report->dump.' --write';
            $lines[] = '     then review the generated pending files.';
        }

        return implode("\n", $lines);
    }

    private function renderIssue(ValidationIssue $issue, ?string $groupFile): string
    {
        $field = $issue->field === null ? '' : str_pad($issue->field, 14);
        $type = match (true) {
            $issue->type->value === '+' => $issue->to ?? '',
            $issue->type->value === '~' => sprintf('%s → %s', $issue->from, $issue->to),
            default => '',
        };

        $file = $issue->file !== null && $issue->file !== $groupFile ? ' (file: '.$issue->file.')' : '';

        return trim(sprintf('%s %s %-18s %s%s', $issue->type->value, $field, $type, $issue->message, $file));
    }
}