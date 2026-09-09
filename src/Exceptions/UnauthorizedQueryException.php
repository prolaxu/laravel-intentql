<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

final class UnauthorizedQueryException extends IntentQLException
{
    public static function make(string $reason): self
    {
        return new self("The query was rejected by the active query policy: {$reason}");
    }
}
