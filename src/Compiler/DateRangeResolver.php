<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Carbon\CarbonImmutable;
use Prolaxu\IntentQL\Exceptions\UnsafeQueryException;
use Prolaxu\IntentQL\Query\DateRange;
use Prolaxu\IntentQL\Support\Clock;
use Prolaxu\IntentQL\Support\Operator;

/**
 * Resolves relative date operators into concrete bounds. The planner never computes a
 * date itself, so "this month" always means the same thing regardless of the model.
 */
final readonly class DateRangeResolver
{
    private const DATE_ONLY = '/^\d{4}-\d{2}-\d{2}$/';

    private const WEEKDAYS = [
        'sunday' => CarbonImmutable::SUNDAY,
        'monday' => CarbonImmutable::MONDAY,
        'tuesday' => CarbonImmutable::TUESDAY,
        'wednesday' => CarbonImmutable::WEDNESDAY,
        'thursday' => CarbonImmutable::THURSDAY,
        'friday' => CarbonImmutable::FRIDAY,
        'saturday' => CarbonImmutable::SATURDAY,
    ];

    public function __construct(
        private Clock $clock,
        private string $weekStartsAt = 'monday',
    ) {}

    /**
     * The same range, expressed in the timezone Eloquent stores datetimes in.
     */
    public function resolveStored(Operator $operator): DateRange
    {
        return $this->resolve($operator)->inTimezone($this->storageTimezone());
    }

    /**
     * The moments a written date covers, in storage time: the whole day for "2026-03-15",
     * a single instant once a time is given.
     */
    public function span(string $date): DateRange
    {
        $moment = CarbonImmutable::parse($date, $this->clock->now()->getTimezone());

        $range = preg_match(self::DATE_ONLY, trim($date)) === 1
            ? new DateRange($moment->startOfDay(), $moment->endOfDay())
            : new DateRange($moment, $moment);

        return $range->inTimezone($this->storageTimezone());
    }

    public function resolve(Operator $operator): DateRange
    {
        $now = $this->clock->now();
        $weekStart = self::WEEKDAYS[strtolower($this->weekStartsAt)] ?? CarbonImmutable::MONDAY;

        return match ($operator) {
            Operator::TODAY => new DateRange($now->startOfDay(), $now->endOfDay()),
            Operator::YESTERDAY => new DateRange(
                $now->subDay()->startOfDay(),
                $now->subDay()->endOfDay(),
            ),
            Operator::THIS_WEEK => new DateRange(
                $now->startOfWeek($weekStart),
                $now->endOfWeek($this->endOfWeekFor($weekStart)),
            ),
            Operator::LAST_WEEK => new DateRange(
                $now->subWeek()->startOfWeek($weekStart),
                $now->subWeek()->endOfWeek($this->endOfWeekFor($weekStart)),
            ),
            Operator::THIS_MONTH => new DateRange($now->startOfMonth(), $now->endOfMonth()),
            Operator::LAST_MONTH => new DateRange(
                $now->subMonthNoOverflow()->startOfMonth(),
                $now->subMonthNoOverflow()->endOfMonth(),
            ),
            Operator::THIS_YEAR => new DateRange($now->startOfYear(), $now->endOfYear()),
            Operator::LAST_YEAR => new DateRange(
                $now->subYear()->startOfYear(),
                $now->subYear()->endOfYear(),
            ),
            default => throw UnsafeQueryException::make(
                sprintf('operator [%s] is not a relative date operator.', $operator->value),
            ),
        };
    }

    private function storageTimezone(): string
    {
        return date_default_timezone_get();
    }

    private function endOfWeekFor(int $weekStart): int
    {
        return ($weekStart + 6) % 7;
    }
}
