<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\ImportException;
use PDO;
use Throwable;

final class ApiRouter
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ImportEngine $engine,
        private readonly PreviewStorage $storage,
    ) {
    }

    public function handle(Request $request): Response
    {
        if ($request->method === 'OPTIONS') {
            return new Response(204, []);
        }

        try {
            if ($request->method === 'GET' && ($request->path === '/' || $request->path === '/api/health')) {
                return Response::json(200, ['status' => 'ok']);
            }

            if ($request->method === 'POST' && $request->path === '/api/imports/preview') {
                return $this->handlePreviewUpload($request);
            }

            if (preg_match('#^/api/imports/([a-f0-9]{32})/rows$#', $request->path, $m) === 1) {
                if ($request->method === 'GET') {
                    return $this->handlePreviewRows($m[1], $request);
                }
            }

            if (preg_match('#^/api/imports/([a-f0-9]{32})/apply$#', $request->path, $m) === 1) {
                if ($request->method === 'POST') {
                    return $this->handleApply($m[1]);
                }
            }

            if (preg_match('#^/api/imports/([a-f0-9]{32})/rejects$#', $request->path, $m) === 1) {
                if ($request->method === 'GET') {
                    return $this->handleDownloadRejects($m[1]);
                }
            }

            if ($request->method === 'GET' && $request->path === '/api/enrolments') {
                return $this->handleListEnrolments($request);
            }

            if ($request->method === 'GET' && $request->path === '/api/import-runs') {
                return $this->handleListImportRuns();
            }

            return Response::json(404, ['error' => 'Not found']);
        } catch (ImportException $e) {
            return Response::json(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            return Response::json(500, ['error' => 'Internal server error: ' . $e->getMessage()]);
        }
    }

    private function handlePreviewUpload(Request $request): Response
    {
        $file = $request->files['file'] ?? null;
        if ($file === null) {
            return Response::json(400, ['error' => 'Missing multipart file field "file".']);
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            return Response::json(400, ['error' => $this->uploadErrorMessage($file['error'])]);
        }

        if ($file['tmp_name'] === '' || !is_file($file['tmp_name'])) {
            return Response::json(400, ['error' => 'Uploaded temporary file is missing.']);
        }

        $record = $this->storage->createFromUpload($file['tmp_name'], $file['name']);

        try {
            $limit = (int) ($request->query['limit'] ?? 100);
            $offset = (int) ($request->query['offset'] ?? 0);
            $page = $this->engine->preview(
                csvPath: $record['csv_path'],
                actionFilter: $request->query['action'] ?? null,
                reasonFilter: $request->query['reason'] ?? null,
                searchQuery: $request->query['q'] ?? null,
                limit: $limit,
                offset: $offset,
                rejectsCsvPath: $record['rejects_path'],
            );
        } catch (Throwable $e) {
            $this->storage->delete($record['id']);
            throw $e;
        }

        return Response::json(200, array_merge(
            [
                'preview_id' => $record['id'],
                'filename' => $record['filename'],
                'applied' => false,
                'has_rejects' => ($page->summary->skipped + $page->summary->conflict) > 0,
            ],
            $page->toArray(),
        ));
    }

    private function handlePreviewRows(string $id, Request $request): Response
    {
        $record = $this->storage->find($id);
        if ($record === null) {
            return Response::json(404, ['error' => 'Preview session not found.']);
        }

        $limit = (int) ($request->query['limit'] ?? 100);
        $offset = (int) ($request->query['offset'] ?? 0);
        $page = $this->engine->preview(
            csvPath: $record['csv_path'],
            actionFilter: $request->query['action'] ?? null,
            reasonFilter: $request->query['reason'] ?? null,
            searchQuery: $request->query['q'] ?? null,
            limit: $limit,
            offset: $offset,
        );

        return Response::json(200, array_merge(
            [
                'preview_id' => $record['id'],
                'filename' => $record['filename'],
                'applied' => $record['applied'],
                'has_rejects' => ($page->summary->skipped + $page->summary->conflict) > 0,
            ],
            $page->toArray(),
        ));
    }

    private function handleApply(string $id): Response
    {
        $record = $this->storage->find($id);
        if ($record === null) {
            return Response::json(404, ['error' => 'Preview session not found.']);
        }

        if ($record['applied']) {
            return Response::json(409, ['error' => 'This preview has already been applied.']);
        }

        $summary = $this->engine->execute(
            csvPath: $record['csv_path'],
            dryRun: false,
            rejectsCsvPath: $record['rejects_path'],
        );

        $this->storage->markApplied($id);

        return Response::json(200, [
            'preview_id' => $id,
            'filename' => $record['filename'],
            'applied' => true,
            'has_rejects' => ($summary->skipped + $summary->conflict) > 0,
            'summary' => $summary->toArray(),
        ]);
    }

    private function handleDownloadRejects(string $id): Response
    {
        $record = $this->storage->find($id);
        if ($record === null || !is_file($record['rejects_path'])) {
            return Response::json(404, ['error' => 'Rejects file not found.']);
        }

        return Response::fileDownload($record['rejects_path'], 'rejects.csv', 'text/csv; charset=utf-8');
    }

    private function handleListEnrolments(Request $request): Response
    {
        $limit = max(1, min(200, (int) ($request->query['limit'] ?? 50)));
        $offset = max(0, (int) ($request->query['offset'] ?? 0));
        $search = trim($request->query['q'] ?? '');

        $where = '';
        $params = [];
        if ($search !== '') {
            $where = 'WHERE email ILIKE :q OR course_code ILIKE :q OR first_name ILIKE :q OR last_name ILIKE :q';
            $params[':q'] = '%' . $search . '%';
        }

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM enrolments ' . $where);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(sprintf(
            'SELECT id, email, first_name, last_name, course_code, role,
                    starts_at, ends_at, status, source_updated_at, notes, updated_at
             FROM enrolments %s
             ORDER BY updated_at DESC, id DESC
             LIMIT :limit OFFSET :offset',
            $where,
        ));
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return Response::json(200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $stmt->fetchAll(),
        ]);
    }

    private function handleListImportRuns(): Response
    {
        $rows = $this->pdo->query(
            'SELECT id, source_name, total_rows, created_count, updated_count,
                    unchanged_count, skipped_count, conflict_count, created_at
             FROM import_runs
             ORDER BY id DESC
             LIMIT 20',
        )->fetchAll();

        return Response::json(200, ['runs' => $rows]);
    }

    private function uploadErrorMessage(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds maximum allowed size.',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            default => sprintf('File upload failed with error code %d.', $errorCode),
        };
    }
}
