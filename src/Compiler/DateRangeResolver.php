<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Carbon\CarbonImmutable;
use Prolaxu\IntentQL\Exceptions\UnsafeQueryException;
use Prolaxu\IntentQL\Query\DateRange;
use Prolaxu\IntentQL\Support\Clock;
use Prolaxu\IntentQL\Support\Duration;
use Prolaxu\IntentQL\Support\Operator;
use Prolaxu\IntentQL\Support\WrittenDate;

/**
 * Resolves relative date operators into concrete bounds. The planner never computes a
 * date itself, so "this month" always means the same thing regardless of the model.
 */
final readonly class DateRangeResolver
{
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
     * Expressed in the timezone Eloquent stores datetimes in.
     */
    public function stored(DateRange $range): DateRange
    {
        return $range->inTimezone(date_default_timezone_get());
    }

    public function written(WrittenDate $date): DateRange
    {
        return $date->range($this->clock->now()->getTimezone());
    }

    public function window(Operator $operator, Duration $duration): DateRange
    {
        $now = $this->clock->now();

        return $operator === Operator::WITHIN_NEXT
            ? new DateRange($now, $duration->after($now))
            : new DateRange($duration->before($now), $now);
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

    private function endOfWeekFor(int $weekStart): int
    {
        return ($weekStart + 6) % 7;
    }
}
