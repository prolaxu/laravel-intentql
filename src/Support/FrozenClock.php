<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

use Carbon\CarbonImmutable;

final readonly class FrozenClock implements Clock
{
    private CarbonImmutable $moment;

    public function __construct(CarbonImmutable|string $moment, ?string $timezone = null)
    {
        $instance = $moment instanceof CarbonImmutable ? $moment : CarbonImmutable::parse($moment);

        $this->moment = $timezone === null ? $instance : $instance->setTimezone($timezone);
    }

    public function now(): CarbonImmutable
    {
        return $this->moment;
    }
}
