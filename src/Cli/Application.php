<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Import\AucklandTimeParser;
use EnrolmentSync\Import\ClassifiedRow;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\FieldNormaliser;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\RowAction;
use EnrolmentSync\Import\RowValidator;
use InvalidArgumentException;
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
            'import' => $this->handleImport(array_slice($argv, 2)),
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
            $pdo = ConnectionFactory::create(DatabaseConfig::fromEnvironment());
            (new SchemaManager($pdo))->createSchema();
        } catch (Throwable $e) {
            return $this->fail(sprintf("Error creating schema: %s\n", $e->getMessage()), 1);
        }

        fwrite($this->stdout, "Schema created successfully.\n");
        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function handleImport(array $args): int
    {
        try {
            $options = $this->parseImportArgs($args);
        } catch (InvalidArgumentException $e) {
            return $this->fail(sprintf("Invalid arguments: %s\n", $e->getMessage()), 2);
        }

        try {
            $pdo = ConnectionFactory::create(DatabaseConfig::fromEnvironment());
            $engine = new ImportEngine(
                $pdo,
                new CsvReader(),
                new RowValidator(new FieldNormaliser(), new AucklandTimeParser()),
            );

            if ($options['format'] === 'json') {
                return $this->runJsonImport($engine, $options['file'], $options['dry_run']);
            }

            return $this->runTextImport($engine, $options['file'], $options['dry_run']);
        } catch (Throwable $e) {
            return $this->fail(sprintf("Import failed: %s\n", $e->getMessage()), 1);
        }
    }

    private function runJsonImport(ImportEngine $engine, string $file, bool $dryRun): int
    {
        $first = true;
        fwrite($this->stdout, '{"rows":[');

        $summary = $engine->execute(
            $file,
            $dryRun,
            function (ClassifiedRow $row) use (&$first): void {
                if (!$first) {
                    fwrite($this->stdout, ',');
                }
                $first = false;
                fwrite($this->stdout, json_encode($row->toDryRunArray(), JSON_THROW_ON_ERROR));
            },
        );

        if ($dryRun) {
            fwrite($this->stdout, "]}\n");
            return 0;
        }

        fwrite(
            $this->stdout,
            sprintf("],\"summary\":%s}\n", json_encode($summary->toArray(), JSON_THROW_ON_ERROR)),
        );
        return 0;
    }

    private function runTextImport(ImportEngine $engine, string $file, bool $dryRun): int
    {
        $flagged = [];
        $summary = $engine->execute(
            $file,
            $dryRun,
            static function (ClassifiedRow $row) use (&$flagged): void {
                if ($row->action === RowAction::Skip || $row->action === RowAction::Conflict) {
                    if (count($flagged) < 50) {
                        $flagged[] = $row;
                    }
                }
            },
        );

        $mode = $dryRun ? 'DRY RUN' : 'APPLIED';
        fwrite(
            $this->stdout,
            sprintf(
                "[%s] total=%d created=%d updated=%d unchanged=%d skipped=%d conflict=%d\n",
                $mode,
                $summary->totalRows,
                $summary->created,
                $summary->updated,
                $summary->unchanged,
                $summary->skipped,
                $summary->conflict,
            ),
        );

        foreach ($flagged as $row) {
            fwrite(
                $this->stdout,
                sprintf(
                    "  line %d: %s (%s)%s\n",
                    $row->line,
                    $row->action->value,
                    $row->reason->value,
                    $row->errorDetail !== null ? ' - ' . $row->errorDetail : '',
                ),
            );
        }

        return 0;
    }

    /**
     * @param list<string> $args
     * @return array{file: string, dry_run: bool, format: string}
     */
    private function parseImportArgs(array $args): array
    {
        $file = null;
        $dryRun = false;
        $format = 'text';

        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];

            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }

            if ($arg === '--file') {
                $i++;
                if ($i >= $count || $args[$i] === '') {
                    throw new InvalidArgumentException('Missing value for --file.');
                }
                $file = $args[$i];
                continue;
            }

            if (str_starts_with($arg, '--file=')) {
                $file = substr($arg, 7);
                if ($file === '') {
                    throw new InvalidArgumentException('Missing value for --file.');
                }
                continue;
            }

            if ($arg === '--format') {
                $i++;
                if ($i >= $count) {
                    throw new InvalidArgumentException('Missing value for --format.');
                }
                $format = $args[$i];
                continue;
            }

            if (str_starts_with($arg, '--format=')) {
                $format = substr($arg, 9);
                continue;
            }

            throw new InvalidArgumentException(sprintf('Unknown option: %s', $arg));
        }

        if ($file === null) {
            throw new InvalidArgumentException('The --file option is required.');
        }

        if (!in_array($format, ['json', 'text'], true)) {
            throw new InvalidArgumentException('The --format option must be "json" or "text".');
        }

        return [
            'file' => $file,
            'dry_run' => $dryRun,
            'format' => $format,
        ];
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
