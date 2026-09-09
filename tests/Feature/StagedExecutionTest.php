<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class);

beforeEach(function (): void {
    $this->seedTestData();
});

it('routes on demand without planning', function (): void {
    $planner = IntentQL::fake([['entity' => 'orders']]);

    $query = IntentQL::across([Order::class, Customer::class])->prompt('Show orders above 5000');
    $candidate = $query->resolveEntity();

    expect($candidate->model)->toBe(Order::class)
        ->and($planner->received())->toHaveCount(1);
});

it('reuses the routing decision when compiling', function (): void {
    $planner = IntentQL::fake([
        ['entity' => 'orders'],
        ['entity' => 'orders', 'select' => ['id', 'total']],
    ]);

    $query = IntentQL::across([Order::class, Customer::class])->prompt('Show orders');
    $query->resolveEntity();
    $compiled = $query->compile();

    expect($planner->received())->toHaveCount(2)
        ->and($compiled->toSql())->toContain('from "orders"');
});

it('streams one report per routed task', function (): void {
    IntentQL::fake([
        ['tasks' => [
            ['entity' => 'orders', 'prompt' => 'Show orders above 5000'],
            ['entity' => 'customers', 'prompt' => 'List customers'],
        ]],
        ['entity' => 'orders', 'select' => ['id', 'total']],
        ['entity' => 'customers', 'select' => ['id', 'name']],
    ]);

    $seen = [];

    foreach (IntentQL::across([Order::class, Customer::class])->prompt('orders and customers')->getEach() as $report) {
        $seen[] = [$report->entity?->name, $report->succeeded(), $report->result?->count()];
    }

    expect($seen)->toBe([['orders', true, 6], ['customers', true, 3]]);
});

it('executes a query that was compiled earlier', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'total']]]);

    $compiled = IntentQL::for(Order::class)->prompt('Show orders')->compile();
    $result = IntentQL::execute($compiled, Order::class);

    expect($result->count())->toBe(6)
        ->and($result->model())->toBe(Order::class)
        ->and($result->definition()->select)->toBe(['id', 'total']);
});

it('executes an aggregated query compiled earlier as plain rows', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['status'],
        'group_by' => ['status'],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'order_count']],
    ]]);

    $result = IntentQL::execute(IntentQL::for(Order::class)->prompt('by status')->compile());

    expect($result->count())->toBe(3)
        ->and($result->data()->first())->not->toBeInstanceOf(Order::class);
});
