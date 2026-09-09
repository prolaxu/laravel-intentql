<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

use Carbon\CarbonImmutable;

final readonly class SystemClock implements Clock
{
    public function __construct(private ?string $timezone = null) {}

    public function now(): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        return $this->timezone === null ? $now : $now->setTimezone($this->timezone);
    }
}
