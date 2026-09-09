<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\AggregateFunction;

final readonly class Aggregate
{
    /**
     * @param  string|null  $field  Null is only meaningful for COUNT, which becomes COUNT(*).
     */
    public function __construct(
        public AggregateFunction $function,
        public ?string $field,
        public string $alias,
        public bool $distinct = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'function' => $this->function->value,
            'field' => $this->field,
            'as' => $this->alias,
            'distinct' => $this->distinct,
        ];
    }
}
