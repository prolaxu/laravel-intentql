<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\SqlServerConnection;
use Prolaxu\IntentQL\Compiler\EloquentQueryCompiler;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Query\DateBucket;
use Prolaxu\IntentQL\Support\DateGranularity;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class)->group('database');

beforeEach(function (): void {
    $this->seedTestData();
});

function trendPayload(string $granularity = 'month'): array
{
    return [
        'entity' => 'orders',
        'date_buckets' => [['field' => 'created_at', 'granularity' => $granularity, 'as' => 'period']],
        'aggregates' => [
            ['function' => 'count', 'field' => 'id', 'as' => 'orders'],
            ['function' => 'sum', 'field' => 'total', 'as' => 'revenue'],
        ],
        'sort' => [['field' => 'period', 'direction' => 'asc']],
    ];
}

it('turns a date column into a grouped period', function (): void {
    IntentQL::fake([trendPayload()]);

    $result = IntentQL::for(Order::class)->ask('Order trend by month')->get();

    expect($result->sql())
        ->toContain('group by')
        ->and($result->definition()->buckets[0]->granularity)->toBe(DateGranularity::MONTH)
        ->and($result->count())->toBeGreaterThan(0);

    $row = $result->data()->first();

    expect($row->period)->toMatch('/^\d{4}-\d{2}$/')
        ->and((int) $row->orders)->toBeGreaterThan(0);
});

it('supports every granularity', function (string $granularity, string $pattern): void {
    IntentQL::fake([trendPayload($granularity)]);

    $rows = IntentQL::for(Order::class)->ask("Order trend by {$granularity}")->get()->data();

    expect($rows->first()->period)->toMatch($pattern);
})->with([
    ['day', '/^\d{4}-\d{2}-\d{2}$/'],
    ['week', '/^\d{4}-W\d{1,2}$/'],
    ['month', '/^\d{4}-\d{2}$/'],
    ['quarter', '/^\d{4}-Q[1-4]$/'],
    ['year', '/^\d{4}$/'],
]);

it('labels weeks by ISO year and week', function (string $date, string $week): void {
    Order::query()->update(['created_at' => $date.' 12:00:00']);
    IntentQL::fake([trendPayload('week')]);

    $rows = IntentQL::for(Order::class)->ask('Order trend by week')->get()->data();

    expect($rows->pluck('period')->all())->toBe([$week]);
})->with([
    'monday in the next ISO year' => ['2024-12-30', '2025-W01'],
    'friday in the previous ISO year' => ['2027-01-01', '2026-W53'],
    'sunday closes the week' => ['2026-03-15', '2026-W11'],
    'monday opens the week' => ['2026-03-16', '2026-W12'],
]);

it('builds week and quarter labels SQL Server can evaluate', function (string $granularity, string $expected): void {
    $builder = new Builder(new QueryBuilder(new SqlServerConnection(static fn () => null, config: ['driver' => 'sqlsrv'])));
    $builder->setModel(new Order);

    $expression = (new ReflectionMethod(EloquentQueryCompiler::class, 'bucketExpression'))->invoke(
        app(EloquentQueryCompiler::class),
        $builder,
        new DateBucket('placed_at', DateGranularity::from($granularity), 'period'),
    );

    expect($expression)->toBe($expected);
})->with([
    ['week', "concat(year(dateadd(day, 26 - datepart(iso_week, [orders].[placed_at]), [orders].[placed_at])), '-W', right(concat('0', datepart(iso_week, [orders].[placed_at])), 2))"],
    ['quarter', "concat(year([orders].[placed_at]), '-Q', datepart(quarter, [orders].[placed_at]))"],
]);

it('accepts loose granularity words a planner might use', function (): void {
    expect(DateGranularity::tryFromLoose('monthly'))->toBe(DateGranularity::MONTH)
        ->and(DateGranularity::tryFromLoose('WEEKLY'))->toBe(DateGranularity::WEEK)
        ->and(DateGranularity::tryFromLoose('hourly'))->toBeNull();
});

it('rejects a bucket over a non-date column', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'date_buckets' => [['field' => 'status', 'granularity' => 'month', 'as' => 'period']],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'orders']],
    ]]);

    IntentQL::for(Order::class)->ask('trend by status')->get();
})->throws(QueryValidationException::class, 'requires a date or datetime field');

it('rejects an unknown granularity', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'date_buckets' => [['field' => 'created_at', 'granularity' => 'fortnight', 'as' => 'period']],
    ]]);

    IntentQL::for(Order::class)->ask('trend by fortnight')->get();
})->throws(QueryValidationException::class, 'unsupported granularity');

it('rejects a bucket alias that collides with a column', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'date_buckets' => [['field' => 'created_at', 'granularity' => 'month', 'as' => 'status']],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'orders']],
    ]]);

    IntentQL::for(Order::class)->ask('trend')->get();
})->throws(QueryValidationException::class, 'collides with a real column');

it('rejects a bucket alias that collides with an aggregate alias', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'date_buckets' => [['field' => 'created_at', 'granularity' => 'month', 'as' => 'orders']],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'orders']],
    ]]);

    IntentQL::for(Order::class)->ask('trend')->get();
})->throws(QueryValidationException::class, 'collides with an aggregate alias');

it('combines a bucket with a plain grouped column', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['status'],
        'group_by' => ['status'],
        'date_buckets' => [['field' => 'created_at', 'granularity' => 'month', 'as' => 'period']],
        'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'orders']],
        'sort' => [['field' => 'period', 'direction' => 'asc']],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Monthly orders by status')->get();

    expect($result->sql())->toContain('group by')
        ->and($result->data()->first()->status)->not->toBeNull()
        ->and($result->data()->first()->period)->toMatch('/^\d{4}-\d{2}$/');
});

it('round-trips buckets through the definition array', function (): void {
    IntentQL::fake([trendPayload()]);

    $definition = IntentQL::for(Order::class)->ask('trend')->get()->definition()->toArray();

    expect($definition['date_buckets'])->toBe([
        ['field' => 'created_at', 'granularity' => 'month', 'as' => 'period'],
    ]);
});
