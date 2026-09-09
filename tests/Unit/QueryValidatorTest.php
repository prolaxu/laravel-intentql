<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Query\Having;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\QueryDefinitionFactory;
use Prolaxu\IntentQL\Schema\EntityInspector;
use Prolaxu\IntentQL\Support\Limits;
use Prolaxu\IntentQL\Support\Operator;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Validation\QueryConstraints;
use Prolaxu\IntentQL\Validation\QueryNormalizer;
use Prolaxu\IntentQL\Validation\QueryValidator;

/**
 * @param  array<string, mixed>  $payload
 */
function validated(array $payload, string $model = Order::class, ?QueryConstraints $constraints = null): QueryDefinition
{
    $constraints ??= new QueryConstraints;
    $entity = app(EntityInspector::class)->inspect($model)->restrict(
        allowFields: $constraints->allowFields,
        denyFields: $constraints->denyFields,
        allowRelations: $constraints->rootRelations(),
        denyRelations: $constraints->denyRelations,
    );

    $definition = (new QueryDefinitionFactory)->make($payload, $entity->table);
    $definition = app(QueryNormalizer::class)->normalize($definition, $entity, $constraints);

    app(QueryValidator::class)->validate($definition, $entity, $constraints);

    return $definition;
}

it('accepts a well formed grouped aggregate query', function (): void {
    $definition = validated([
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
    ]);

    expect($definition->limit)->toBe(100);
});

it('rejects a hallucinated column', function (): void {
    validated([
        'entity' => 'orders',
        'filters' => [['field' => 'profit_margin', 'operator' => '>', 'value' => 5]],
    ]);
})->throws(QueryValidationException::class, 'Unknown or disallowed field [profit_margin]');

it('rejects a text operator on a numeric column', function (): void {
    validated([
        'entity' => 'orders',
        'filters' => [['field' => 'total', 'operator' => 'contains', 'value' => '50']],
    ]);
})->throws(QueryValidationException::class, 'Operator [contains] cannot be applied to field [total]');

it('rejects a relative date operator on a string column', function (): void {
    validated([
        'entity' => 'orders',
        'filters' => [['field' => 'status', 'operator' => 'this_month']],
    ]);
})->throws(QueryValidationException::class, 'Operator [this_month] cannot be applied');

it('rejects a value whose type does not match the column', function (): void {
    validated([
        'entity' => 'orders',
        'filters' => [['field' => 'total', 'operator' => '>', 'value' => 'not-a-number']],
    ]);
})->throws(QueryValidationException::class, 'expects a number');

it('rejects between with the wrong number of bounds', function (): void {
    validated([
        'entity' => 'orders',
        'filters' => [['field' => 'total', 'operator' => 'between', 'value' => [100]]],
    ]);
})->throws(QueryValidationException::class, 'exactly two values');

it('rejects an array value for a scalar operator', function (): void {
    validated([
        'entity' => 'orders',
        'filters' => [['field' => 'total', 'operator' => '>', 'value' => [1, 2]]],
    ]);
})->throws(QueryValidationException::class, 'expects a single value');

it('rejects sum over a non numeric column', function (): void {
    validated([
        'entity' => 'orders',
        'aggregates' => [['function' => 'sum', 'field' => 'status', 'as' => 'total_status']],
    ]);
})->throws(QueryValidationException::class, 'Aggregate [sum] cannot be applied to field [status]');

it('rejects an aggregate over a hallucinated column', function (): void {
    validated([
        'entity' => 'orders',
        'aggregates' => [['function' => 'sum', 'field' => 'profit', 'as' => 'total_profit']],
    ]);
})->throws(QueryValidationException::class, 'Unknown or disallowed field [profit]');

it('rejects an aggregate alias that collides with a real column', function (): void {
    validated([
        'entity' => 'orders',
        'aggregates' => [['function' => 'sum', 'field' => 'total', 'as' => 'status']],
    ]);
})->throws(QueryValidationException::class, 'collides with a real column');

