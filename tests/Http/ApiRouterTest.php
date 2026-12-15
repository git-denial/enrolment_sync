<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Http;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Http\ApiRouter;
use EnrolmentSync\Http\PreviewStorage;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Import\AucklandTimeParser;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\FieldNormaliser;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\RowValidator;
use PDO;
use PHPUnit\Framework\TestCase;

final class ApiRouterTest extends TestCase
{
    private PDO $pdo;
    private ApiRouter $router;
    private string $uploadDir;

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DatabaseConfig::fromEnvironment());
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments, import_runs RESTART IDENTITY');

        $this->uploadDir = sys_get_temp_dir() . '/enrolment-sync-test-' . bin2hex(random_bytes(6));
        $this->router = new ApiRouter(
            $this->pdo,
            new ImportEngine(
                $this->pdo,
                new CsvReader(),
                new RowValidator(new FieldNormaliser(), new AucklandTimeParser()),
            ),
            new PreviewStorage($this->uploadDir),
        );
    }

    protected function tearDown(): void
    {
        if (is_dir($this->uploadDir)) {
            foreach (glob($this->uploadDir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->uploadDir);
        }
    }

    public function testPreviewFilterApplyAndDownloadRejectsFlow(): void
    {
        $samplePath = __DIR__ . '/../../sample/enrolments_sample.csv';

        // 1. Preview upload (does not write to DB)
        $previewRes = $this->router->handle(new Request(
            method: 'POST',
            path: '/api/imports/preview',
            files: [
                'file' => [
                    'name' => 'enrolments_sample.csv',
                    'tmp_name' => $samplePath,
                    'error' => UPLOAD_ERR_OK,
                    'size' => (int) filesize($samplePath),
                ],
            ],
        ));

        self::assertSame(200, $previewRes->status, $previewRes->body);
        $previewData = json_decode($previewRes->body, true, 512, JSON_THROW_ON_ERROR);
        $previewId = (string) $previewData['preview_id'];
        self::assertSame(36, $previewData['summary']['total_rows']);
        self::assertSame(32, $previewData['summary']['created']);
        self::assertTrue($previewData['has_rejects']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // 2. Filter preview rows by action=conflict
        $filterRes = $this->router->handle(new Request(
            method: 'GET',
            path: '/api/imports/' . $previewId . '/rows',
            query: ['action' => 'conflict'],
        ));
        self::assertSame(200, $filterRes->status);
        $filterData = json_decode($filterRes->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $filterData['filtered_total']);

        // 3. Apply previewed import
        $applyRes = $this->router->handle(new Request(
            method: 'POST',
            path: '/api/imports/' . $previewId . '/apply',
        ));
        self::assertSame(200, $applyRes->status);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // 4. Applying same preview twice returns 409
        $doubleApplyRes = $this->router->handle(new Request(
            method: 'POST',
            path: '/api/imports/' . $previewId . '/apply',
        ));
        self::assertSame(409, $doubleApplyRes->status);

        // 5. Download rejects.csv
        $rejectsRes = $this->router->handle(new Request(
            method: 'GET',
            path: '/api/imports/' . $previewId . '/rejects',
        ));
        self::assertSame(200, $rejectsRes->status);
        self::assertNotNull($rejectsRes->filePath);
        $rejectLines = file($rejectsRes->filePath, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($rejectLines);
        self::assertCount(5, $rejectLines);
    }
}
