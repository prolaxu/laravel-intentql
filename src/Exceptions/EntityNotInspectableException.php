<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

final class EntityNotInspectableException extends IntentQLException
{
    public static function noColumns(string $model, string $table, ?string $connection): self
    {
        $target = $connection === null ? $table : "{$connection}.{$table}";

        return new self(
            "Table [{$target}] reported no columns while inspecting [{$model}]. "
            .'The table may not exist on this connection, or the model may point at a tenant '
            .'database that is not currently active.'
        );
    }
}
