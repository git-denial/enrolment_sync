<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ImportSummary
{
    public function __construct(
        public int $totalRows,
        public int $created,
        public int $updated,
        public int $unchanged,
        public int $skipped,
        public int $conflict,
        public bool $dryRun,
    ) {
    }

    /**
     * @return array<string, int|bool>
     */
    public function toArray(): array
    {
        return [
            'total_rows' => $this->totalRows,
            'created' => $this->created,
            'updated' => $this->updated,
            'unchanged' => $this->unchanged,
            'skipped' => $this->skipped,
            'conflict' => $this->conflict,
            'dry_run' => $this->dryRun,
        ];
    }
}
