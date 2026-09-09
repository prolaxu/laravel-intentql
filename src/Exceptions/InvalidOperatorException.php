<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

final class InvalidOperatorException extends IntentQLException
{
    public static function unknown(mixed $operator): self
    {
        $printable = is_scalar($operator) ? (string) $operator : get_debug_type($operator);

        return new self("Unsupported operator [{$printable}].");
    }
}
