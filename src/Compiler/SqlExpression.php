<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

/**
 * SQL the compiler assembled itself, together with the values it binds.
 */
final readonly class SqlExpression
{
    /**
     * @param  list<mixed>  $bindings
     */
    public function __construct(
        public string $sql,
        public array $bindings = [],
    ) {}
}
