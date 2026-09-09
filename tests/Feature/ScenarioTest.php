<?php

declare(strict_types=1);

use Prolaxu\IntentQL\AI\Exceptions\UnsupportedQueryException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class);

beforeEach(function (): void {
    $this->seedTestData();
});

it('represents "show completed orders this month"', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id', 'status', 'total'],
        'filters' => [
            ['field' => 'status', 'operator' => '=', 'value' => 'completed'],
            ['field' => 'created_at', 'operator' => 'this_month'],
        ],
    ]]);

    expect(IntentQL::for(Order::class)->ask('Show completed orders this month')->get()->count())->toBe(4);
});

it('represents "show orders above 5000"', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id', 'total'],
        'filters' => [['field' => 'total', 'operator' => '>', 'value' => 5000]],
    ]]);

    expect(IntentQL::for(Order::class)->ask('Show orders above 5000')->get()->count())->toBe(4);
});

it('represents "top 10 agents by total completed revenue this month"', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['agent_id'],
        'filters' => [
            ['field' => 'status', 'operator' => '=', 'value' => 'completed'],
            ['field' => 'created_at', 'operator' => 'this_month'],
        ],
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'sum', 'field' => 'total', 'as' => 'revenue']],
        'sort' => [['field' => 'revenue', 'direction' => 'desc']],
        'limit' => 10,
    ]]);

    $rows = IntentQL::for(Order::class)->ask('Top 10 agents by total completed revenue this month')->get()->data();

    expect($rows)->toHaveCount(2)
        ->and((float) $rows->first()->revenue)->toBe(17500.0);
});

it('represents "compare orders grouped by status"', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['status'],
        'group_by' => ['status'],
        'aggregates' => [
            ['function' => 'count', 'field' => 'id', 'as' => 'order_count'],
            ['function' => 'sum', 'field' => 'total', 'as' => 'revenue'],
        ],
        'sort' => [['field' => 'order_count', 'direction' => 'desc']],
    ]]);

    $rows = IntentQL::for(Order::class)->ask('Compare orders grouped by status')->get()->data();

    expect($rows)->toHaveCount(3)
        ->and((int) $rows->first()->order_count)->toBe(4)
        ->and($rows->first()->status)->toBe('completed');
});

it('represents "average order value by agent"', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['agent_id'],
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'avg', 'field' => 'total', 'as' => 'average_order_value']],
        'sort' => [['field' => 'average_order_value', 'direction' => 'desc']],
    ]]);

    $rows = IntentQL::for(Order::class)->ask('Average order value by agent')->get()->data();

    expect($rows)->toHaveCount(2)
        ->and(round((float) $rows->first()->average_order_value, 2))->toBe(7166.67);
});

it('represents "show orders created yesterday"', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'created_at', 'operator' => 'yesterday']],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Show orders created yesterday')->get();

    expect($result->sql())->toContain('"orders"."created_at" between ? and ?')
        ->and($result->bindings()[0]->toDateString())->toBe(now()->subDay()->toDateString());
});

it('represents "show customers with more than 2 orders" through a relation count', function (): void {
    IntentQL::fake([[
        'entity' => 'customers',
        'select' => ['id', 'name'],
        'relations' => [['relation' => 'orders', 'count_operator' => '>', 'count' => 2]],
    ]]);

    $rows = IntentQL::for(Customer::class)
        ->allowRelations(['orders'])
        ->ask('Show customers with more than 2 orders')
        ->get()
        ->data();

    expect($rows->pluck('name')->all())->toBe(['Ram']);
});

it('represents "agents with more than 2 completed orders" through having', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['agent_id'],
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'completed_orders']],
        'having' => [['alias' => 'completed_orders', 'operator' => '>', 'value' => 2]],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Agents with more than 2 completed orders')->get();

    expect($result->sql())->toContain('having COUNT("orders"."id") > ?')
        ->and($result->count())->toBe(1)
        ->and((int) $result->data()->first()->completed_orders)->toBe(3);
});

it('represents "orders from customers in Nepal"', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
        'relations' => [[
            'relation' => 'customer',
            'filters' => [['field' => 'country', 'operator' => '=', 'value' => 'Nepal']],
        ]],
    ]]);

    $result = IntentQL::for(Order::class)
        ->allowRelations(['customer'])
        ->ask('Show completed orders where customer country is Nepal')
        ->get();

    expect($result->count())->toBe(4);
});

it('represents "top products ordered by customers from Kathmandu"', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id', 'total'],
        'relations' => [
            ['relation' => 'customer', 'filters' => [['field' => 'city', 'operator' => '=', 'value' => 'Kathmandu']]],
            ['relation' => 'items.product', 'filters' => [['field' => 'name', 'operator' => 'contains', 'value' => 'Monitor']]],
        ],
        'sort' => [['field' => 'total', 'direction' => 'desc']],
    ]]);

    $result = IntentQL::for(Order::class)
        ->allowRelations(['customer', 'items.product'])
        ->ask('Top products ordered by customers from Kathmandu')
        ->get();

    expect($result->count())->toBe(3);
});

it('reports a request it cannot represent instead of guessing', function (): void {
    IntentQL::fake([[
        'error' => [
            'code' => 'UNSUPPORTED_QUERY',
            'message' => 'A running month-over-month comparison cannot be expressed with the available schema.',
        ],
    ]]);

    IntentQL::for(Order::class)->ask('Show month over month growth as a percentage')->get();
})->throws(UnsupportedQueryException::class, 'cannot be expressed');
