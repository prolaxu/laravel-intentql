<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

final class UnknownRelationException extends IntentQLException
{
    public static function make(string $relation, string $entity): self
    {
        return new self("Unknown or disallowed relation [{$relation}] on entity [{$entity}].");
    }
}
