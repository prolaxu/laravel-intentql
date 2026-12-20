<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Support\Operator;

final readonly class Filter implements FilterNode
{
    /**
     * @param  FieldType|null  $type  Set from the schema during normalization, because a
     *                                date-only value means a whole day on a datetime column.
     */
    public function __construct(
        public string $field,
        public Operator $operator,
        public mixed $value = null,
        public ?FieldType $type = null,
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
