<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Compiler\DateRangeResolver;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Support\Clock;
use Prolaxu\IntentQL\Support\FrozenClock;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class)->group('database');

beforeEach(function (): void {
    $this->seedTestData();
    Order::query()->whereKeyNot([1, 2, 3])->delete();
});

function placeOrders(string $first, string $second, string $third): void
{
    foreach ([1 => $first, 2 => $second, 3 => $third] as $id => $placedAt) {
        Order::query()->whereKey($id)->update(['placed_at' => $placedAt]);
    }
}

/**
 * @return list<int>
 */
function ordersPlaced(string $operator, mixed $value = null): array
{
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'placed_at', 'operator' => $operator, 'value' => $value]],
        'sort' => [['field' => 'id', 'direction' => 'asc']],
    ]]);

    return IntentQL::for(Order::class)->ask('Orders by date')->get()->data()->pluck('id')->all();
}

it('treats a date without a time as the whole day', function (string $operator, mixed $value, array $expected): void {
    placeOrders('2026-03-14 23:30:00', '2026-03-15 14:30:00', '2026-03-16 00:10:00');

    expect(ordersPlaced($operator, $value))->toBe($expected);
})->with([
    'on' => ['=', '2026-03-15', [2]],
    'not on' => ['!=', '2026-03-15', [1, 3]],
    'up to' => ['<=', '2026-03-15', [1, 2]],
    'before' => ['<', '2026-03-15', [1]],
    'after' => ['>', '2026-03-15', [3]],
    'from' => ['>=', '2026-03-15', [2, 3]],
    'between' => ['between', ['2026-03-14', '2026-03-15'], [1, 2]],
]);

it('keeps an explicit time exact', function (string $operator, mixed $value, array $expected): void {
    placeOrders('2026-03-15 09:00:00', '2026-03-15 14:30:00', '2026-03-15 18:00:00');

    expect(ordersPlaced($operator, $value))->toBe($expected);
})->with([
    'up to' => ['<=', '2026-03-15 14:30:00', [1, 2]],
    'after' => ['>', '2026-03-15 14:30:00', [3]],
    'iso with offset' => ['=', '2026-03-15T20:15:00+05:45', [2]],
    'between' => ['between', ['2026-03-15 10:00:00', '2026-03-15'], [2, 3]],
]);

it('resolves dates in the configured timezone and compares them in storage time', function (string $operator, mixed $value): void {
    // 01:45 on 16 March in Kathmandu, which is 20:00 UTC on the 15th.
    app()->instance(Clock::class, new FrozenClock('2026-03-15 20:00:00', 'Asia/Kathmandu'));
    app()->forgetInstance(DateRangeResolver::class);

    // The local day runs from 18:15 UTC to 18:14:59 UTC.
    placeOrders('2026-03-15 18:00:00', '2026-03-15 19:00:00', '2026-03-16 18:30:00');

    expect(ordersPlaced($operator, $value))->toBe([2]);
})->with([
    'today' => ['today', null],
    'written date' => ['=', '2026-03-16'],
]);

it('understands a whole month, a whole year and a length of time', function (string $operator, mixed $value, array $expected): void {
    app()->instance(Clock::class, new FrozenClock('2026-03-15 12:00:00'));
    app()->forgetInstance(DateRangeResolver::class);
    placeOrders('2025-12-31 23:59:00', '2026-02-28 10:00:00', '2026-03-14 10:00:00');

    expect(ordersPlaced($operator, $value))->toBe($expected);
})->with([
    'year' => ['=', '2025', [1]],
    'year as a number' => ['=', 2026, [2, 3]],
    'month' => ['=', '2026-02', [2]],
    'after a month' => ['>', '2026-02', [3]],
    'within last' => ['within_last', '15 days', [2, 3]],
    'within last hours' => ['within_last', '27 hours', [3]],
    'older than' => ['older_than', '1 month', [1]],
    'written into the operator' => ['last_2_days', null, [3]],
    'within next' => ['within_next', '1 week', []],
]);

it('refuses dates that do not exist instead of guessing', function (mixed $value): void {
    ordersPlaced('=', $value);
})->with(['2026-02-31', '0000-00-00', '15/03/2026', 'yesterday', '2026-03-15 25:00:00', 9223372036854775807])
    ->throws(QueryValidationException::class, 'expects a date');

it('refuses a window that is not a length of time', function (mixed $value): void {
    ordersPlaced('within_last', $value);
})->with(['soon', '0 days', '9999 years', 7])->throws(QueryValidationException::class, 'length of time');
