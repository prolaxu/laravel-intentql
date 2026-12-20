<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Carbon\CarbonImmutable;

final readonly class DateRange
{
    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}

    public function inTimezone(string $timezone): self
    {
        return new self($this->start->setTimezone($timezone), $this->end->setTimezone($timezone));
    }

    /**
     * For a date column, which some drivers store as bare text. A plain lower bound and an
     * end-of-day upper bound match it with or without a time part.
     *
     * @return array{string, string}
     */
    public function toDateBounds(): array
    {
        return [$this->start->toDateString(), $this->end->toDateString().' 23:59:59'];
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function toBounds(): array
    {
        return [$this->start, $this->end];
    }
}
