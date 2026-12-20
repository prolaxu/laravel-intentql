<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

use Carbon\CarbonImmutable;

/**
 * A length of time such as "90 days", so a planner can name a window without working out
 * the date it starts on.
 */
final readonly class Duration
{
    private const PATTERN = '/^(\d{1,4})[\s_]*(minute|hour|day|week|month|quarter|year)s?$/';

    private const MINUTES = ['minute' => 1, 'hour' => 60];

    private const DAYS = ['day' => 1, 'week' => 7];

    private const MONTHS = ['month' => 1, 'quarter' => 3, 'year' => 12];

    /** Five hundred years, so a window never reaches a date a database cannot store. */
    private const MAX_MONTHS = 6000;

    private function __construct(public int $amount, public string $unit) {}

    public static function tryParse(mixed $value): ?self
    {
        if (! is_string($value) || preg_match(self::PATTERN, strtolower(trim($value)), $match) !== 1) {
            return null;
        }

        $amount = (int) $match[1];

        $months = $amount * (self::MONTHS[$match[2]] ?? 0);

        return $amount > 0 && $months <= self::MAX_MONTHS ? new self($amount, $match[2]) : null;
    }

    /**
     * Hours and minutes are exact. Longer windows start at the beginning of their first day.
     */
    public function before(CarbonImmutable $moment): CarbonImmutable
    {
        return match (true) {
            isset(self::MINUTES[$this->unit]) => $moment->subMinutes($this->amount * self::MINUTES[$this->unit]),
            isset(self::DAYS[$this->unit]) => $moment->subDays($this->amount * self::DAYS[$this->unit])->startOfDay(),
            default => $moment->subMonthsNoOverflow($this->amount * self::MONTHS[$this->unit])->startOfDay(),
        };
    }

    public function after(CarbonImmutable $moment): CarbonImmutable
    {
        return match (true) {
            isset(self::MINUTES[$this->unit]) => $moment->addMinutes($this->amount * self::MINUTES[$this->unit]),
            isset(self::DAYS[$this->unit]) => $moment->addDays($this->amount * self::DAYS[$this->unit])->endOfDay(),
            default => $moment->addMonthsNoOverflow($this->amount * self::MONTHS[$this->unit])->endOfDay(),
        };
    }
}
