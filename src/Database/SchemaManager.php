<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class SchemaManager
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createSchema(): void
    {
        $statements = [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                id BIGSERIAL PRIMARY KEY,
                email VARCHAR(320) NOT NULL,
                first_name VARCHAR(255) NOT NULL,
                last_name VARCHAR(255) NOT NULL,
                course_code VARCHAR(64) NOT NULL,
                role VARCHAR(32) NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL,
                status VARCHAR(32) NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at TIMESTAMPTZ NOT NULL,
                notes TEXT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                CONSTRAINT uq_enrolments_email_course UNIQUE (email, course_code),
                CONSTRAINT chk_enrolments_dates CHECK (ends_at >= starts_at)
            )
            SQL,
            <<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_enrolments_course_code
                ON enrolments (course_code)
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS import_runs (
                id BIGSERIAL PRIMARY KEY,
                source_name VARCHAR(255) NOT NULL,
                total_rows INTEGER NOT NULL DEFAULT 0,
                created_count INTEGER NOT NULL DEFAULT 0,
                updated_count INTEGER NOT NULL DEFAULT 0,
                unchanged_count INTEGER NOT NULL DEFAULT 0,
                skipped_count INTEGER NOT NULL DEFAULT 0,
                conflict_count INTEGER NOT NULL DEFAULT 0,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
            SQL,
        ];

        $this->pdo->beginTransaction();
        try {
            foreach ($statements as $sql) {
                $this->pdo->exec($sql);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
