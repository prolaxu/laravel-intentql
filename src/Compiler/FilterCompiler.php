<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Prolaxu\IntentQL\Exceptions\UnsafeQueryException;
use Prolaxu\IntentQL\Query\DateRange;
use Prolaxu\IntentQL\Query\Filter;
use Prolaxu\IntentQL\Query\FilterGroup;
use Prolaxu\IntentQL\Query\FilterNode;
use Prolaxu\IntentQL\Support\BooleanOperator;
use Prolaxu\IntentQL\Support\Duration;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Support\Operator;
use Prolaxu\IntentQL\Support\WrittenDate;

/**
 * Turns a validated filter tree into where clauses. Every value is a binding, apart from
 * large integers on PostgreSQL.
 */
final readonly class FilterCompiler
{
    /** Non-special in every supported dialect, so LIKE wildcards inside values stay literal. */
    private const LIKE_ESCAPE = '!';

    /** The largest smallint, the narrowest integer column PostgreSQL has. */
    private const SMALLEST_INTEGER_MAX = 32767;

    public function __construct(private DateRangeResolver $dates) {}

    /**
     * An "or" at the root has to be parenthesised. Relation filters and the caller's scope
     * are added after it, and AND binds tighter, so without the parentheses a tenant
     * scope would only apply to the last condition.
     */
    public function applyRoot(Builder $builder, FilterGroup $group, ?RelatedColumns $columns = null): void
    {
        $group->boolean === BooleanOperator::OR
            ? $this->applyNode($builder, $group, BooleanOperator::AND->value, $columns)
            : $this->apply($builder, $group, $columns);
    }

    public function apply(Builder $builder, FilterGroup $group, ?RelatedColumns $columns = null): void
    {
        foreach ($group->conditions as $condition) {
            $this->applyNode($builder, $condition, $group->boolean->value, $columns);
        }
    }

    private function applyNode(Builder $builder, FilterNode $node, string $boolean, ?RelatedColumns $columns): void
    {
        if ($node instanceof FilterGroup) {
            if ($node->isEmpty()) {
                return;
            }

            $builder->where(function (Builder $nested) use ($node, $columns): void {
                $this->apply($nested, $node, $columns);
            }, null, null, $boolean);

            return;
        }

        if (! $node instanceof Filter) {
            throw UnsafeQueryException::make(sprintf('unsupported filter node [%s].', get_debug_type($node)));
        }

        $this->applyFilter($builder, $node, $boolean, $columns);
    }

    private function applyFilter(Builder $builder, Filter $filter, string $boolean, ?RelatedColumns $columns): void
    {
        $column = ($columns ?? new RelatedColumns($builder))->qualify($filter->field);

        if ($filter->operator->isRelativeDate() || $filter->operator->expectsDuration() || $this->holdsWrittenDates($filter)) {
            $this->applyDate($builder, $column, $filter, $boolean);

            return;
        }

        $value = $this->comparable($builder, $filter);

        match ($filter->operator) {
            Operator::IS_NULL => $builder->whereNull($column, $boolean),
            Operator::IS_NOT_NULL => $builder->whereNotNull($column, $boolean),
            Operator::IN => $builder->whereIn($column, $value, $boolean),
            Operator::NOT_IN => $builder->whereIn($column, $value, $boolean, true),
            Operator::BETWEEN => $builder->whereBetween($column, array_values($value), $boolean),
            Operator::CONTAINS, Operator::STARTS_WITH, Operator::ENDS_WITH => $this->applyLike(
                $builder,
                $column,
                $filter->operator,
                (string) $filter->value,
                $boolean,
            ),
            default => $builder->where($column, $filter->operator->symbol(), $value, $boolean),
        };
    }

    /**
     * PostgreSQL gives a binding the type of its column, and raises an error when a number is
     * too large for it, where the honest answer is that no row matches. A literal keeps its
     * own type, and the column can still use its index.
     */
    private function comparable(Builder $builder, Filter $filter): mixed
    {
        if ($filter->type !== FieldType::INTEGER || $builder->getConnection()->getDriverName() !== 'pgsql') {
            return $filter->value;
        }

        $literal = static fn (mixed $value): mixed => is_int($value) && abs($value) > self::SMALLEST_INTEGER_MAX
            ? new Expression((string) $value)
            : $value;

        return is_array($filter->value) ? array_map($literal, $filter->value) : $literal($filter->value);
    }

    private function holdsWrittenDates(Filter $filter): bool
    {
        if ($filter->type?->isTemporal() !== true || $filter->value === null) {
            return false;
        }

        $values = (array) $filter->value;

        return $values !== [] && array_filter($values, is_string(...)) === $values;
    }

    /**
     * Every date condition becomes a range first. "Up to 15 March" includes the 15th, where
     * binding the bare date would compare against midnight and drop that whole day.
     */
    private function applyDate(Builder $builder, string $column, Filter $filter, string $boolean): void
    {
        $range = $this->range($filter);
        [$start, $end] = $filter->type === FieldType::DATE
            ? $range->toDateBounds()
            : $this->dates->stored($range)->toBounds();

        match ($filter->operator) {
            Operator::NEQ => $builder->whereNotBetween($column, [$start, $end], $boolean),
            Operator::GT => $builder->where($column, '>', $end, $boolean),
            Operator::LTE => $builder->where($column, '<=', $end, $boolean),
            Operator::GTE => $builder->where($column, '>=', $start, $boolean),
            Operator::LT, Operator::OLDER_THAN => $builder->where($column, '<', $start, $boolean),
            default => $builder->whereBetween($column, [$start, $end], $boolean),
        };
    }

    private function range(Filter $filter): DateRange
    {
        if ($filter->operator->isRelativeDate()) {
            return $this->dates->resolve($filter->operator);
        }

        if ($filter->operator->expectsDuration()) {
            return $this->dates->window($filter->operator, Duration::tryParse($filter->value)
                ?? throw UnsafeQueryException::make(sprintf('[%s] needs a length of time.', $filter->field)));
        }

        $ranges = array_map(
            fn (string $date): DateRange => $this->dates->written(WrittenDate::tryParse($date)
                ?? throw UnsafeQueryException::make(sprintf('[%s] was given an unreadable date.', $filter->field))),
            array_values((array) $filter->value),
        );

        return new DateRange($ranges[0]->start, $ranges[array_key_last($ranges)]->end);
    }

    private function applyLike(Builder $builder, string $column, Operator $operator, string $value, string $boolean): void
    {
        $escaped = str_replace(
            [self::LIKE_ESCAPE, '%', '_'],
            [self::LIKE_ESCAPE.self::LIKE_ESCAPE, self::LIKE_ESCAPE.'%', self::LIKE_ESCAPE.'_'],
            $value,
        );

        $pattern = match ($operator) {
            Operator::CONTAINS => '%'.$escaped.'%',
            Operator::STARTS_WITH => $escaped.'%',
            Operator::ENDS_WITH => '%'.$escaped,
            default => $escaped,
        };

        $column = $builder->getQuery()->getGrammar()->wrap($column);

        // PostgreSQL alone has a case-sensitive LIKE, and no LIKE at all for uuid and enum types.
        $sql = $builder->getConnection()->getDriverName() === 'pgsql'
            ? sprintf("%s::text ilike ? escape '%s'", $column, self::LIKE_ESCAPE)
            : sprintf("%s like ? escape '%s'", $column, self::LIKE_ESCAPE);

        $builder->whereRaw($sql, [$pattern], $boolean);
    }
}
