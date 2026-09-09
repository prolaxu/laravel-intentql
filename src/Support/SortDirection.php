<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

enum SortDirection: string
{
    case ASC = 'asc';
    case DESC = 'desc';

    public static function tryFromLoose(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom(strtolower(trim($value))) : null;
    }
}
