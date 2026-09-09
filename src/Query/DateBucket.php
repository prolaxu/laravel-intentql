<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\DateGranularity;

/**
 * A date column collapsed to a period, which is what makes a trend expressible:
 * "orders per month" groups by the month of a date, not by the date itself.
 */
final readonly class DateBucket
{
    public function __construct(
        public string $field,
        public DateGranularity $granularity,
        public string $alias,
    ) {}

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'granularity' => $this->granularity->value,
            'as' => $this->alias,
        ];
    }
}
