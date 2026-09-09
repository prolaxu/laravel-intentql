<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Query\Filter;
use Prolaxu\IntentQL\Query\FilterGroup;
use Prolaxu\IntentQL\Query\QueryDefinitionFactory;
use Prolaxu\IntentQL\Support\AggregateFunction;
use Prolaxu\IntentQL\Support\BooleanOperator;
use Prolaxu\IntentQL\Support\Operator;
use Prolaxu\IntentQL\Support\SortDirection;

function factory(): QueryDefinitionFactory
{
    return new QueryDefinitionFactory;
}

it('builds a typed definition from the documented payload', function (): void {
    $definition = factory()->make([
        'entity' => 'orders',
        'select' => ['agent_id'],
        'filters' => [
            ['field' => 'status', 'operator' => '=', 'value' => 'completed'],
            ['field' => 'total', 'operator' => '>', 'value' => 5000],
            ['field' => 'created_at', 'operator' => 'this_month'],
        ],
        'group_by' => ['agent_id'],
        'aggregates' => [
            ['function' => 'count', 'field' => 'id', 'as' => 'total_orders'],
            ['function' => 'sum', 'field' => 'total', 'as' => 'revenue'],
        ],
        'sort' => [['field' => 'revenue', 'direction' => 'desc']],
        'limit' => 100,
    ], 'orders');

    expect($definition->entity)->toBe('orders')
        ->and($definition->select)->toBe(['agent_id'])
        ->and($definition->groupBy)->toBe(['agent_id'])
        ->and($definition->limit)->toBe(100)
        ->and($definition->filters?->boolean)->toBe(BooleanOperator::AND)
        ->and($definition->filters?->conditions)->toHaveCount(3)
        ->and($definition->aggregates[1]->function)->toBe(AggregateFunction::SUM)
        ->and($definition->aggregates[1]->alias)->toBe('revenue')
        ->and($definition->sort[0]->direction)->toBe(SortDirection::DESC);
});

it('keeps nested boolean groups as a tree', function (): void {
    $definition = factory()->make([
        'entity' => 'orders',
        'filters' => [
            'boolean' => 'and',
            'conditions' => [
                ['field' => 'status', 'operator' => '=', 'value' => 'completed'],
                [
                    'boolean' => 'or',
                    'conditions' => [
                        ['field' => 'total', 'operator' => '>', 'value' => 10000],
                        ['field' => 'priority', 'operator' => '=', 'value' => true],
                    ],
                ],
            ],
        ],
    ], 'orders');

    $root = $definition->filters;

    expect($root)->toBeInstanceOf(FilterGroup::class)
        ->and($root->boolean)->toBe(BooleanOperator::AND)
        ->and($root->conditions[0])->toBeInstanceOf(Filter::class)
        ->and($root->conditions[1])->toBeInstanceOf(FilterGroup::class)
        ->and($root->conditions[1]->boolean)->toBe(BooleanOperator::OR)
        ->and($root->depth())->toBe(2)
        ->and($root->count())->toBe(3);
});

it('treats a bare filter array as an implicit and group', function (): void {
    $definition = factory()->make([
        'entity' => 'orders',
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
    ], 'orders');

    expect($definition->filters?->boolean)->toBe(BooleanOperator::AND)
        ->and($definition->filters?->conditions)->toHaveCount(1);
});

it('drops the value for operators that do not take one', function (): void {
    $definition = factory()->make([
        'entity' => 'orders',
        'filters' => [['field' => 'placed_at', 'operator' => 'today', 'value' => '2020-01-01']],
    ], 'orders');

    $filter = $definition->filters?->conditions[0];

    expect($filter->operator)->toBe(Operator::TODAY)
        ->and($filter->value)->toBeNull();
});

it('falls back to the expected entity when none is given', function (): void {
    expect(factory()->make([], 'orders')->entity)->toBe('orders');
});

it('rejects a field that is not a plain identifier', function (): void {
    factory()->make([
        'entity' => 'orders',
        'filters' => [['field' => '1=1; DROP TABLE users', 'operator' => '=', 'value' => 'x']],
    ], 'orders');
})->throws(QueryValidationException::class, 'invalid field');

