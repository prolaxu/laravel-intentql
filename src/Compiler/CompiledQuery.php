<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\Query\QueryDefinition;

final readonly class CompiledQuery
{
    public function __construct(
        private Builder $builder,
        public QueryDefinition $definition,
    ) {}

    public function builder(): Builder
    {
        return $this->builder;
    }

    public function toSql(): string
    {
        return $this->builder->toSql();
    }

    /**
     * @return list<mixed>
     */
    public function bindings(): array
    {
        return array_values($this->builder->getBindings());
    }

    /**
     * The statement with bindings inlined. For logs and debugging only.
     */
    public function toRawSql(): string
    {
        return $this->builder->toRawSql();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sql' => $this->toSql(),
            'bindings' => $this->bindings(),
        ];
    }
}
