<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization\Validation;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\Validation\IssueType;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\GithubReportRenderer;
use Vagabit\SubsetBundle\Anonymization\Validation\ValidationIssue;
use Vagabit\SubsetBundle\Anonymization\Validation\ValidationReport;

final class GithubReportRendererTest extends TestCase
{
    public function testFindsFieldLineInProfileFileForAnnotation(): void
    {
        $file = sys_get_temp_dir().'/subset-github-'.bin2hex(random_bytes(6)).'.yaml';
        file_put_contents($file, "entity: App\\Entity\\Customer\nfields:\n  phone: { type: string, rule: ~ }\n");

        try {
            $report = new ValidationReport('gdpr', 'base', 1, [
                new ValidationIssue(IssueType::Unreviewed, 'App\\Entity\\Customer', 'phone', $file, null, null, 'string', 'field is still marked for review'),
            ]);
            $rendered = (new GithubReportRenderer())->render($report);

            self::assertStringContainsString('file="'.$file.'" line=3', $rendered);
            self::assertStringContainsString('::error', $rendered);
        } finally {
            unlink($file);
        }
    }
}