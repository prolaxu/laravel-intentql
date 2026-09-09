<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

enum BooleanOperator: string
{
    case AND = 'and';
    case OR = 'or';

    public static function tryFromLoose(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom(strtolower(trim($value))) : null;
    }
}
