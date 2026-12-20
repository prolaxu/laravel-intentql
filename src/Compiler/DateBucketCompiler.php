<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Prolaxu\IntentQL\Support\DateGranularity;

final readonly class DateBucketCompiler
{
    /**
     * Collapses a date column to a sortable period label. Every part of the expression is
     * chosen here: the format comes from an enum and the column is already quoted, so
     * nothing the planner supplied reaches the statement as text.
     */
    public function compile(DateGranularity $granularity, string $column, string $driver): string
    {
        return match ($driver) {
            'pgsql' => sprintf("to_char(%s, '%s')", $column, match ($granularity) {
                DateGranularity::DAY => 'YYYY-MM-DD',
                DateGranularity::WEEK => 'IYYY-"W"IW',
                DateGranularity::MONTH => 'YYYY-MM',
                DateGranularity::QUARTER => 'YYYY-"Q"Q',
                DateGranularity::YEAR => 'YYYY',
            }),
            // FORMAT has no week or quarter specifier. Shifting by 26 minus the ISO week
            // always lands inside the ISO year the week belongs to.
            'sqlsrv' => match ($granularity) {
                DateGranularity::DAY => sprintf("format(%s, 'yyyy-MM-dd')", $column),
                DateGranularity::WEEK => sprintf(
                    "concat(year(dateadd(day, 26 - datepart(iso_week, %1\$s), %1\$s)), '-W', right(concat('0', datepart(iso_week, %1\$s)), 2))",
                    $column,
                ),
                DateGranularity::MONTH => sprintf("format(%s, 'yyyy-MM')", $column),
                DateGranularity::QUARTER => sprintf("concat(year(%1\$s), '-Q', datepart(quarter, %1\$s))", $column),
                DateGranularity::YEAR => sprintf("format(%s, 'yyyy')", $column),
            },
            'sqlite' => match ($granularity) {
                DateGranularity::DAY => sprintf("strftime('%%Y-%%m-%%d', %s)", $column),
                // An ISO week belongs to the year of its Thursday. %G and %V need SQLite 3.46.
                DateGranularity::WEEK => sprintf(
                    "strftime('%%Y', %1\$s, '-3 days', 'weekday 4') || '-W' || substr('0' || ((strftime('%%j', %1\$s, '-3 days', 'weekday 4') - 1) / 7 + 1), -2)",
                    $column,
                ),
                DateGranularity::MONTH => sprintf("strftime('%%Y-%%m', %s)", $column),
                DateGranularity::QUARTER => sprintf(
                    "strftime('%%Y', %s) || '-Q' || ((cast(strftime('%%m', %s) as integer) + 2) / 3)",
                    $column,
                    $column,
                ),
                DateGranularity::YEAR => sprintf("strftime('%%Y', %s)", $column),
            },
            default => match ($granularity) {
                DateGranularity::DAY => sprintf("date_format(%s, '%%Y-%%m-%%d')", $column),
                DateGranularity::WEEK => sprintf("date_format(%s, '%%x-W%%v')", $column),
                DateGranularity::MONTH => sprintf("date_format(%s, '%%Y-%%m')", $column),
                DateGranularity::QUARTER => sprintf("concat(year(%s), '-Q', quarter(%s))", $column, $column),
                DateGranularity::YEAR => sprintf("date_format(%s, '%%Y')", $column),
            },
        };
    }
}
