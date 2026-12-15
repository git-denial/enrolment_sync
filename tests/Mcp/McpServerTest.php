<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Mcp;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Import\AucklandTimeParser;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\FieldNormaliser;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Mcp\ApprovalTokenStore;
use EnrolmentSync\Mcp\McpServer;
use PDO;
use PHPUnit\Framework\TestCase;

final class McpServerTest extends TestCase
{
    private PDO $pdo;
    private string $tokenDir;
    private McpServer $server;

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DatabaseConfig::fromEnvironment());
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments, import_runs RESTART IDENTITY');

        $this->tokenDir = sys_get_temp_dir() . '/enrolment-sync-mcp-test-' . bin2hex(random_bytes(6));
        $engine = new ImportEngine(
            $this->pdo,
            new CsvReader(),
            new RowValidator(new FieldNormaliser(), new AucklandTimeParser()),
        );
        $this->server = new McpServer($engine, new ApprovalTokenStore($this->tokenDir));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tokenDir)) {
            foreach (glob($this->tokenDir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->tokenDir);
        }
    }

    public function testApplyRefusesWithoutValidPreviewTokenAndSucceedsWithOne(): void
    {
        $samplePath = __DIR__ . '/../../sample/enrolments_sample.csv';

        $refused = $this->server->handleLine(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'apply_import',
                'arguments' => ['file_path' => $samplePath, 'approval_token' => 'missing'],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertIsArray($refused);
        self::assertTrue($refused['result']['isError']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        $preview = $this->server->handleLine(json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'preview_import',
                'arguments' => ['file_path' => $samplePath],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertIsArray($preview);
        $payload = json_decode((string) $preview['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $token = (string) $payload['approval_token'];

        $applied = $this->server->handleLine(json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'apply_import',
                'arguments' => ['file_path' => $samplePath, 'approval_token' => $token],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertIsArray($applied);
        self::assertArrayNotHasKey('isError', $applied['result']);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }
}
