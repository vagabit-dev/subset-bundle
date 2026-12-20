<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\FullDump;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\FieldRule;
use Vagabit\SubsetBundle\FullDump\SqlUpdateGenerator;
use Vagabit\SubsetBundle\FullDump\TablePlan;

final class SqlUpdateGeneratorTest extends TestCase
{
    public function testFixedValuesAreBoundAndHmacSecretIsBound(): void
    {
        $fixed = FieldRule::fromConfig(['strategy' => 'fixed', 'value' => 'redacted']);
        $hmac = FieldRule::fromConfig(['strategy' => 'hmac', 'length' => 12]);
        $table = new TablePlan(
            'user_accounts',
            null,
            ['id'],
            ['email' => $hmac, 'display_name' => $fixed],
            [],
            [],
            [],
            false,
            ['email' => 'string', 'display_name' => 'string'],
        );

        $statement = (new SqlUpdateGenerator())->generate($table, new PostgreSQLPlatform(), new AnonymizationConfig(secret: 'private-secret'));

        self::assertNotNull($statement);
        self::assertStringContainsString('hmac("email"::text, ?,', $statement['sql']);
        self::assertSame(['private-secret', 'redacted'], $statement['params']);
        self::assertStringContainsString('substr(encode(hmac(', $statement['sql']);
    }

    public function testSameTableTemplateUsesPlatformConcatenationAndNullSafeFields(): void
    {
        $template = FieldRule::fromConfig(['strategy' => 'template', 'template' => 'user-{key}-{email}']);
        $table = new TablePlan(
            'user_accounts',
            null,
            ['id'],
            ['display_name' => $template],
            [],
            ['email' => 'email'],
            [],
            true,
            ['display_name' => 'string', 'email' => 'string'],
        );

        $generator = new SqlUpdateGenerator();
        $mysql = $generator->generate($table, new MySQLPlatform(), new AnonymizationConfig());
        $postgres = $generator->generate($table, new PostgreSQLPlatform(), new AnonymizationConfig());

        self::assertNotNull($mysql);
        self::assertNotNull($postgres);
        self::assertStringContainsString('CONCAT(', $mysql['sql']);
        self::assertStringContainsString("COALESCE(`email`, '')", $mysql['sql']);
        self::assertStringContainsString(' || ', $postgres['sql']);
        self::assertStringContainsString('COALESCE("email", \'\')', $postgres['sql']);
    }
}