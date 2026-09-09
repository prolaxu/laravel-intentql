<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

enum DateGranularity: string
{
    case DAY = 'day';
    case WEEK = 'week';
    case MONTH = 'month';
    case QUARTER = 'quarter';
    case YEAR = 'year';

    public static function tryFromLoose(mixed $value): ?self
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));

        return self::tryFrom($normalized) ?? match ($normalized) {
            'daily', 'days', 'date' => self::DAY,
            'weekly', 'weeks' => self::WEEK,
            'monthly', 'months' => self::MONTH,
            'quarterly', 'quarters' => self::QUARTER,
            'yearly', 'years', 'annual' => self::YEAR,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * The bucket label a row will carry, used to describe the shape in the prompt.
     */
    public function example(): string
    {
        return match ($this) {
            self::DAY => '2026-09-10',
            self::WEEK => '2026-W37',
            self::MONTH => '2026-09',
            self::QUARTER => '2026-Q3',
            self::YEAR => '2026',
        };
    }
}
