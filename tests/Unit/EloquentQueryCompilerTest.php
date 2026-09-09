<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Compiler\DateRangeResolver;
use Prolaxu\IntentQL\Compiler\EloquentQueryCompiler;
use Prolaxu\IntentQL\Exceptions\UnsafeQueryException;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\QueryDefinitionFactory;
use Prolaxu\IntentQL\Schema\EntityInspector;
use Prolaxu\IntentQL\Support\FrozenClock;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Validation\QueryConstraints;
use Prolaxu\IntentQL\Validation\QueryNormalizer;
use Prolaxu\IntentQL\Validation\QueryValidator;

const FROZEN_NOW = '2026-03-15 13:45:00';

function entityFor(string $model): EntityMetadata
{
    return app(EntityInspector::class)->inspect($model)->restrict();
}

/**
 * @param  array<string, mixed>  $payload
 */
function compilePayload(array $payload, string $model = Order::class, string $now = FROZEN_NOW): CompiledQuery
{
    $entity = entityFor($model);
    $constraints = new QueryConstraints;

    $definition = (new QueryDefinitionFactory)->make($payload, $entity->table);
    $definition = app(QueryNormalizer::class)->normalize($definition, $entity, $constraints);

    app(QueryValidator::class)->validate($definition, $entity, $constraints);

    $compiler = new EloquentQueryCompiler(
        new DateRangeResolver(new FrozenClock(CarbonImmutable::parse($now)), 'monday'),
    );

    return $compiler->compile($definition, $entity);
}

it('compiles the flagship grouped aggregate query', function (): void {
    $compiled = compilePayload([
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

    expect($compiled->toSql())
        ->toContain('select "orders"."agent_id"')
        ->toContain('COUNT("orders"."id") as "total_orders"')
        ->toContain('SUM("orders"."total") as "revenue"')
        ->toContain('"orders"."status" = ?')
        ->toContain('"orders"."total" > ?')
        ->toContain('"orders"."created_at" between ? and ?')
        ->toContain('group by "orders"."agent_id"')
        ->toContain('order by "revenue" desc')
        ->toContain('limit 100');
});

it('binds every value instead of inlining it', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'filters' => [
            ['field' => 'status', 'operator' => '=', 'value' => 'completed'],
            ['field' => 'total', 'operator' => '>', 'value' => 5000],
        ],
    ]);

    expect($compiled->bindings())->toBe(['completed', 5000.0])
        ->and($compiled->toSql())->not->toContain('completed');
});

it('keeps the model global scopes, so soft deleted rows stay excluded', function (): void {
    expect(compilePayload(['entity' => 'orders'])->toSql())
        ->toContain('"orders"."deleted_at" is null');
});

it('selects only the visible columns when the planner selects nothing', function (): void {
    $sql = compilePayload(['entity' => 'orders'])->toSql();

    expect($sql)->toContain('"orders"."status"')
        ->and($sql)->not->toContain('select *');
});

it('resolves relative date operators through the injected clock', function (string $operator, string $start, string $end): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'filters' => [['field' => 'placed_at', 'operator' => $operator]],
    ]);

    expect($compiled->toSql())->toContain('"orders"."placed_at" between ? and ?')
        ->and($compiled->bindings()[0]->format('Y-m-d H:i:s'))->toBe($start)
        ->and($compiled->bindings()[1]->format('Y-m-d H:i:s'))->toBe($end);
})->with([
    ['today', '2026-03-15 00:00:00', '2026-03-15 23:59:59'],
    ['yesterday', '2026-03-14 00:00:00', '2026-03-14 23:59:59'],
    ['this_week', '2026-03-09 00:00:00', '2026-03-15 23:59:59'],
    ['last_week', '2026-03-02 00:00:00', '2026-03-08 23:59:59'],
    ['this_month', '2026-03-01 00:00:00', '2026-03-31 23:59:59'],
    ['last_month', '2026-02-01 00:00:00', '2026-02-28 23:59:59'],
    ['this_year', '2026-01-01 00:00:00', '2026-12-31 23:59:59'],
    ['last_year', '2025-01-01 00:00:00', '2025-12-31 23:59:59'],
]);

it('compiles nested boolean groups into parenthesised conditions', function (): void {
    $compiled = compilePayload([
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
    ]);

    expect($compiled->toSql())
        ->toContain('"orders"."status" = ? and ("orders"."total" > ? or "orders"."priority" = ?)')
        ->and($compiled->bindings())->toBe(['completed', 10000.0, true]);
});

it('escapes like wildcards so a value stays literal', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'filters' => [['field' => 'status', 'operator' => 'contains', 'value' => '100%_off']],
    ]);

    expect($compiled->toSql())->toContain('"orders"."status" like ? escape \'!\'')
        ->and($compiled->bindings())->toBe(['%100!%!_off%']);
});

