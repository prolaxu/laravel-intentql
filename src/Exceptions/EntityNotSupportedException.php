<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

final class EntityNotSupportedException extends IntentQLException
{
    public static function notAModel(string $class): self
    {
        return new self("[{$class}] is not an Eloquent model class.");
    }

    public static function mismatch(string $received, string $expected): self
    {
        return new self("The planner targeted entity [{$received}] but only [{$expected}] is available.");
    }
}
