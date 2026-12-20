<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\Grammar;
use Prolaxu\IntentQL\Compiler\Contracts\QueryCompiler;
use Prolaxu\IntentQL\Exceptions\UnsafeQueryException;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\Aggregate;
use Prolaxu\IntentQL\Query\DateBucket;
use Prolaxu\IntentQL\Query\Filter;
use Prolaxu\IntentQL\Query\FilterGroup;
use Prolaxu\IntentQL\Query\FilterNode;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\RelationFilter;
use Prolaxu\IntentQL\Support\BooleanOperator;
use Prolaxu\IntentQL\Support\DateGranularity;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Support\Identifier;
use Prolaxu\IntentQL\Support\Operator;

/**
 * Compiles the validated IR onto Laravel's Eloquent builder. Every value becomes a
 * binding; the only raw fragments are the aggregate and having expressions, which are
 * assembled here from an enum, a grammar-quoted identifier and a placeholder.
 *
 * Eloquent rather than the base builder, so relation constraints, global scopes and
 * soft deletes all keep applying.
 */
final class EloquentQueryCompiler implements QueryCompiler
{
    /** Non-special in every supported dialect, so LIKE wildcards inside values stay literal. */
    private const LIKE_ESCAPE = '!';

    public function __construct(private readonly DateRangeResolver $dates) {}

    public function compile(QueryDefinition $definition, EntityMetadata $entity): CompiledQuery
    {
        $builder = $this->newBuilder($entity);

        $this->applyProjection($builder, $definition, $entity);

        if ($definition->filters !== null && ! $definition->filters->isEmpty()) {
            $this->applyRootGroup($builder, $definition->filters);
        }

        $this->applyRelationFilters($builder, $definition->relationFilters);
        $this->applyGrouping($builder, $definition);
        $this->applyHaving($builder, $definition);
        $this->applySorting($builder, $definition);

        if ($definition->limit !== null) {
            $builder->limit($definition->limit);
        }

        return new CompiledQuery($builder, $definition);
    }

    private function newBuilder(EntityMetadata $entity): Builder
    {
        $model = $entity->model;

        if (! is_subclass_of($model, Model::class)) {
            throw UnsafeQueryException::make(sprintf('[%s] is not an Eloquent model.', $model));
        }

        // A model's $with would load related rows past the relation and field rules, so
        // eager loading is left to the caller's scope.
        return (new $model)->newQuery()->withoutEagerLoads();
    }

    private function applyProjection(Builder $builder, QueryDefinition $definition, EntityMetadata $entity): void
    {
        if ($definition->distinct) {
            $builder->distinct();
        }

        $columns = $definition->isAggregated()
            ? $definition->groupBy
            : ($definition->select !== [] ? $definition->select : $entity->fieldNames());

        if ($columns === [] && ! $definition->isAggregated()) {
            throw UnsafeQueryException::make(
                'no selectable column remains after the configured field restrictions, and selecting everything would expose columns the policy hides.',
            );
        }

        if ($columns !== []) {
            $builder->select(array_map(
                function (string $column) use ($builder): string {
                    $this->assertIdentifier($column);

                    return $builder->qualifyColumn($column);
                },
                $columns,
            ));
        }

        foreach ($definition->buckets as $bucket) {
            $builder->selectRaw(
                $this->bucketExpression($builder, $bucket).' as '.$this->grammar($builder)->wrap($bucket->alias)
            );
        }

        foreach ($definition->aggregates as $aggregate) {
            $builder->selectRaw($this->aggregateExpression($builder, $aggregate).' as '.$this->grammar($builder)->wrap($aggregate->alias));
        }
    }

    private function aggregateExpression(Builder $builder, Aggregate $aggregate): string
    {
        if ($aggregate->field === null) {
            return $aggregate->function->sql().'(*)';
        }

        $this->assertIdentifier($aggregate->field);

        return sprintf(
            '%s(%s%s)',
            $aggregate->function->sql(),
            $aggregate->distinct ? 'distinct ' : '',
            $this->grammar($builder)->wrap($builder->qualifyColumn($aggregate->field)),
        );
    }

    /**
     * An "or" at the root has to be parenthesised. Relation filters and the caller's scope
     * are added after it, and AND binds tighter, so without the parentheses a tenant
     * scope would only apply to the last condition.
     */
    private function applyRootGroup(Builder $builder, FilterGroup $group): void
    {
        $group->boolean === BooleanOperator::OR
            ? $this->applyNode($builder, $group, BooleanOperator::AND->value)
            : $this->applyGroup($builder, $group);
    }

