<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use Throwable;

final class Application
{
    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private readonly mixed $stdout = STDOUT,
        private readonly mixed $stderr = STDERR,
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;

        if ($command === null || $command === '--help' || $command === '-h') {
            $this->writeHelp();
            return 0;
        }

        return match ($command) {
            'create-schema' => $this->handleCreateSchema(array_slice($argv, 2)),
            'import' => $this->handleNotImplementedImport(),
            default => $this->fail(sprintf("Unknown command: %s\n", $command), 2),
        };
    }

    /**
     * @param list<string> $args
     */
    private function handleCreateSchema(array $args): int
    {
        if ($args !== []) {
            return $this->fail("Usage: php bin/sync create-schema\n", 2);
        }

        try {
            $config = DatabaseConfig::fromEnvironment();
            $pdo = ConnectionFactory::create($config);
            (new SchemaManager($pdo))->createSchema();
        } catch (Throwable $e) {
            return $this->fail(sprintf("Error creating schema: %s\n", $e->getMessage()), 1);
        }

        fwrite($this->stdout, "Schema created successfully.\n");
        return 0;
    }

    private function handleNotImplementedImport(): int
    {
        return $this->fail("The import command is not implemented yet.\n", 1);
    }

    private function writeHelp(): void
    {
        $help = <<<'TEXT'
        Usage:
          php bin/sync create-schema
          php bin/sync import --file <csv> [--dry-run] [--format=json|text]

        TEXT;

        fwrite($this->stdout, $help);
    }

    private function fail(string $message, int $code): int
    {
        fwrite($this->stderr, $message);
        return $code;
    }
}
