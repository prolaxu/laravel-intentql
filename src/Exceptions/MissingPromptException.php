<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

final class MissingPromptException extends IntentQLException
{
    public static function make(): self
    {
        return new self('No prompt was provided. Call prompt() or ask() before running the query.');
    }
}