it('rejects duplicate aggregate aliases', function (): void {
    validated([
        'entity' => 'orders',
        'aggregates' => [
            ['function' => 'sum', 'field' => 'total', 'as' => 'revenue'],
            ['function' => 'avg', 'field' => 'total', 'as' => 'revenue'],
        ],
    ]);
})->throws(QueryValidationException::class, 'declared more than once');

it('rejects a sort field that is neither grouped nor an aggregate alias', function (): void {
    validated([
        'entity' => 'orders',
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'orders_count']],
        'sort' => [['field' => 'total', 'direction' => 'desc']],
    ]);
})->throws(QueryValidationException::class, 'must be a grouped column or a declared aggregate alias');

it('rejects a sort over an unknown column', function (): void {
    validated(['entity' => 'orders', 'sort' => [['field' => 'nope', 'direction' => 'asc']]]);
})->throws(QueryValidationException::class, 'Unknown or disallowed field [nope]');

it('accepts sorting by an approved aggregate alias', function (): void {
    $definition = validated([
        'entity' => 'orders',
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'sum', 'field' => 'total', 'as' => 'revenue']],
        'sort' => [['field' => 'revenue', 'direction' => 'desc']],
    ]);

    expect($definition->sort[0]->field)->toBe('revenue');
});

it('rejects selecting an ungrouped column alongside aggregates', function (): void {
    validated([
        'entity' => 'orders',
        'select' => ['status'],
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'orders_count']],
    ]);
})->throws(QueryValidationException::class, 'is not grouped by');

it('rejects a having condition that references no declared aggregate', function (): void {
    $entity = app(EntityInspector::class)->inspect(Order::class);

    $definition = new QueryDefinition(
        entity: 'orders',
        groupBy: ['agent_id'],
        aggregates: [],
        having: [new Having('revenue', Operator::GT, 10)],
    );

    app(QueryValidator::class)->validate($definition, $entity, new QueryConstraints);
})->throws(QueryValidationException::class, 'not a declared aggregate alias');

it('rejects the wrong value type on a having condition', function (): void {
    validated([
        'entity' => 'orders',
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'orders_count']],
        'having' => [['alias' => 'orders_count', 'operator' => '>', 'value' => 'many']],
    ]);
})->throws(QueryValidationException::class, 'expects an integer');

it('rejects a denied field even though it exists in the database', function (): void {
    validated(
        ['entity' => 'orders', 'select' => ['internal_cost']],
        Order::class,
        (new QueryConstraints)->denyingFields(['internal_cost']),
    );
})->throws(QueryValidationException::class, 'Unknown or disallowed field [internal_cost]');

it('rejects a field outside an explicit allow list', function (): void {
    validated(
        ['entity' => 'orders', 'select' => ['total']],
        Order::class,
        (new QueryConstraints)->allowingFields(['id', 'status']),
    );
})->throws(QueryValidationException::class, 'Unknown or disallowed field [total]');

it('rejects a query aimed at another table', function (): void {
    validated(['entity' => 'users', 'select' => ['id']]);
})->throws(QueryValidationException::class, 'The planner targeted entity [users]');

it('rejects an unknown relation', function (): void {
    validated([
        'entity' => 'orders',
        'relations' => [['relation' => 'suppliers', 'filters' => [['field' => 'name', 'operator' => '=', 'value' => 'x']]]],
    ]);
})->throws(QueryValidationException::class, 'Unknown or untraversable relation [suppliers]');

it('rejects a relation outside the allow list', function (): void {
    validated(
        ['entity' => 'orders', 'relations' => [['relation' => 'agent']]],
        Order::class,
        (new QueryConstraints)->allowingRelations(['customer']),
    );
})->throws(QueryValidationException::class, 'Relation [agent] is not allowed');