    private function applyGroup(Builder $builder, FilterGroup $group): void
    {
        foreach ($group->conditions as $condition) {
            $this->applyNode($builder, $condition, $group->boolean->value);
        }
    }

    private function applyNode(Builder $builder, FilterNode $node, string $boolean): void
    {
        if ($node instanceof FilterGroup) {
            if ($node->isEmpty()) {
                return;
            }

            $builder->where(function (Builder $nested) use ($node): void {
                $this->applyGroup($nested, $node);
            }, null, null, $boolean);

            return;
        }

        if (! $node instanceof Filter) {
            throw UnsafeQueryException::make(sprintf('unsupported filter node [%s].', get_debug_type($node)));
        }

        $this->applyFilter($builder, $node, $boolean);
    }

    private function applyFilter(Builder $builder, Filter $filter, string $boolean): void
    {
        $this->assertIdentifier($filter->field);
        $column = $builder->qualifyColumn($filter->field);

        if ($filter->operator->isRelativeDate()) {
            $range = $filter->type === FieldType::DATE
                ? $this->dates->resolve($filter->operator)
                : $this->dates->resolveStored($filter->operator);

            $builder->whereBetween($column, $range->toBounds(), $boolean);

            return;
        }

        if ($filter->type === FieldType::DATETIME && $this->holdsWrittenDates($filter->value)) {
            $this->applyDatetime($builder, $column, $filter, $boolean);

            return;
        }

        match ($filter->operator) {
            Operator::IS_NULL => $builder->whereNull($column, $boolean),
            Operator::IS_NOT_NULL => $builder->whereNotNull($column, $boolean),
            Operator::IN => $builder->whereIn($column, (array) $filter->value, $boolean),
            Operator::NOT_IN => $builder->whereIn($column, (array) $filter->value, $boolean, true),
            Operator::BETWEEN => $builder->whereBetween($column, array_values((array) $filter->value), $boolean),
            Operator::CONTAINS, Operator::STARTS_WITH, Operator::ENDS_WITH => $this->applyLike(
                $builder,
                $column,
                $filter->operator,
                (string) $filter->value,
                $boolean,
            ),
            default => $builder->where($column, $filter->operator->symbol(), $filter->value, $boolean),
        };
    }

    private function holdsWrittenDates(mixed $value): bool
    {
        $values = is_array($value) ? $value : [$value];

        return $values !== [] && array_filter($values, is_string(...)) === $values;
    }

    /**
     * "Up to 15 March" includes the 15th. Binding the bare date would compare against
     * midnight and drop everything that happened that day.
     */
    private function applyDatetime(Builder $builder, string $column, Filter $filter, string $boolean): void
    {
        $spans = array_map($this->dates->span(...), array_values((array) $filter->value));
        $first = $spans[0];
        $last = $spans[array_key_last($spans)];

        match ($filter->operator) {
            Operator::EQ, Operator::BETWEEN => $builder->whereBetween($column, [$first->start, $last->end], $boolean),
            Operator::NEQ => $builder->whereNotBetween($column, $first->toBounds(), $boolean),
            Operator::GT, Operator::LTE => $builder->where($column, $filter->operator->symbol(), $first->end, $boolean),
            Operator::GTE, Operator::LT => $builder->where($column, $filter->operator->symbol(), $first->start, $boolean),
            default => throw UnsafeQueryException::make(
                sprintf('operator [%s] cannot be applied to a datetime column.', $filter->operator->value),
            ),
        };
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

        $builder->whereRaw(
            sprintf(
                "%s %s ? escape '%s'",
                $this->grammar($builder)->wrap($column),
                // LIKE is case-sensitive on PostgreSQL only.
                $this->driver($builder) === 'pgsql' ? 'ilike' : 'like',
                self::LIKE_ESCAPE,
            ),
            [$pattern],
            $boolean,
        );
    }

    /**
     * @param  list<RelationFilter>  $filters
     */
    private function applyRelationFilters(Builder $builder, array $filters): void
    {
        foreach ($filters as $filter) {
            $this->assertRelationPath($filter->relation);

            $callback = $filter->filters === null || $filter->filters->isEmpty()
                ? null
                : function (Builder $related) use ($filter): void {
                    $this->applyGroup($related, $filter->filters);
                };

            if ($filter->negated) {
                $builder->whereDoesntHave($filter->relation, $callback);

                continue;
            }

            if ($filter->hasCountConstraint()) {
                $builder->whereHas($filter->relation, $callback, $filter->countOperator->symbol(), $filter->count);

                continue;
            }

            $builder->whereHas($filter->relation, $callback);
        }
    }

