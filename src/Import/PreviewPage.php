<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class PreviewPage
{
    /**
     * @param list<array{
     *     line: int,
     *     action: string,
     *     reason: string,
     *     error_detail: ?string,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     course_code: string,
     *     role: string,
     *     status: string
     * }> $rows
     */
    public function __construct(
        public ImportSummary $summary,
        public int $filteredTotal,
        public int $limit,
        public int $offset,
        public array $rows,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'summary' => $this->summary->toArray(),
            'filtered_total' => $this->filteredTotal,
            'limit' => $this->limit,
            'offset' => $this->offset,
            'rows' => $this->rows,
        ];
    }
}
