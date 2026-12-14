<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ClassifiedRow
{
    public function __construct(
        public int $line,
        public RowAction $action,
        public ReasonCode $reason,
        public ?string $errorDetail = null,
    ) {
    }

    /**
     * @return array{line: int, action: string, reason: string}
     */
    public function toDryRunArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
        ];
    }
}