it('rejects an unknown field inside a relation filter', function (): void {
    validated([
        'entity' => 'orders',
        'relations' => [['relation' => 'customer', 'filters' => [['field' => 'salary', 'operator' => '=', 'value' => 1]]]],
    ]);
})->throws(QueryValidationException::class, 'Unknown or disallowed field [salary] referenced in relation [customer]');

it('rejects a relation nested past the depth limit', function (): void {
    validated([
        'entity' => 'orders',
        'relations' => [['relation' => 'items.product.category', 'filters' => [['field' => 'name', 'operator' => '=', 'value' => 'x']]]],
    ]);
})->throws(QueryValidationException::class, 'Unknown or untraversable relation [items.product.category]');

it('accepts a relation path within the depth limit', function (): void {
    $definition = validated([
        'entity' => 'orders',
        'relations' => [['relation' => 'items.product', 'filters' => [['field' => 'sku', 'operator' => '=', 'value' => 'ABC']]]],
    ]);

    expect($definition->relationFilters[0]->relation)->toBe('items.product');
});

it('rejects counting a relation that returns a single record', function (): void {
    validated([
        'entity' => 'orders',
        'relations' => [['relation' => 'customer', 'count_operator' => '>', 'count' => 2]],
    ]);
})->throws(QueryValidationException::class, 'cannot be counted');

it('counts a to-many relation', function (): void {
    $definition = validated(
        ['entity' => 'customers', 'relations' => [['relation' => 'orders', 'count_operator' => '>', 'count' => 5]]],
        Customer::class,
    );

    expect($definition->relationFilters[0]->count)->toBe(5);
});

it('rejects a filter tree deeper than the configured maximum', function (): void {
    $payload = ['field' => 'total', 'operator' => '>', 'value' => 1];

    for ($i = 0; $i < 8; $i++) {
        $payload = ['boolean' => 'and', 'conditions' => [$payload]];
    }

    validated(['entity' => 'orders', 'filters' => $payload]);
})->throws(QueryValidationException::class, 'levels deep, exceeding the maximum');

it('rejects more filters than the configured maximum', function (): void {
    $conditions = array_fill(0, 30, ['field' => 'total', 'operator' => '>', 'value' => 1]);

    validated(['entity' => 'orders', 'filters' => $conditions]);
})->throws(QueryValidationException::class, 'conditions, exceeding the maximum');

it('rejects more in values than the configured maximum', function (): void {
    validated([
        'entity' => 'orders',
        'filters' => [['field' => 'agent_id', 'operator' => 'in', 'value' => range(1, 200)]],
    ]);
})->throws(QueryValidationException::class, 'more than the configured maximum');

it('clamps the row limit to the configured ceiling', function (): void {
    expect(validated(['entity' => 'orders', 'limit' => 999999])->limit)
        ->toBe(app(Limits::class)->maxResults);
});

it('applies the default limit when the planner omits one', function (): void {
    expect(validated(['entity' => 'orders'])->limit)->toBe(app(Limits::class)->defaultResults);
});

it('caps the limit at a per-query ceiling', function (): void {
    $definition = validated(
        ['entity' => 'orders', 'limit' => 500],
        Order::class,
        (new QueryConstraints)->withMaxResults(20),
    );

    expect($definition->limit)->toBe(20);
});

it('coerces planner values into the column type', function (): void {
    $definition = validated([
        'entity' => 'orders',
        'filters' => [
            ['field' => 'total', 'operator' => '>', 'value' => '5000'],
            ['field' => 'priority', 'operator' => '=', 'value' => 'true'],
            ['field' => 'agent_id', 'operator' => '=', 'value' => '7'],
        ],
    ]);

    expect($definition->filters?->conditions[0]->value)->toBe(5000.0)
        ->and($definition->filters?->conditions[1]->value)->toBeTrue()
        ->and($definition->filters?->conditions[2]->value)->toBe(7);
});
