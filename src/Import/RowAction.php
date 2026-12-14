<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

enum RowAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';
}
