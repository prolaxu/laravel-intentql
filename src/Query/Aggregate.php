<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\AggregateFunction;

final readonly class Aggregate
{
    /**
     * @param  string|null  $field  Null is only meaningful for COUNT, which becomes COUNT(*).
     * @param  string|null  $relation  Set when the value is worked out per row from related rows,
     *                                 such as each customer's order total.
     * @param  FilterGroup|null  $filters  Narrows the rows this one aggregate counts.
     */
    public function __construct(
        public AggregateFunction $function,
        public ?string $field,
        public string $alias,
        public bool $distinct = false,
        public ?string $relation = null,
        public ?FilterGroup $filters = null,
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
            ...array_filter(['relation' => $this->relation, 'filters' => $this->filters?->toArray()]),
        ];
    }
}
