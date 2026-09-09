<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\AI\Providers\FakeLanguageModel;
use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Exceptions\MissingPromptException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\QueryResult;
use Prolaxu\IntentQL\Support\Limits;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class);

beforeEach(function (): void {
    $this->seedTestData();
});

it('answers a grouped revenue question end to end', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['agent_id'],
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
        'group_by' => ['agent_id'],
        'aggregates' => [
            ['function' => 'count', 'field' => 'id', 'as' => 'total_orders'],
            ['function' => 'sum', 'field' => 'total', 'as' => 'revenue'],
        ],
        'sort' => [['field' => 'revenue', 'direction' => 'desc']],
        'limit' => 10,
    ]]);

    $result = IntentQL::for(Order::class)
        ->ask('Show completed orders grouped by agent with revenue')
        ->get();

    expect($result)->toBeInstanceOf(QueryResult::class)
        ->and($result->count())->toBe(2)
        ->and((float) $result->data()->first()->revenue)->toBe(17500.0)
        ->and((int) $result->data()->first()->total_orders)->toBe(3)
        ->and($result->sql())->toContain('group by "orders"."agent_id"');
});

it('returns hydrated models for a plain query', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id', 'status', 'total'],
        'filters' => [['field' => 'total', 'operator' => '>', 'value' => 8000]],
        'sort' => [['field' => 'total', 'direction' => 'desc']],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Show orders above 8000')->get();

    expect($result->data()->first())->toBeInstanceOf(Order::class)
        ->and($result->count())->toBe(2)
        ->and((float) $result->data()->first()->total)->toBe(12000.0);
});

it('explains without executing', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
    ]]);

    $connection = Order::query()->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $explanation = IntentQL::for(Order::class)->prompt('Show completed orders')->explain();

    $selectsFromOrders = array_filter(
        $connection->getQueryLog(),
        fn (array $entry): bool => str_starts_with($entry['query'], 'select "orders"'),
    );

    expect($explanation)->toHaveKeys(['query', 'sql', 'bindings'])
        ->and($explanation['query'])->toBeInstanceOf(QueryDefinition::class)
        ->and($explanation['sql'])->toContain('"orders"."status" = ?')
        ->and($explanation['bindings'])->toBe(['completed'])
        ->and($selectsFromOrders)->toBeEmpty();
});

it('exposes the compiled query for inspection', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id']]]);

    $compiled = IntentQL::for(Order::class)->prompt('All orders')->compile();

    expect($compiled)->toBeInstanceOf(CompiledQuery::class)
        ->and($compiled->builder())->toBeInstanceOf(Builder::class)
        ->and($compiled->toSql())->toContain('select "orders"."id" from "orders"');
});

it('requires a prompt before running', function (): void {
    IntentQL::fake([['entity' => 'orders']]);

    IntentQL::for(Order::class)->get();
})->throws(MissingPromptException::class);

it('caps the row count when the caller sets a limit', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id'], 'limit' => 500]]);

    $result = IntentQL::for(Order::class)->prompt('Every order')->limit(2)->get();

    expect($result->definition()->limit)->toBe(2)
        ->and($result->count())->toBe(2);
});

it('applies a caller supplied scope after validation', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'agent_id']]]);

    $result = IntentQL::for(Order::class)
        ->prompt('Every order')
        ->scope(fn (Builder $query) => $query->where('agent_id', 1))
        ->get();

    expect($result->count())->toBe(3)
        ->and($result->sql())->toContain('"agent_id" = ?');
});

it('passes only allowed fields to the planner and rejects the rest', function (): void {
    $planner = IntentQL::fake([['entity' => 'orders', 'select' => ['status', 'total']]]);

    IntentQL::for(Order::class)
        ->allowFields(['id', 'agent_id', 'status', 'total', 'created_at'])
        ->prompt('Show completed orders this month grouped by agent with revenue')
        ->get();

    $schema = $planner->lastPrompt()?->schema;
    $fields = array_column($schema['fields'], 'name');

    expect($fields)->toBe(['id', 'agent_id', 'status', 'total', 'created_at'])
        ->and($fields)->not->toContain('internal_cost');
});

it('answers a relation question about a related entity', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id', 'total'],
        'relations' => [[
            'relation' => 'customer',
            'filters' => [['field' => 'city', 'operator' => '=', 'value' => 'Kathmandu']],
        ]],
    ]]);

    $result = IntentQL::for(Order::class)
        ->allowRelations(['customer'])
        ->ask('Show Kathmandu orders')
        ->get();

    expect($result->count())->toBe(3);
});

it('answers a relation count question', function (): void {
    IntentQL::fake([[
        'entity' => 'customers',
        'select' => ['id', 'name'],
        'relations' => [['relation' => 'orders', 'count_operator' => '>', 'count' => 2]],
    ]]);

    $result = IntentQL::for(Customer::class)
        ->allowRelations(['orders'])
        ->ask('Show customers with more than 2 orders')
        ->get();

    expect($result->count())->toBe(1)
        ->and($result->data()->first()->name)->toBe('Ram');
});

it('resolves relative dates against real rows', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'created_at', 'operator' => 'this_month']],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Show orders created this month')->get();

    expect($result->count())->toBe(5);
});

it('swaps the planner per query without touching the engine', function (): void {
    IntentQL::forgetOverride();

    $planner = new FakeLanguageModel([
        ['entity' => 'orders', 'select' => ['id']],
    ]);

    $result = IntentQL::for(Order::class)->provider($planner)->prompt('All orders')->get();

    expect($result->count())->toBe(6)
        ->and($planner->received())->toHaveCount(1);
});

it('serializes a result for an api response', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id', 'status'],
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'cancelled']],
    ]]);

    $payload = json_decode(json_encode(
        IntentQL::for(Order::class)->ask('Cancelled orders')->get()
    ), true);

    expect($payload)->toHaveKeys(['data', 'definition', 'sql', 'bindings'])
        ->and($payload['definition']['entity'])->toBe('orders')
        ->and($payload['bindings'])->toBe(['cancelled'])
        ->and($payload['data'])->toHaveCount(1);
});

it('honours the configured maximum result ceiling', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id'], 'limit' => 10000]]);

    $result = IntentQL::for(Order::class)->prompt('Everything')->get();

    expect($result->definition()->limit)->toBe(app(Limits::class)->maxResults);
});
