<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\Operator;

/**
 * An existence constraint against a related entity, optionally counted.
 * Compiles to whereHas / whereDoesntHave, never to a join the planner controls.
 */
final readonly class RelationFilter
{
    public function __construct(
        public string $relation,
        public ?FilterGroup $filters = null,
        public bool $negated = false,
        public ?Operator $countOperator = null,
        public ?int $count = null,
    ) {}

    public function hasCountConstraint(): bool
    {
        return $this->countOperator !== null && $this->count !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'relation' => $this->relation,
            'filters' => $this->filters?->toArray(),
            'negated' => $this->negated,
            'count_operator' => $this->countOperator?->value,
            'count' => $this->count,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
