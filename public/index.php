<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Http\ApiRouter;
use EnrolmentSync\Http\PreviewStorage;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Import\AucklandTimeParser;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\FieldNormaliser;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\RowValidator;

$corsEnv = $_ENV['CORS_ORIGIN'] ?? getenv('CORS_ORIGIN');
$corsOrigin = is_string($corsEnv) && $corsEnv !== '' ? $corsEnv : '*';

try {
    $request = Request::fromGlobals();

    if ($request->method === 'GET' && ($request->path === '/' || $request->path === '/api/health')) {
        Response::json(200, ['status' => 'ok'])->send($corsOrigin);
        exit;
    }

    $uploadDirEnv = $_ENV['UPLOAD_DIR'] ?? getenv('UPLOAD_DIR');
    $uploadDir = is_string($uploadDirEnv) && $uploadDirEnv !== ''
        ? $uploadDirEnv
        : sys_get_temp_dir() . '/enrolment-sync-previews';

    $pdo = ConnectionFactory::create(DatabaseConfig::fromEnvironment());
    $router = new ApiRouter(
        $pdo,
        new ImportEngine(
            $pdo,
            new CsvReader(),
            new RowValidator(new FieldNormaliser(), new AucklandTimeParser()),
        ),
        new PreviewStorage($uploadDir),
    );

    $router->handle($request)->send($corsOrigin);
} catch (Throwable $e) {
    Response::json(500, ['error' => 'Internal server error: ' . $e->getMessage()])->send($corsOrigin);
}
