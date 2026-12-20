<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\Query\Aggregate;
use Prolaxu\IntentQL\Query\FilterGroup;
use Prolaxu\IntentQL\Support\AggregateFunction;

/**
 * Builds the value of an aggregate, either over the queried rows or over related ones.
 */
final readonly class AggregateCompiler
{
    public function __construct(private FilterCompiler $filters) {}

    public function compile(Builder $builder, Aggregate $aggregate, RelatedColumns $columns): SqlExpression
    {
        return $aggregate->relation === null
            ? $this->overRows($builder, $aggregate, $columns)
            : $this->overRelation($builder, $aggregate, $aggregate->relation);
    }

    private function overRows(Builder $builder, Aggregate $aggregate, RelatedColumns $columns): SqlExpression
    {
        $operand = $aggregate->field === null
            ? '1'
            : $builder->getQuery()->getGrammar()->wrap($columns->qualify($aggregate->field));

        if ($aggregate->filters !== null) {
            $condition = $this->condition($builder, $aggregate->filters, $columns);
            $sql = $aggregate->function === AggregateFunction::PERCENT
                ? sprintf('100.0 * count(case when %s then 1 end) / nullif(count(*), 0)', $condition->sql)
                : $this->call($aggregate, sprintf('case when %s then %s end', $condition->sql, $operand));

            return new SqlExpression($sql, $condition->bindings);
        }

        return new SqlExpression($this->call($aggregate, $aggregate->field === null ? '*' : $operand));
    }

    private function call(Aggregate $aggregate, string $operand): string
    {
        return sprintf('%s(%s%s)', $aggregate->function->sql(), $aggregate->distinct ? 'distinct ' : '', $operand);
    }

    /**
     * Compiled on a separate builder, because only the condition itself is wanted.
     */
    private function condition(Builder $builder, FilterGroup $filters, RelatedColumns $columns): SqlExpression
    {
        $scratch = $builder->getModel()->newQueryWithoutScopes();
        $this->filters->apply($scratch, $filters, $columns);

        $query = $scratch->getQuery();
        $where = $query->getGrammar()->compileWheres($query);

        return new SqlExpression(substr($where, strlen('where ')), $query->getRawBindings()['where']);
    }

    /**
     * Eloquent's own relation subquery, so pivot tables, self relations, global scopes and
     * soft deletes behave exactly as they do in withSum() and withCount().
     */
    private function overRelation(Builder $builder, Aggregate $aggregate, string $relation): SqlExpression
    {
        $scratch = $builder->getModel()->newQueryWithoutScopes();

        $scratch->withAggregate(
            [$relation.' as '.$aggregate->alias => function (Builder $related) use ($aggregate): void {
                if ($aggregate->filters !== null) {
                    $this->filters->applyRoot($related, $aggregate->filters);
                }
            }],
            $aggregate->field ?? '*',
            $aggregate->function->value,
        );

        $query = $scratch->getQuery();
        $grammar = $query->getGrammar();
        $column = $query->columns[array_key_last($query->columns)]->getValue($grammar);
        $subquery = substr($column, 0, -strlen(' as '.$grammar->wrap($aggregate->alias)));

        // Nothing spent is 0, not unknown, or "spent less than 100" would skip those rows.
        $sql = $aggregate->function === AggregateFunction::SUM ? sprintf('coalesce(%s, 0)', $subquery) : $subquery;

        return new SqlExpression($sql, $query->getRawBindings()['select']);
    }
}
