<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Import\AucklandTimeParser;
use EnrolmentSync\Import\ClassifiedRow;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\FieldNormaliser;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\RowValidator;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportEngineTest extends TestCase
{
    private PDO $pdo;
    private ImportEngine $engine;
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DatabaseConfig::fromEnvironment());
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments, import_runs RESTART IDENTITY');

        $this->engine = new ImportEngine(
            $this->pdo,
            new CsvReader(),
            new RowValidator(new FieldNormaliser(), new AucklandTimeParser()),
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testDryRunSampleCsvAgainstEmptyDatabaseAndCliJsonContract(): void
    {
        $samplePath = __DIR__ . '/../../sample/enrolments_sample.csv';
        $stdout = fopen('php://temp', 'w+b');
        $stderr = fopen('php://temp', 'w+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $app = new Application($stdout, $stderr);
        $exitCode = $app->run([
            'bin/sync',
            'import',
            '--file',
            $samplePath,
            '--dry-run',
            '--format=json',
        ]);

        self::assertSame(0, $exitCode);

        rewind($stdout);
        $json = stream_get_contents($stdout);
        fclose($stdout);
        fclose($stderr);

        self::assertIsString($json);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('rows', $decoded);
        self::assertCount(36, $decoded['rows']);

        $byLine = [];
        foreach ($decoded['rows'] as $row) {
            $byLine[$row['line']] = $row;
        }

        // Line 5: john@example.com@example.com -> invalid_email
        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $byLine[5]);
        // Line 10: empty last_name -> missing_field
        self::assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $byLine[10]);
        // Lines 15 & 16: user15@example.com ENG120 assistant vs teacher -> both conflict
        self::assertSame(
            ['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            $byLine[15],
        );
        self::assertSame(
            ['line' => 16, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            $byLine[16],
        );
        // Line 1: valid create
        self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $byLine[1]);

        // Dry run must leave DB empty
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        self::assertSame(0, $count);
    }

    public function testDuplicateInFileAndStaleSourcePrecedence(): void
    {
        $csv = $this->writeTempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@x.com,Alice,Ng,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00',
            'a@x.com,Alice,Ng,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-05T09:00:00',
            'a@x.com,Alice,Ng,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-15T09:00:00',
        ]));

        $rows = [];
        $summary = $this->engine->execute($csv, true, static function (ClassifiedRow $r) use (&$rows): void {
            $rows[$r->line] = $r->toDryRunArray();
        });

        self::assertSame(1, $summary->created);
        self::assertSame(2, $summary->skipped);
        self::assertSame('create', $rows[1]['action']);
        self::assertSame(['line' => 2, 'action' => 'skip', 'reason' => 'stale_source'], $rows[2]);
        self::assertSame(['line' => 3, 'action' => 'skip', 'reason' => 'duplicate_in_file'], $rows[3]);
    }

    public function testIdempotencyAndNeverRegressAgainstDatabase(): void
    {
        $csv1 = $this->writeTempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes',
            'u1@x.com,Jane,Doe,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-20T09:00:00,Note 1',
        ]));

        $first = $this->engine->execute($csv1, false);
        self::assertSame(1, $first->created);

        // Second import of identical file -> unchanged
        $second = $this->engine->execute($csv1, false);
        self::assertSame(0, $second->created);
        self::assertSame(0, $second->updated);
        self::assertSame(1, $second->unchanged);

        // Older source_updated_at -> skipped (never regress)
        $olderCsv = $this->writeTempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes',
            'u1@x.com,Jane,Doe,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-10T09:00:00,Old',
        ]));
        $stale = $this->engine->execute($olderCsv, false);
        self::assertSame(1, $stale->skipped);
        self::assertSame(
            'active',
            $this->pdo->query("SELECT status FROM enrolments WHERE email = 'u1@x.com'")->fetchColumn(),
        );

        // Newer source_updated_at -> updated
        $newerCsv = $this->writeTempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes',
            'u1@x.com,Jane,Doe,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-25T09:00:00,New',
        ]));
        $updated = $this->engine->execute($newerCsv, false);
        self::assertSame(1, $updated->updated);
        self::assertSame(
            'suspended',
            $this->pdo->query("SELECT status FROM enrolments WHERE email = 'u1@x.com'")->fetchColumn(),
        );
    }

    public function testWritesRejectsCsvForSkippedAndConflictedRows(): void
    {
        $samplePath = __DIR__ . '/../../sample/enrolments_sample.csv';
        $rejectsPath = tempnam(sys_get_temp_dir(), 'rejects_');
        self::assertIsString($rejectsPath);
        $this->tempFiles[] = $rejectsPath;

        $summary = $this->engine->execute($samplePath, true, null, $rejectsPath);

        self::assertSame(36, $summary->totalRows);
        self::assertSame(32, $summary->created);
        self::assertSame(2, $summary->skipped);
        self::assertSame(2, $summary->conflict);

        $lines = file($rejectsPath, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        // Header + 4 rejected rows (lines 5, 10, 15, 16)
        self::assertCount(5, $lines);
    }

    public function testImports200kRowsWithinMemoryConstraint(): void
    {
        $csvPath = tempnam(sys_get_temp_dir(), 'big_');
        self::assertIsString($csvPath);
        $this->tempFiles[] = $csvPath;

        $fh = fopen($csvPath, 'wb');
        self::assertIsResource($fh);
        fwrite($fh, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");

        $rowTemplate = "user%d@example.com,First,Last,CS101,student,"
            . "2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00\n";

        for ($i = 1; $i <= 200000; $i++) {
            fwrite($fh, sprintf($rowTemplate, $i));
        }
        fclose($fh);

        $binPath = realpath(__DIR__ . '/../../bin/sync');
        self::assertIsString($binPath);

        $dryRunJsonPath = tempnam(sys_get_temp_dir(), 'dry_json_');
        self::assertIsString($dryRunJsonPath);
        $this->tempFiles[] = $dryRunJsonPath;

        $errPath = tempnam(sys_get_temp_dir(), 'dry_err_');
        $this->tempFiles[] = $errPath;

        $errPath = tempnam(sys_get_temp_dir(), 'dry_err_');
        $logPath = tempnam(sys_get_temp_dir(), 'dry_log_');

        $this->tempFiles[] = $errPath;
        $this->tempFiles[] = $logPath;

        $dryCmd = sprintf(
            '%s -d memory_limit=32M -d log_errors=1 -d error_log=%s'
            . ' %s import --file %s --dry-run --format=json > %s 2> %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($logPath),
            escapeshellarg($binPath),
            escapeshellarg($csvPath),
            escapeshellarg($dryRunJsonPath),
            escapeshellarg($errPath),
        );
        exec($dryCmd, $dryOut, $dryCode);

        $stderr = file_get_contents($errPath) ?: '';
        $errorLog = file_get_contents($logPath) ?: '';

        self::assertSame(
            0,
            $dryCode,
            sprintf(
                "Dry-run failed (exit %d).\nSTDERR:\n%s\nPHP ERROR LOG:\n%s",
                $dryCode,
                $stderr,
                $errorLog
            )
        );

        $json = file_get_contents($dryRunJsonPath);

        $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(200_000, $report['rows']);

        $applyCmd = sprintf(
            '%s -d memory_limit=32M %s import --file %s --format=text',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($binPath),
            escapeshellarg($csvPath),
        );
        exec($applyCmd, $applyOut, $applyCode);
        self::assertSame(0, $applyCode);

        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        self::assertSame(200000, $count);
    }

    public function testAbsentDatabaseRowsRemainUntouchedOnPartialImport(): void
    {
        $csv1 = $this->writeTempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'user1@x.com,One,User,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-20T09:00:00',
            'user2@x.com,Two,User,CS101,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-20T09:00:00',
        ]));

        $first = $this->engine->execute($csv1, false);
        self::assertSame(2, $first->created);

        $csv2 = $this->writeTempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'user1@x.com,One,User,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-25T09:00:00',
        ]));

        $second = $this->engine->execute($csv2, false);
        self::assertSame(1, $second->updated);

        $rows = $this->pdo
            ->query('SELECT email, status FROM enrolments ORDER BY email')
            ->fetchAll(PDO::FETCH_KEY_PAIR);

        self::assertSame([
            'user1@x.com' => 'suspended',
            'user2@x.com' => 'active',
        ], $rows);
    }

    public function testRoleCanBeUpdatedAcrossSeparateNonConflictingImports(): void
    {
        $csv1 = $this->writeTempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'u1@x.com,Jane,Doe,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-20T09:00:00',
        ]));
        self::assertSame(1, $this->engine->execute($csv1, false)->created);

        $csv2 = $this->writeTempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'u1@x.com,Jane,Doe,CS101,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-25T09:00:00',
        ]));
        $res = $this->engine->execute($csv2, false);

        self::assertSame(0, $res->created);
        self::assertSame(1, $res->updated);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
        self::assertSame(
            'teacher',
            $this->pdo->query("SELECT role FROM enrolments WHERE email = 'u1@x.com'")->fetchColumn(),
        );
    }

    private function writeTempCsv(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_');
        self::assertIsString($path);
        $this->tempFiles[] = $path;
        file_put_contents($path, $contents . "\n");

        return $path;
    }
}
