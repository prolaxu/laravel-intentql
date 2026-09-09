<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

final class UnknownFieldException extends IntentQLException
{
    public static function make(string $field, string $entity): self
    {
        return new self("Unknown or disallowed field [{$field}] for entity [{$entity}].");
    }
}
