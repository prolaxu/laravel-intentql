<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\Operator;

/**
 * A post-aggregation condition. It may only reference an aggregate the query already
 * declares, which keeps the compiled HAVING clause built entirely from trusted parts.
 */
final readonly class Having
{
    public function __construct(
        public string $alias,
        public Operator $operator,
        public mixed $value = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'alias' => $this->alias,
            'operator' => $this->operator->value,
            'value' => $this->value,
        ];
    }
}
