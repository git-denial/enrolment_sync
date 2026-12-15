<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use PDO;
use Throwable;

final class ImportEngine
{
    private const int ADVISORY_LOCK_ID = 74839201;
    private const int INSERT_BATCH_SIZE = 1000;
    private const int STREAM_CHUNK_SIZE = 2000;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CsvReader $csvReader,
        private readonly RowValidator $validator,
    ) {
    }

    /**
     * @param ?callable(ClassifiedRow): void $onRow
     */
    public function execute(
        string $csvPath,
        bool $dryRun,
        ?callable $onRow = null,
        ?string $rejectsCsvPath = null,
    ): ImportSummary {
        $this->assertSchemaExists();
        $stream = $this->csvReader->stream($csvPath);

        $this->pdo->beginTransaction();
        try {
            if (!$dryRun) {
                $stmt = $this->pdo->prepare('SELECT pg_advisory_xact_lock(:lock_id)');
                $stmt->execute([':lock_id' => self::ADVISORY_LOCK_ID]);
            }

            $this->createStagingTables();
            $totalRows = $this->loadCsvIntoStaging($stream['rows']);
            $this->classifyStagingRows();

            $summary = $this->fetchSummary($totalRows, $dryRun);

            if ($onRow !== null) {
                $this->streamClassifiedRows($onRow);
            }

            if ($rejectsCsvPath !== null) {
                $this->writeRejectsCsv($csvPath, $stream['headers'], $rejectsCsvPath);
            }

            if ($dryRun) {
                $this->pdo->rollBack();
                return $summary;
            }

            $this->applyChanges($csvPath, $summary);
            $this->pdo->commit();

            return $summary;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function preview(
        string $csvPath,
        ?string $actionFilter = null,
        ?string $reasonFilter = null,
        ?string $searchQuery = null,
        int $limit = 100,
        int $offset = 0,
        ?string $rejectsCsvPath = null,
    ): PreviewPage {
        $this->assertSchemaExists();
        $stream = $this->csvReader->stream($csvPath);

        $safeLimit = max(1, min(500, $limit));
        $safeOffset = max(0, $offset);

        $this->pdo->beginTransaction();
        try {
            $this->createStagingTables();
            $totalRows = $this->loadCsvIntoStaging($stream['rows']);
            $this->classifyStagingRows();

            $summary = $this->fetchSummary($totalRows, true);

            if ($rejectsCsvPath !== null) {
                $this->writeRejectsCsv($csvPath, $stream['headers'], $rejectsCsvPath);
            }

            $page = $this->queryPreviewPage(
                $summary,
                $actionFilter,
                $reasonFilter,
                $searchQuery,
                $safeLimit,
                $safeOffset,
            );

            $this->pdo->rollBack();

            return $page;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function assertSchemaExists(): void
    {
        $table = $this->pdo->query("SELECT to_regclass('public.enrolments')")->fetchColumn();
        if ($table === false || $table === null) {
            throw new ImportException(
                'Database schema is not initialized. Run "php bin/sync create-schema" first.',
            );
        }
    }

    private function createStagingTables(): void
    {
        $this->pdo->exec(
            <<<'SQL'
            CREATE TEMP TABLE _staging_enrolments (
                line_no INTEGER PRIMARY KEY,
                email VARCHAR(320) NOT NULL,
                first_name VARCHAR(255) NOT NULL,
                last_name VARCHAR(255) NOT NULL,
                course_code VARCHAR(64) NOT NULL,
                role VARCHAR(32) NOT NULL,
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL,
                status VARCHAR(32) NOT NULL,
                source_updated_at TIMESTAMPTZ NOT NULL,
                notes TEXT NULL
            ) ON COMMIT DROP
            SQL,
        );

        $this->pdo->exec(
            <<<'SQL'
            CREATE TEMP TABLE _staging_invalid (
                line_no INTEGER PRIMARY KEY,
                reason VARCHAR(64) NOT NULL,
                error_detail TEXT NOT NULL,
                email_hint TEXT NOT NULL,
                first_name_hint TEXT NOT NULL,
                last_name_hint TEXT NOT NULL,
                course_code_hint TEXT NOT NULL,
                role_hint TEXT NOT NULL,
                status_hint TEXT NOT NULL
            ) ON COMMIT DROP
            SQL,
        );

        $this->pdo->exec(
            <<<'SQL'
            CREATE TEMP TABLE _staging_classified (
                line_no INTEGER PRIMARY KEY,
                action VARCHAR(32) NOT NULL,
                reason VARCHAR(64) NOT NULL,
                error_detail TEXT NULL
            ) ON COMMIT DROP
            SQL,
        );
    }

    /**
     * @param iterable<array{line: int, raw: list<string>, mapped: array<string, string>}> $rows
     */
    private function loadCsvIntoStaging(iterable $rows): int
    {
        $validBatch = [];
        $invalidBatch = [];
        $totalRows = 0;

        foreach ($rows as $row) {
            $totalRows++;
            $validation = $this->validator->validate($row['mapped']);

            if ($validation->valid && $validation->enrolment !== null) {
                $validBatch[] = [
                    'line_no' => $row['line'],
                    'enrolment' => $validation->enrolment,
                ];
                if (count($validBatch) >= self::INSERT_BATCH_SIZE) {
                    $this->flushValidBatch($validBatch);
                    $validBatch = [];
                }
            } else {
                $mapped = $row['mapped'];
                $invalidBatch[] = [
                    'line_no' => $row['line'],
                    'reason' => ($validation->reason ?? ReasonCode::MissingField)->value,
                    'error_detail' => implode('; ', $validation->errors),
                    'email_hint' => $this->truncatePreviewField(trim($mapped['email'] ?? ''), 320),
                    'first_name_hint' => $this->truncatePreviewField(trim($mapped['first_name'] ?? ''), 255),
                    'last_name_hint' => $this->truncatePreviewField(trim($mapped['last_name'] ?? ''), 255),
                    'course_code_hint' => $this->truncatePreviewField(trim($mapped['course_code'] ?? ''), 64),
                    'role_hint' => $this->truncatePreviewField(trim($mapped['role'] ?? ''), 64),
                    'status_hint' => $this->truncatePreviewField(trim($mapped['status'] ?? ''), 64),
                ];
                if (count($invalidBatch) >= self::INSERT_BATCH_SIZE) {
                    $this->flushInvalidBatch($invalidBatch);
                    $invalidBatch = [];
                }
            }
        }

        if ($validBatch !== []) {
            $this->flushValidBatch($validBatch);
        }

        if ($invalidBatch !== []) {
            $this->flushInvalidBatch($invalidBatch);
        }

        $this->pdo->exec(
            'CREATE INDEX idx_staging_enrolments_key ON _staging_enrolments (email, course_code, role)',
        );

        return $totalRows;
    }

    /**
     * @param list<array{line_no: int, enrolment: NormalisedEnrolment}> $batch
     */
    private function flushValidBatch(array $batch): void
    {
        $placeholders = [];
        $params = [];

        foreach ($batch as $item) {
            $e = $item['enrolment'];
            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $params[] = $item['line_no'];
            $params[] = $e->email;
            $params[] = $e->firstName;
            $params[] = $e->lastName;
            $params[] = $e->courseCode;
            $params[] = $e->role;
            $params[] = $e->startsAt->format('Y-m-d H:i:sP');
            $params[] = $e->endsAt->format('Y-m-d H:i:sP');
            $params[] = $e->status;
            $params[] = $e->sourceUpdatedAt->format('Y-m-d H:i:sP');
            $params[] = $e->notes;
        }

        $sql = sprintf(
            'INSERT INTO _staging_enrolments (
                line_no, email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, notes
            ) VALUES %s',
            implode(', ', $placeholders),
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * @param list<array{
     *     line_no: int,
     *     reason: string,
     *     error_detail: string,
     *     email_hint: string,
     *     first_name_hint: string,
     *     last_name_hint: string,
     *     course_code_hint: string,
     *     role_hint: string,
     *     status_hint: string
     * }> $batch
     */
    private function flushInvalidBatch(array $batch): void
    {
        $placeholders = [];
        $params = [];

        foreach ($batch as $item) {
            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $params[] = $item['line_no'];
            $params[] = $item['reason'];
            $params[] = $item['error_detail'];
            $params[] = $item['email_hint'];
            $params[] = $item['first_name_hint'];
            $params[] = $item['last_name_hint'];
            $params[] = $item['course_code_hint'];
            $params[] = $item['role_hint'];
            $params[] = $item['status_hint'];
        }

        $sql = sprintf(
            'INSERT INTO _staging_invalid (
                line_no, reason, error_detail, email_hint, first_name_hint,
                last_name_hint, course_code_hint, role_hint, status_hint
            ) VALUES %s',
            implode(', ', $placeholders),
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function classifyStagingRows(): void
    {
        $this->pdo->exec(
            <<<'SQL'
            INSERT INTO _staging_classified (line_no, action, reason, error_detail)
            SELECT line_no, 'skip', reason, error_detail
            FROM _staging_invalid
            SQL,
        );

        $this->pdo->exec(
            <<<'SQL'
            WITH first_per_role AS (
                SELECT
                    email,
                    course_code,
                    role,
                    MIN(line_no) AS first_line_no
                FROM _staging_enrolments
                GROUP BY email, course_code, role
            ),
            deduped AS (
                SELECT
                    s.*,
                    f.first_line_no,
                    first_row.source_updated_at AS first_source_updated_at,
                    (s.line_no = f.first_line_no) AS is_first_occurrence
                FROM _staging_enrolments s
                JOIN first_per_role f
                    ON f.email = s.email
                   AND f.course_code = s.course_code
                   AND f.role = s.role
                JOIN _staging_enrolments first_row
                    ON first_row.line_no = f.first_line_no
            ),
            role_counts AS (
                SELECT
                    email,
                    course_code,
                    COUNT(*) AS distinct_roles
                FROM deduped
                WHERE is_first_occurrence
                GROUP BY email, course_code
            )
            INSERT INTO _staging_classified (line_no, action, reason, error_detail)
            SELECT
                d.line_no,
                CASE
                    WHEN NOT d.is_first_occurrence THEN 'skip'
                    WHEN rc.distinct_roles > 1 THEN 'conflict'
                    WHEN e.id IS NULL THEN 'create'
                    WHEN d.source_updated_at < e.source_updated_at THEN 'skip'
                    WHEN e.first_name IS DISTINCT FROM d.first_name
                      OR e.last_name IS DISTINCT FROM d.last_name
                      OR e.role IS DISTINCT FROM d.role
                      OR e.starts_at IS DISTINCT FROM d.starts_at
                      OR e.ends_at IS DISTINCT FROM d.ends_at
                      OR e.status IS DISTINCT FROM d.status
                      OR e.notes IS DISTINCT FROM d.notes
                    THEN 'update'
                    ELSE 'unchanged'
                END AS action,
                CASE
                    WHEN NOT d.is_first_occurrence THEN
                        CASE
                            WHEN d.source_updated_at < d.first_source_updated_at THEN 'stale_source'
                            ELSE 'duplicate_in_file'
                        END
                    WHEN rc.distinct_roles > 1 THEN 'role_conflict_in_file'
                    WHEN e.id IS NULL THEN 'ok'
                    WHEN d.source_updated_at < e.source_updated_at THEN 'stale_source'
                    ELSE 'ok'
                END AS reason,
                CASE
                    WHEN NOT d.is_first_occurrence THEN
                        CASE
                            WHEN d.source_updated_at < d.first_source_updated_at
                                THEN 'Older duplicate of line ' || d.first_line_no
                            ELSE 'Duplicate of line ' || d.first_line_no
                        END
                    WHEN rc.distinct_roles > 1
                        THEN 'Conflicting roles in file for ' || d.email || ' in ' || d.course_code
                    WHEN e.id IS NOT NULL AND d.source_updated_at < e.source_updated_at
                        THEN 'Older than stored record'
                    ELSE NULL
                END AS error_detail
            FROM deduped d
            JOIN role_counts rc
                ON rc.email = d.email
               AND rc.course_code = d.course_code
            LEFT JOIN enrolments e
                ON e.email = d.email
               AND e.course_code = d.course_code
            SQL,
        );
    }

    private function fetchSummary(int $totalRows, bool $dryRun): ImportSummary
    {
        $row = $this->pdo->query(
            <<<'SQL'
            SELECT
                COUNT(*) FILTER (WHERE action = 'create') AS created_count,
                COUNT(*) FILTER (WHERE action = 'update') AS updated_count,
                COUNT(*) FILTER (WHERE action = 'unchanged') AS unchanged_count,
                COUNT(*) FILTER (WHERE action = 'skip') AS skipped_count,
                COUNT(*) FILTER (WHERE action = 'conflict') AS conflict_count
            FROM _staging_classified
            SQL,
        )->fetch();

        return new ImportSummary(
            totalRows: $totalRows,
            created: (int) ($row['created_count'] ?? 0),
            updated: (int) ($row['updated_count'] ?? 0),
            unchanged: (int) ($row['unchanged_count'] ?? 0),
            skipped: (int) ($row['skipped_count'] ?? 0),
            conflict: (int) ($row['conflict_count'] ?? 0),
            dryRun: $dryRun,
        );
    }

    private function queryPreviewPage(
        ImportSummary $summary,
        ?string $actionFilter,
        ?string $reasonFilter,
        ?string $searchQuery,
        int $limit,
        int $offset,
    ): PreviewPage {
        $conditions = [];
        $params = [];

        $action = $actionFilter !== null ? trim($actionFilter) : '';
        if ($action !== '' && $action !== 'all') {
            $conditions[] = 'c.action = :action';
            $params[':action'] = $action;
        }

        $reason = $reasonFilter !== null ? trim($reasonFilter) : '';
        if ($reason !== '' && $reason !== 'all') {
            $conditions[] = 'c.reason = :reason';
            $params[':reason'] = $reason;
        }

        $search = $searchQuery !== null ? trim($searchQuery) : '';
        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $conditions[] = "(COALESCE(s.email, i.email_hint, '') ILIKE :q ESCAPE '!' "
                . "OR COALESCE(s.first_name, i.first_name_hint, '') ILIKE :q ESCAPE '!' "
                . "OR COALESCE(s.last_name, i.last_name_hint, '') ILIKE :q ESCAPE '!' "
                . "OR COALESCE(s.course_code, i.course_code_hint, '') ILIKE :q ESCAPE '!')";
            $params[':q'] = '%' . $escaped . '%';
        }

        $where = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $joins = 'FROM _staging_classified c '
            . 'LEFT JOIN _staging_enrolments s ON s.line_no = c.line_no '
            . 'LEFT JOIN _staging_invalid i ON i.line_no = c.line_no';

        if ($conditions === []) {
            $filteredTotal = $summary->totalRows;
        } else {
            $countStmt = $this->pdo->prepare('SELECT COUNT(*) ' . $joins . ' ' . $where);
            $countStmt->execute($params);
            $filteredTotal = (int) $countStmt->fetchColumn();
        }

        $sql = sprintf(
            "SELECT
                c.line_no,
                c.action,
                c.reason,
                c.error_detail,
                COALESCE(s.email, i.email_hint, '') AS email,
                COALESCE(s.first_name, i.first_name_hint, '') AS first_name,
                COALESCE(s.last_name, i.last_name_hint, '') AS last_name,
                COALESCE(s.course_code, i.course_code_hint, '') AS course_code,
                COALESCE(s.role, i.role_hint, '') AS role,
                COALESCE(s.status, i.status_hint, '') AS status
            %s %s
            ORDER BY c.line_no ASC
            LIMIT :limit OFFSET :offset",
            $joins,
            $where,
        );

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[] = [
                'line' => (int) $row['line_no'],
                'action' => (string) $row['action'],
                'reason' => (string) $row['reason'],
                'error_detail' => $row['error_detail'] !== null ? (string) $row['error_detail'] : null,
                'email' => (string) $row['email'],
                'first_name' => (string) $row['first_name'],
                'last_name' => (string) $row['last_name'],
                'course_code' => (string) $row['course_code'],
                'role' => (string) $row['role'],
                'status' => (string) $row['status'],
            ];
        }

        return new PreviewPage(
            summary: $summary,
            filteredTotal: $filteredTotal,
            limit: $limit,
            offset: $offset,
            rows: $rows,
        );
    }

    /**
     * @param callable(ClassifiedRow): void $onRow
     */
    private function streamClassifiedRows(callable $onRow): void
    {
        $stmt = $this->pdo->prepare(
            <<<'SQL'
            SELECT line_no, action, reason, error_detail
            FROM _staging_classified
            WHERE line_no > :last_line
            ORDER BY line_no ASC
            LIMIT :batch_limit
            SQL,
        );

        $lastLine = 0;
        while (true) {
            $stmt->bindValue(':last_line', $lastLine, PDO::PARAM_INT);
            $stmt->bindValue(':batch_limit', self::STREAM_CHUNK_SIZE, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll();
            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $lastLine = (int) $row['line_no'];
                $onRow(new ClassifiedRow(
                    line: $lastLine,
                    action: RowAction::from((string) $row['action']),
                    reason: ReasonCode::from((string) $row['reason']),
                    errorDetail: $row['error_detail'] !== null ? (string) $row['error_detail'] : null,
                ));
            }
        }
    }

    /**
     * @param list<string> $headers
     */
    private function writeRejectsCsv(string $csvPath, array $headers, string $rejectsCsvPath): void
    {
        $out = fopen($rejectsCsvPath, 'wb');
        if ($out === false) {
            throw new ImportException(sprintf('Cannot open rejects file for writing: %s', $rejectsCsvPath));
        }

        try {
            fputcsv($out, array_merge($headers, ['action', 'reason', 'error_detail']), ',', '"', '\\');

            $stmt = $this->pdo->prepare(
                <<<'SQL'
                SELECT line_no, action, reason, error_detail
                FROM _staging_classified
                WHERE action IN ('skip', 'conflict') AND line_no > :last_line
                ORDER BY line_no ASC
                LIMIT :batch_limit
                SQL,
            );

            $csvStream = $this->csvReader->stream($csvPath);
            $csvIterator = $csvStream['rows'];

            $lastLine = 0;
            while (true) {
                $stmt->bindValue(':last_line', $lastLine, PDO::PARAM_INT);
                $stmt->bindValue(':batch_limit', self::STREAM_CHUNK_SIZE, PDO::PARAM_INT);
                $stmt->execute();

                $rejects = $stmt->fetchAll();
                if ($rejects === []) {
                    break;
                }

                $rejectMap = [];
                foreach ($rejects as $reject) {
                    $lineNo = (int) $reject['line_no'];
                    $lastLine = $lineNo;
                    $rejectMap[$lineNo] = $reject;
                }

                while ($csvIterator->valid()) {
                    $current = $csvIterator->current();
                    $currentLine = $current['line'];
                    $csvIterator->next();

                    if (isset($rejectMap[$currentLine])) {
                        $r = $rejectMap[$currentLine];
                        $paddedRaw = array_pad($current['raw'], count($headers), '');
                        $paddedRaw = array_slice($paddedRaw, 0, count($headers));
                        fputcsv(
                            $out,
                            array_merge(
                                $paddedRaw,
                                [
                                    (string) $r['action'],
                                    (string) $r['reason'],
                                    (string) ($r['error_detail'] ?? ''),
                                ],
                            ),
                            ',',
                            '"',
                            '\\',
                        );
                    }

                    if ($currentLine >= $lastLine) {
                        break;
                    }
                }
            }
        } finally {
            fclose($out);
        }
    }

    private function applyChanges(string $csvPath, ImportSummary $summary): void
    {
        $this->pdo->exec(
            <<<'SQL'
            INSERT INTO enrolments (
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, notes
            )
            SELECT
                s.email, s.first_name, s.last_name, s.course_code, s.role,
                s.starts_at, s.ends_at, s.status, s.source_updated_at, s.notes
            FROM _staging_enrolments s
            JOIN _staging_classified c ON c.line_no = s.line_no
            WHERE c.action IN ('create', 'update')
            ON CONFLICT (email, course_code) DO UPDATE SET
                first_name = EXCLUDED.first_name,
                last_name = EXCLUDED.last_name,
                role = EXCLUDED.role,
                starts_at = EXCLUDED.starts_at,
                ends_at = EXCLUDED.ends_at,
                status = EXCLUDED.status,
                source_updated_at = EXCLUDED.source_updated_at,
                notes = EXCLUDED.notes,
                updated_at = NOW()
            SQL,
        );

        $stmt = $this->pdo->prepare(
            <<<'SQL'
            INSERT INTO import_runs (
                source_name, total_rows, created_count, updated_count,
                unchanged_count, skipped_count, conflict_count
            ) VALUES (
                :source_name, :total_rows, :created_count, :updated_count,
                :unchanged_count, :skipped_count, :conflict_count
            )
            SQL,
        );

        $stmt->execute([
            ':source_name' => basename($csvPath),
            ':total_rows' => $summary->totalRows,
            ':created_count' => $summary->created,
            ':updated_count' => $summary->updated,
            ':unchanged_count' => $summary->unchanged,
            ':skipped_count' => $summary->skipped,
            ':conflict_count' => $summary->conflict,
        ]);
    }

    private function truncatePreviewField(string $value, int $maxLength): string
    {
        return mb_substr($value, 0, $maxLength, 'UTF-8');
    }
}
