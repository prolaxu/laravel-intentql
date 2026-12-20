<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\Grammar;
use Prolaxu\IntentQL\Compiler\Contracts\QueryCompiler;
use Prolaxu\IntentQL\Exceptions\UnsafeQueryException;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\DateBucket;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\RelationFilter;
use Prolaxu\IntentQL\Support\Identifier;
use Prolaxu\IntentQL\Support\SortDirection;

/**
 * Compiles the validated IR onto Laravel's Eloquent builder. Every value becomes a
 * binding; the only raw fragments are the aggregate and having expressions, which are
 * assembled here from an enum, a grammar-quoted identifier and a placeholder.
 *
 * Eloquent rather than the base builder, so relation constraints, global scopes and
 * soft deletes all keep applying.
 */
final readonly class EloquentQueryCompiler implements QueryCompiler
{
    private FilterCompiler $filters;

    private AggregateCompiler $aggregates;

    private DateBucketCompiler $buckets;

    public function __construct(DateRangeResolver $dates)
    {
        $this->filters = new FilterCompiler($dates);
        $this->aggregates = new AggregateCompiler($this->filters);
        $this->buckets = new DateBucketCompiler;
    }

    public function compile(QueryDefinition $definition, EntityMetadata $entity): CompiledQuery
    {
        $builder = $this->newBuilder($entity);
        $columns = new RelatedColumns($builder);

        $this->applyProjection($builder, $definition, $entity, $columns);

        if ($definition->filters !== null && ! $definition->filters->isEmpty()) {
            $this->filters->applyRoot($builder, $definition->filters, $columns);
        }

        $this->applyRelationFilters($builder, $definition->relationFilters);
        $this->applyGrouping($builder, $definition, $columns);
        $this->applyHaving($builder, $definition, $columns);
        $this->applySorting($builder, $definition, $columns);
        $columns->join();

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

    private function applyProjection(
        Builder $builder,
        QueryDefinition $definition,
        EntityMetadata $entity,
        RelatedColumns $columns,
    ): void {
        if ($definition->distinct) {
            $builder->distinct();
        }

        $aggregated = $definition->isAggregated();
        $fields = $aggregated
            ? $definition->groupBy
            : ($definition->select !== [] ? $definition->select : $entity->fieldNames());

        if ($fields === [] && ! $aggregated) {
            throw UnsafeQueryException::make(
                'no selectable column remains after the configured field restrictions, and selecting everything would expose columns the policy hides.',
            );
        }

        if ($fields !== []) {
            $builder->select(array_map(
                static fn (string $field): string => str_contains($field, '.')
                    ? $columns->qualify($field).' as '.Identifier::outputName($field)
                    : $columns->qualify($field),
                $fields,
            ));
        }

        $grammar = $this->grammar($builder);

        foreach ($definition->buckets as $bucket) {
            $builder->selectRaw($this->bucketSql($builder, $bucket, $columns).' as '.$grammar->wrap($bucket->alias));
        }

        foreach ($aggregated ? $definition->rowAggregates() : $definition->aggregates as $aggregate) {
            $value = $this->aggregates->compile($builder, $aggregate, $columns);
            $builder->selectRaw($value->sql.' as '.$grammar->wrap($aggregate->alias), $value->bindings);
        }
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
                    $this->filters->applyRoot($related, $filter->filters);
                };

            if ($filter->hasCountConstraint()) {
                $operator = $filter->negated ? $filter->countOperator->opposite() : $filter->countOperator;
                $builder->whereHas($filter->relation, $callback, $operator->symbol(), $filter->count);

                continue;
            }

            $filter->negated
                ? $builder->whereDoesntHave($filter->relation, $callback)
                : $builder->whereHas($filter->relation, $callback);
        }
    }

    private function applyGrouping(Builder $builder, QueryDefinition $definition, RelatedColumns $columns): void
    {
        foreach ($definition->groupBy as $field) {
            $builder->groupBy($columns->qualify($field));
        }

        // Grouped by the expression rather than the alias: alias references in GROUP BY
        // are a MySQL extension, not portable SQL.
        foreach ($definition->buckets as $bucket) {
            $builder->groupByRaw($this->bucketSql($builder, $bucket, $columns));
        }
    }

    private function bucketSql(Builder $builder, DateBucket $bucket, RelatedColumns $columns): string
    {
        return $this->buckets->compile(
            $bucket->granularity,
            $this->grammar($builder)->wrap($columns->qualify($bucket->field)),
            $builder->getConnection()->getDriverName(),
        );
    }

    /**
     * Repeats the aggregate expression rather than referencing the alias, because alias
     * references in HAVING are a MySQL extension rather than portable SQL. A value taken
     * from related rows belongs to one row, so it is compared in WHERE instead.
     */
    private function applyHaving(Builder $builder, QueryDefinition $definition, RelatedColumns $columns): void
    {
        foreach ($definition->having as $having) {
            $aggregate = $definition->aggregateByAlias($having->alias);

            if ($aggregate === null) {
                throw UnsafeQueryException::make(
                    sprintf('having condition references undeclared aggregate [%s].', $having->alias),
                );
            }

            $value = $this->aggregates->compile($builder, $aggregate, $columns);
            $sql = sprintf('%s %s ?', $value->sql, $having->operator->symbol());
            $bindings = [...$value->bindings, $having->value];

            $aggregate->relation === null
                ? $builder->havingRaw($sql, $bindings)
                : $builder->whereRaw($sql, $bindings);
        }
    }

    private function applySorting(Builder $builder, QueryDefinition $definition, RelatedColumns $columns): void
    {
        $aliases = [...$definition->aggregateAliases(), ...$definition->bucketAliases()];
        $postgres = $builder->getConnection()->getDriverName() === 'pgsql';

        foreach ($definition->sort as $sort) {
            $this->assertIdentifier($sort->field);

            $column = in_array($sort->field, $aliases, true) ? $sort->field : $columns->qualify($sort->field);

            if (! $postgres) {
                $builder->orderBy($column, $sort->direction->value);

                continue;
            }

            // PostgreSQL alone treats null as the largest value, which would put rows with
            // no value at the top of every "highest first" list.
            $builder->orderByRaw(sprintf(
                '%s %s',
                $this->grammar($builder)->wrap($column),
                $sort->direction === SortDirection::DESC ? 'desc nulls last' : 'asc nulls first',
            ));
        }
    }

    private function grammar(Builder $builder): Grammar
    {
        return $builder->getQuery()->getGrammar();
    }

    private function assertIdentifier(string $identifier): void
    {
        if (! Identifier::isField($identifier)) {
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
