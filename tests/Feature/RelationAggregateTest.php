<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class)->group('database');

beforeEach(function (): void {
    $this->seedTestData();
    Customer::create(['name' => 'Nobody', 'country' => 'Nepal']);
});

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function spentPlan(array $extra = []): array
{
    return [
        'entity' => 'customers',
        'select' => ['name'],
        'aggregates' => [[
            'function' => 'sum', 'relation' => 'orders', 'field' => 'total', 'as' => 'spent',
            'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
        ]],
        'sort' => [['field' => 'spent', 'direction' => 'desc'], ['field' => 'name', 'direction' => 'asc']],
        ...$extra,
    ];
}

it('gives each row a total over its related records', function (): void {
    IntentQL::fake([spentPlan()]);

    $rows = IntentQL::for(Customer::class)->ask('What each customer spent')->get()->data();

    expect($rows->first())->toBeInstanceOf(Customer::class)
        ->and($rows->pluck('name')->all())->toBe(['Sita', 'Ram', 'John', 'Nobody'])
        ->and($rows->map(fn (Customer $row): float => (float) $row->spent)->all())->toBe([15000.0, 14500.0, 0.0, 0.0]);
});

it('filters rows by that total, counting nothing as zero', function (string $operator, array $expected): void {
    IntentQL::fake([spentPlan(['having' => [['alias' => 'spent', 'operator' => $operator, 'value' => 14800]]])]);

    expect(IntentQL::for(Customer::class)->ask('x')->get()->data()->pluck('name')->all())->toBe($expected);
})->with([
    'more' => ['>', ['Sita']],
    'less' => ['<', ['Ram', 'John', 'Nobody']],
]);

it('counts the rows whose total passes', function (): void {
    $plan = spentPlan(['having' => [['alias' => 'spent', 'operator' => '>', 'value' => 1000]], 'sort' => []]);
    $plan['select'] = [];
    $plan['aggregates'][] = ['function' => 'count', 'as' => 'customers_total'];
    IntentQL::fake([$plan]);

    expect((int) IntentQL::for(Customer::class)->ask('x')->get()->data()->first()->customers_total)->toBe(2);
});

it('leaves soft deleted related records out', function (): void {
    Order::query()->where('customer_id', 2)->delete();
    IntentQL::fake([spentPlan()]);

    expect((float) IntentQL::for(Customer::class)->ask('x')->get()->data()->firstWhere('name', 'Sita')->spent)->toBe(0.0);
});

it('honours field and relation rules inside the aggregate', function (array $aggregate, Closure $restrict): void {
    IntentQL::fake([['entity' => 'customers', 'select' => ['name'], 'aggregates' => [['as' => 'n', ...$aggregate]]]]);

    expect(fn () => $restrict(IntentQL::for(Customer::class))->ask('x')->get())->toThrow(QueryValidationException::class);
})->with([
    'denied relation' => [['function' => 'count', 'relation' => 'orders'], fn ($query) => $query->denyRelations(['orders'])],
    'unknown field' => [['function' => 'sum', 'relation' => 'orders', 'field' => 'profit'], fn ($query) => $query],
    'nested path' => [['function' => 'count', 'relation' => 'orders.items'], fn ($query) => $query],
]);

it('compares groups side by side and as a percentage', function (): void {
    $completed = [['field' => 'status', 'operator' => '=', 'value' => 'completed']];
    IntentQL::fake([['entity' => 'orders', 'group_by' => ['agent.name'], 'aggregates' => [
        ['function' => 'count', 'as' => 'done', 'filters' => $completed],
        ['function' => 'sum', 'field' => 'total', 'as' => 'revenue', 'filters' => $completed],
        ['function' => 'percent', 'as' => 'done_rate', 'filters' => $completed],
    ], 'having' => [['alias' => 'done_rate', 'operator' => '>', 'value' => 50]]]]);

    $rows = IntentQL::for(Order::class)->ask('x')->get()->data();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->agent_name)->toBe('Alice')
        ->and((int) $rows[0]->done)->toBe(3)
        ->and((float) $rows[0]->revenue)->toBe(17500.0)
        ->and((float) $rows[0]->done_rate)->toBe(100.0);
});

it('refuses a percentage that does not say what it counts', function (): void {
    IntentQL::fake([['entity' => 'orders', 'aggregates' => [['function' => 'percent', 'as' => 'rate']]]]);

    IntentQL::for(Order::class)->ask('x')->get();
})->throws(QueryValidationException::class, 'filters');

it('keeps the count when "more than" is negated', function (): void {
    IntentQL::fake([['entity' => 'customers', 'select' => ['name'], 'sort' => ['name'], 'relations' => [
        ['relation' => 'orders', 'count_operator' => '>', 'count' => 2, 'negated' => true],
    ]]]);

    expect(IntentQL::for(Customer::class)->ask('Customers without more than 2 orders')->get()->data()->pluck('name')->all())
        ->toBe(['John', 'Nobody', 'Sita']);
});

it('refuses to sort a grouped result by a value taken from related records', function (): void {
    $plan = spentPlan(['select' => [], 'having' => [['alias' => 'spent', 'operator' => '>', 'value' => 0]]]);
    $plan['aggregates'][] = ['function' => 'count', 'as' => 'n'];
    IntentQL::fake([$plan]);

    IntentQL::for(Customer::class)->ask('x')->get();
})->throws(QueryValidationException::class, 'Sort field [spent]');

it('refuses text search on a status stored as a number', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id'], 'filters' => [['field' => 'stage', 'operator' => 'contains', 'value' => 'comp']]]]);

    IntentQL::for(Order::class)->ask('x')->get();
})->throws(QueryValidationException::class, 'cannot search');