it('builds the right like pattern for each text operator', function (string $operator, string $pattern): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'filters' => [['field' => 'status', 'operator' => $operator, 'value' => 'comp']],
    ]);

    expect($compiled->bindings())->toBe([$pattern]);
})->with([
    ['contains', '%comp%'],
    ['starts_with', 'comp%'],
    ['ends_with', '%comp'],
]);

it('compiles in, not_in, between and null checks', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'filters' => [
            ['field' => 'agent_id', 'operator' => 'in', 'value' => [1, 2, 3]],
            ['field' => 'customer_id', 'operator' => 'not_in', 'value' => [9]],
            ['field' => 'total', 'operator' => 'between', 'value' => [100, 500]],
            ['field' => 'placed_at', 'operator' => 'is_null'],
        ],
    ]);

    expect($compiled->toSql())
        ->toContain('"orders"."agent_id" in (?, ?, ?)')
        ->toContain('"orders"."customer_id" not in (?)')
        ->toContain('"orders"."total" between ? and ?')
        ->toContain('"orders"."placed_at" is null')
        ->and($compiled->bindings())->toBe([1, 2, 3, 9, 100.0, 500.0]);
});

it('compiles relation filters into a where exists subquery', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'relations' => [[
            'relation' => 'customer',
            'filters' => [['field' => 'city', 'operator' => '=', 'value' => 'Kathmandu']],
        ]],
    ]);

    expect($compiled->toSql())
        ->toContain('exists (select * from "customers"')
        ->toContain('"customers"."city" = ?')
        ->and($compiled->bindings())->toBe(['Kathmandu']);
});

it('compiles a nested relation path', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'relations' => [[
            'relation' => 'items.product',
            'filters' => [['field' => 'sku', 'operator' => '=', 'value' => 'SKU-1']],
        ]],
    ]);

    expect($compiled->toSql())
        ->toContain('from "order_items"')
        ->toContain('from "products"')
        ->toContain('"products"."sku" = ?');
});

it('compiles a relation count constraint', function (): void {
    $compiled = compilePayload(
        ['entity' => 'customers', 'relations' => [['relation' => 'orders', 'count_operator' => '>', 'count' => 5]]],
        Customer::class,
    );

    expect($compiled->toSql())->toContain('select count(*) from "orders"')->toContain(') > 5');
});

it('compiles a negated relation filter', function (): void {
    $compiled = compilePayload(
        ['entity' => 'customers', 'relations' => [['relation' => 'orders', 'negated' => true]]],
        Customer::class,
    );

    expect($compiled->toSql())->toContain('not exists (select * from "orders"');
});

it('expands having into the aggregate expression rather than the alias', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'orders_count']],
        'having' => [['alias' => 'orders_count', 'operator' => '>', 'value' => 5]],
    ]);

    expect($compiled->toSql())->toContain('having COUNT("orders"."id") > ?')
        ->and($compiled->bindings())->toContain(5);
});

it('compiles count(*) when no aggregate field is given', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'group_by' => ['status'],
        'aggregates' => [['function' => 'count', 'as' => 'row_count']],
    ]);

    expect($compiled->toSql())->toContain('COUNT(*) as "row_count"');
});

it('compiles a distinct aggregate', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'group_by' => ['status'],
        'aggregates' => [['function' => 'count', 'field' => 'agent_id', 'as' => 'agents', 'distinct' => true]],
    ]);

    expect($compiled->toSql())->toContain('COUNT(distinct "orders"."agent_id") as "agents"');
});

it('treats an injection payload in a value as plain data', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => "completed'; DROP TABLE orders;--"]],
    ]);

    expect($compiled->toSql())->toContain('"orders"."status" = ?')
        ->and($compiled->toSql())->not->toContain('DROP')
        ->and($compiled->bindings())->toBe(["completed'; DROP TABLE orders;--"]);
});

it('refuses to compile a definition carrying a non-identifier column', function (): void {
    $entity = entityFor(Order::class);

    $definition = new QueryDefinition(entity: 'orders', select: ['total; drop table orders']);

    (new EloquentQueryCompiler(new DateRangeResolver(new FrozenClock(CarbonImmutable::parse(FROZEN_NOW)))))
        ->compile($definition, $entity);
})->throws(UnsafeQueryException::class, 'is not a valid column identifier');

it('exposes sql and bindings for debugging without executing', function (): void {
    $compiled = compilePayload([
        'entity' => 'orders',
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
    ]);

    expect($compiled->toArray())->toHaveKeys(['sql', 'bindings'])
        ->and($compiled->toRawSql())->toContain("'completed'")
        ->and($compiled->builder())->toBeInstanceOf(Builder::class);
});
