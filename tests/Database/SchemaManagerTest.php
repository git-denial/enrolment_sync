<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Database;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use PHPUnit\Framework\TestCase;

final class SchemaManagerTest extends TestCase
{
    public function testCreateSchemaIsIdempotent(): void
    {
        $pdo = ConnectionFactory::create(DatabaseConfig::fromEnvironment());
        $manager = new SchemaManager($pdo);

        $manager->createSchema();
        $manager->createSchema();

        $tables = $pdo->query(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public'"
        )->fetchAll(\PDO::FETCH_COLUMN);

        self::assertContains('enrolments', $tables);
        self::assertContains('import_runs', $tables);
    }
}
