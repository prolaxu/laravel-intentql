<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Prolaxu\IntentQL\Query\DateRange;

/**
 * A date as a planner writes it: "2026", "2026-03", "2026-03-15", or a date with a time.
 *
 * Deliberately stricter than Carbon, which reads "2026-02-31" as 3 March and "2025" as 20:25
 * today. Both would answer a different question without saying so.
 */
final readonly class WrittenDate
{
    private const PATTERN = '/^(?<year>[12]\d{3})(?:-(?<month>\d{2})(?:-(?<day>\d{2})(?<time>[T ](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,6})?)?(?:\s*(?:Z|[+-](?:0\d|1[0-4]):?[0-5]\d))?)?)?)?$/i';

    private function __construct(
        private string $value,
        private bool $hasMonth,
        private bool $hasDay,
        private bool $hasTime,
    ) {}

    public static function tryParse(mixed $value): ?self
    {
        if (! is_string($value) || preg_match(self::PATTERN, trim($value), $part, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        if (! checkdate((int) ($part['month'] ?? 1), (int) ($part['day'] ?? 1), (int) $part['year'])) {
            return null;
        }

        return new self(trim($value), $part['month'] !== null, $part['day'] !== null, $part['time'] !== null);
    }

    /**
     * Every moment the date covers: the whole year, month or day, or one instant when it
     * carries a time.
     */
    public function range(DateTimeZone|string $timezone): DateRange
    {
        $moment = CarbonImmutable::parse($this->value.($this->hasMonth ? '' : '-01-01'), $timezone);

        return match (true) {
            $this->hasTime => new DateRange($moment, $moment),
            $this->hasDay => new DateRange($moment->startOfDay(), $moment->endOfDay()),
            $this->hasMonth => new DateRange($moment->startOfMonth(), $moment->endOfMonth()),
            default => new DateRange($moment->startOfYear(), $moment->endOfYear()),
        };
    }
}
