<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\Operator;

final readonly class Filter implements FilterNode
{
    public function __construct(
        public string $field,
        public Operator $operator,
        public mixed $value = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'field' => $this->field,
            'operator' => $this->operator->value,
        ];

        if ($this->operator->requiresValue()) {
            $payload['value'] = $this->value;
        }

        return $payload;
    }
}
