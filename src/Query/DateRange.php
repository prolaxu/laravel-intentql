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
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function toBounds(): array
    {
        return [$this->start, $this->end];
    }
}
