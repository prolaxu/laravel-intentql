<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\SortDirection;

final readonly class Sort
{
    public function __construct(
        public string $field,
        public SortDirection $direction = SortDirection::ASC,
    ) {}

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'direction' => $this->direction->value,
        ];
    }
}
