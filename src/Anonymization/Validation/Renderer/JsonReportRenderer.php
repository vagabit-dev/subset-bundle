<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Validation\Renderer;

use Vagabit\SubsetBundle\Anonymization\Validation\ValidationReport;

final class JsonReportRenderer
{
    /** @param array<string, string> $files */
    public function render(ValidationReport $report, array $files = []): string
    {
        $issues = [];
        foreach ($report->issues as $issue) {
            $issues[] = [
                'type' => $issue->type->value,
                'entity' => $issue->entity,
                'field' => $issue->field,
                'file' => $issue->file,
                'line' => $issue->line,
                'from' => $issue->from,
                'to' => $issue->to,
                'message' => $issue->message,
            ];
        }

        $json = json_encode([
            'profile' => $report->profile,
            'dump' => $report->dump,
            'entityCount' => $report->entityCount,
            'issueCount' => count($issues),
            'issues' => $issues,
            'files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $json."\n";
    }
}