    private function applyGrouping(Builder $builder, QueryDefinition $definition): void
    {
        foreach ($definition->groupBy as $column) {
            $this->assertIdentifier($column);
            $builder->groupBy($builder->qualifyColumn($column));
        }

        // Grouped by the expression rather than the alias: alias references in GROUP BY
        // are a MySQL extension, not portable SQL.
        foreach ($definition->buckets as $bucket) {
            $builder->groupByRaw($this->bucketExpression($builder, $bucket));
        }
    }

    /**
     * Collapses a date column to a sortable period label. Every part of the expression is
     * chosen here: the format comes from an enum and the column is grammar-quoted, so
     * nothing the planner supplied reaches the statement as text.
     */
    private function bucketExpression(Builder $builder, DateBucket $bucket): string
    {
        $this->assertIdentifier($bucket->field);

        $column = $this->grammar($builder)->wrap($builder->qualifyColumn($bucket->field));

        return match ($this->driver($builder)) {
            'pgsql' => sprintf("to_char(%s, '%s')", $column, match ($bucket->granularity) {
                DateGranularity::DAY => 'YYYY-MM-DD',
                DateGranularity::WEEK => 'IYYY-"W"IW',
                DateGranularity::MONTH => 'YYYY-MM',
                DateGranularity::QUARTER => 'YYYY-"Q"Q',
                DateGranularity::YEAR => 'YYYY',
            }),
            // FORMAT has no week or quarter specifier. Shifting by 26 minus the ISO week
            // always lands inside the ISO year the week belongs to.
            'sqlsrv' => match ($bucket->granularity) {
                DateGranularity::DAY => sprintf("format(%s, 'yyyy-MM-dd')", $column),
                DateGranularity::WEEK => sprintf(
                    "concat(year(dateadd(day, 26 - datepart(iso_week, %1\$s), %1\$s)), '-W', right(concat('0', datepart(iso_week, %1\$s)), 2))",
                    $column,
                ),
                DateGranularity::MONTH => sprintf("format(%s, 'yyyy-MM')", $column),
                DateGranularity::QUARTER => sprintf("concat(year(%1\$s), '-Q', datepart(quarter, %1\$s))", $column),
                DateGranularity::YEAR => sprintf("format(%s, 'yyyy')", $column),
            },
            'sqlite' => match ($bucket->granularity) {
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
            default => match ($bucket->granularity) {
                DateGranularity::DAY => sprintf("date_format(%s, '%%Y-%%m-%%d')", $column),
                DateGranularity::WEEK => sprintf("date_format(%s, '%%x-W%%v')", $column),
                DateGranularity::MONTH => sprintf("date_format(%s, '%%Y-%%m')", $column),
                DateGranularity::QUARTER => sprintf("concat(year(%s), '-Q', quarter(%s))", $column, $column),
                DateGranularity::YEAR => sprintf("date_format(%s, '%%Y')", $column),
            },
        };
    }

    /**
     * HAVING repeats the aggregate expression rather than referencing the alias, because
     * alias references in HAVING are a MySQL extension rather than portable SQL.
     */
    private function applyHaving(Builder $builder, QueryDefinition $definition): void
    {
        foreach ($definition->having as $having) {
            $aggregate = $definition->aggregateByAlias($having->alias);

            if ($aggregate === null) {
                throw UnsafeQueryException::make(
                    sprintf('having condition references undeclared aggregate [%s].', $having->alias),
                );
            }

            $builder->havingRaw(
                sprintf('%s %s ?', $this->aggregateExpression($builder, $aggregate), $having->operator->symbol()),
                [$having->value],
            );
        }
    }

    private function applySorting(Builder $builder, QueryDefinition $definition): void
    {
        $aliases = [...$definition->aggregateAliases(), ...$definition->bucketAliases()];

        foreach ($definition->sort as $sort) {
            $this->assertIdentifier($sort->field);

            $column = in_array($sort->field, $aliases, true)
                ? $sort->field
                : $builder->qualifyColumn($sort->field);

            $builder->orderBy($column, $sort->direction->value);
        }
    }

    private function grammar(Builder $builder): Grammar
    {
        return $builder->getQuery()->getGrammar();
    }

    private function driver(Builder $builder): string
    {
        return $builder->getConnection()->getDriverName();
    }

    private function assertIdentifier(string $identifier): void
    {
        if (! Identifier::isColumn($identifier)) {
            throw UnsafeQueryException::make(sprintf('[%s] is not a valid column identifier.', $identifier));
        }
    }

    private function assertRelationPath(string $path): void
    {
        if (! Identifier::isRelationPath($path, 10)) {
            throw UnsafeQueryException::make(sprintf('[%s] is not a valid relation path.', $path));
        }
    }
}
