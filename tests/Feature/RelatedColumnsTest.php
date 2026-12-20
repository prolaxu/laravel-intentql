<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\Models\OrderItem;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class)->group('database');

beforeEach(fn () => $this->seedTestData());

/**
 * @param  array<string, mixed>  $plan
 * @return list<array<string, mixed>>
 */
function rowsFor(string $model, array $plan): array
{
    IntentQL::fake([['entity' => (new $model)->getTable(), ...$plan]]);

    return IntentQL::for($model)->ask('x')->get()->data()->map(fn (object $row): array => $row instanceof $model ? $row->getAttributes() : (array) $row)->all();
}

it('groups by a column of a related table', function (): void {
    $rows = rowsFor(Order::class, [
        'group_by' => ['customer.country'],
        'aggregates' => [['function' => 'sum', 'field' => 'total', 'as' => 'revenue']],
        'sort' => [['field' => 'revenue', 'direction' => 'desc']],
    ]);

    expect(array_column($rows, 'customer_country'))->toBe(['Nepal', 'India'])
        ->and(array_map(floatval(...), array_column($rows, 'revenue')))->toBe([38500.0, 500.0]);
});

it('reaches a column two relations away', function (): void {
    $rows = rowsFor(OrderItem::class, [
        'group_by' => ['product.category.name'],
        'aggregates' => [['function' => 'count', 'as' => 'lines']],
    ]);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['product_category_name'])->toBe('Hardware')
        ->and((int) $rows[0]['lines'])->toBe(6);
});

it('mixes own and related columns in one or group', function (): void {
    $rows = rowsFor(Order::class, [
        'select' => ['id', 'customer.name'],
        'filters' => ['boolean' => 'or', 'conditions' => [
            ['field' => 'customer.name', 'operator' => '=', 'value' => 'John'],
            ['field' => 'total', 'operator' => '>', 'value' => 10000],
        ]],
        'sort' => [['field' => 'customer_name', 'direction' => 'asc']],
    ]);

    expect(array_column($rows, 'customer_name'))->toBe(['John', 'Sita']);
});

it('accepts the table name where the relation name was meant', function (): void {
    expect(rowsFor(Order::class, ['select' => ['orders.id', 'customers.name'], 'limit' => 1])[0])
        ->toHaveKeys(['id', 'customer_name']);
});

it('leaves a caller scope unambiguous when a joined table has the same column', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'customer.created_at', 'customer.id'], 'filters' => [
        ['field' => 'customer.country', 'operator' => '=', 'value' => 'Nepal'],
    ]]]);

    $result = IntentQL::for(Order::class)->ask('x')->scope(fn (Builder $query) => $query->where('id', 1)->whereNotNull('created_at'))->get();

    expect($result->count())->toBe(1);
});

it('does not lend columns of a relation that holds many records', function (): void {
    rowsFor(Customer::class, ['select' => ['name', 'orders.total']]);
})->throws(QueryValidationException::class, 'orders.total');

it('refuses related columns that are denied, hidden or on a denied relation', function (string $field, Closure $restrict): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', $field]]]);

    expect(fn () => $restrict(IntentQL::for(Order::class))->ask('x')->get())->toThrow(QueryValidationException::class);
})->with([
    'hidden' => ['agent.password', fn ($query) => $query],
    'denied relation' => ['customer.name', fn ($query) => $query->denyRelations(['customer'])],
    'relation not allowed' => ['customer.name', fn ($query) => $query->allowRelations(['agent'])],
]);

it('finds nothing, rather than failing, for a number the column cannot hold', function (string $operator, mixed $value, int $count): void {
    expect(rowsFor(Order::class, ['select' => ['id'], 'filters' => [
        ['field' => 'customer.id', 'operator' => $operator, 'value' => $value],
    ]]))->toHaveCount($count);
})->with([
    'equal' => ['=', PHP_INT_MAX, 0],
    'below' => ['<', 3000000000, 6],
    'in' => ['in', [1, PHP_INT_MAX], 3],
    'between' => ['between', [PHP_INT_MIN, PHP_INT_MAX], 6],
]);