it('rejects an unknown operator', function (): void {
    factory()->make([
        'entity' => 'orders',
        'filters' => [['field' => 'total', 'operator' => 'regexp', 'value' => '.*']],
    ], 'orders');
})->throws(QueryValidationException::class, 'unsupported operator');

it('rejects a raw expression in the select list', function (): void {
    factory()->make([
        'entity' => 'orders',
        'select' => ['(select password from users limit 1)'],
    ], 'orders');
})->throws(QueryValidationException::class, 'invalid column reference');

it('rejects an aggregate alias that is not an identifier', function (): void {
    factory()->make([
        'entity' => 'orders',
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'x`, (select 1) as y']],
    ], 'orders');
})->throws(QueryValidationException::class, 'invalid alias');

it('rejects an unknown aggregate function', function (): void {
    factory()->make([
        'entity' => 'orders',
        'aggregates' => [['function' => 'group_concat', 'field' => 'status', 'as' => 'all_statuses']],
    ], 'orders');
})->throws(QueryValidationException::class, 'unsupported function');

it('rejects nested structures inside filter values', function (): void {
    factory()->make([
        'entity' => 'orders',
        'filters' => [['field' => 'total', 'operator' => 'in', 'value' => [['raw' => 'select 1']]]],
    ], 'orders');
})->throws(QueryValidationException::class, 'nested structures');

it('rejects an invalid sort direction', function (): void {
    factory()->make([
        'entity' => 'orders',
        'sort' => [['field' => 'total', 'direction' => 'desc; drop table orders']],
    ], 'orders');
})->throws(QueryValidationException::class, 'invalid direction');

it('rejects a non-integer limit', function (): void {
    factory()->make(['entity' => 'orders', 'limit' => '100 union select 1'], 'orders');
})->throws(QueryValidationException::class, 'must be an integer');

it('accepts the alternate key names planners tend to use', function (): void {
    $definition = factory()->make([
        'entity' => 'orders',
        'columns' => ['status'],
        'where' => [['column' => 'total', 'op' => 'gte', 'value' => 100]],
        'groupBy' => ['status'],
        'order_by' => [['field' => 'status', 'order' => 'DESC']],
    ], 'orders');

    expect($definition->select)->toBe(['status'])
        ->and($definition->groupBy)->toBe(['status'])
        ->and($definition->filters?->conditions[0]->operator)->toBe(Operator::GTE)
        ->and($definition->sort[0]->direction)->toBe(SortDirection::DESC);
});

it('parses relation filters including count constraints', function (): void {
    $definition = factory()->make([
        'entity' => 'customers',
        'relations' => [[
            'relation' => 'orders',
            'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
            'count_operator' => '>',
            'count' => 5,
        ]],
    ], 'customers');

    $relation = $definition->relationFilters[0];

    expect($relation->relation)->toBe('orders')
        ->and($relation->hasCountConstraint())->toBeTrue()
        ->and($relation->countOperator)->toBe(Operator::GT)
        ->and($relation->count)->toBe(5)
        ->and($relation->filters?->conditions)->toHaveCount(1);
});

it('resolves a having condition expressed as a function and field', function (): void {
    $definition = factory()->make([
        'entity' => 'orders',
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'order_count']],
        'having' => [['function' => 'count', 'field' => 'id', 'operator' => '>', 'value' => 5]],
    ], 'orders');

    expect($definition->having[0]->alias)->toBe('order_count')
        ->and($definition->having[0]->operator)->toBe(Operator::GT);
});

it('rejects a having condition that references no declared aggregate', function (): void {
    factory()->make([
        'entity' => 'orders',
        'having' => [['function' => 'sum', 'field' => 'total', 'operator' => '>', 'value' => 5]],
    ], 'orders');
})->throws(QueryValidationException::class, 'declared aggregate alias');

it('refuses a filter tree nested past the structural depth limit', function (): void {
    $payload = ['field' => 'total', 'operator' => '>', 'value' => 1];

    for ($i = 0; $i < 25; $i++) {
        $payload = ['boolean' => 'and', 'conditions' => [$payload]];
    }

    factory()->make(['entity' => 'orders', 'filters' => $payload], 'orders');
})->throws(QueryValidationException::class, 'structural depth limit');
