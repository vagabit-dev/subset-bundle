<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Validation\Renderer;

use Vagabit\SubsetBundle\Anonymization\Validation\ValidationReport;

final class GithubReportRenderer
{
    public function render(ValidationReport $report): string
    {
        $lines = [];
        foreach ($report->issues as $issue) {
            $title = $this->escape($issue->type->value.' '.$issue->entity.($issue->field === null ? '' : '::'.$issue->field));
            $message = $this->escape($issue->message);
            $file = $issue->file === null ? '' : ' file="'.$this->escape($issue->file).'"';
            $lineNumber = $issue->line ?? $this->lineForField($issue->file, $issue->field);
            $line = $lineNumber === null ? '' : ' line='.$lineNumber;
            $lines[] = '::error'.$file.$line.' title="'.$title.'"::'.$message;
        }

        if ($lines === []) {
            $lines[] = sprintf('Anonymization profile "%s" is valid for dump "%s".', $report->profile, $report->dump);
        }

        return implode("\n", $lines)."\n";
    }

    private function escape(string $value): string
    {
        return str_replace(['%', "\r", "\n", ':', ',', '"'], ['%25', '%0D', '%0A', '%3A', '%2C', '%22'], $value);
    }

    private function lineForField(?string $file, ?string $field): ?int
    {
        if ($file === null || $field === null || !is_file($file)) {
            return null;
        }

        $pattern = '/^\s*[\'\"]?'.preg_quote($field, '/').'[\'\"]?\s*:/';
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return null;
        }
        foreach ($lines as $index => $line) {
            if (preg_match($pattern, $line) === 1) {
                return $index + 1;
            }
        }

        return null;
    }
}