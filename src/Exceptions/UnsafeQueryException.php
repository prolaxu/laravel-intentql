<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

final class UnsafeQueryException extends IntentQLException
{
    public static function make(string $reason): self
    {
        return new self("Refusing to build an unsafe query: {$reason}");
    }
}
