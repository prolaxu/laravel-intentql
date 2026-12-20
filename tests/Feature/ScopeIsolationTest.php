<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\EagerOrder;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class)->group('database');

beforeEach(fn () => $this->seedTestData());

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function completedOrLargePlan(array $extra = []): array
{
    return [
        'entity' => 'orders',
        'select' => ['id', 'agent_id', 'customer_id'],
        'filters' => ['boolean' => 'or', 'conditions' => [
            ['field' => 'status', 'operator' => '=', 'value' => 'completed'],
            ['field' => 'total', 'operator' => '>', 'value' => 1000],
        ]],
        ...$extra,
    ];
}

it('applies the caller scope to every branch of an or plan', function (): void {
    IntentQL::fake([completedOrLargePlan()]);

    $result = IntentQL::for(Order::class)
        ->ask('Completed orders, or orders above 1000')
        ->scope(fn (Builder $query) => $query->where('agent_id', 1))
        ->get();

    expect($result->count())->toBe(3)
        ->and($result->data()->pluck('agent_id')->unique()->values()->all())->toBe([1]);
});

it('applies the caller scope to every branch of a routed or plan', function (): void {
    IntentQL::fake([completedOrLargePlan()]);

    $result = IntentQL::across([Order::class])
        ->ask('Completed orders, or orders above 1000')
        ->scope(fn (Builder $query) => $query->where('agent_id', 1))
        ->get();

    expect($result->data()->pluck('agent_id')->unique()->values()->all())->toBe([1]);
});

it('applies relation filters to every branch of an or plan', function (): void {
    IntentQL::fake([completedOrLargePlan(['relations' => [[
        'relation' => 'customer',
        'filters' => [['field' => 'name', 'operator' => '=', 'value' => 'Sita']],
    ]]])]);

    $result = IntentQL::for(Order::class)->ask('Completed or large orders from Sita')->get();

    expect($result->data()->pluck('customer_id')->unique()->values()->all())->toBe([2]);
});

it('keeps soft deleted rows out of an or plan', function (): void {
    Order::query()->whereKey(1)->delete();
    IntentQL::fake([completedOrLargePlan()]);

    expect(IntentQL::for(Order::class)->ask('Completed or large')->get()->data()->pluck('id')->all())
        ->not->toContain(1);
});

it('does not return relations the model eager loads by default', function (): void {
    $plan = ['entity' => 'orders', 'select' => ['id', 'customer_id']];
    IntentQL::fake([$plan, $plan]);

    $plain = IntentQL::for(EagerOrder::class)->denyRelations(['customer'])->ask('All orders')->get();
    $chosen = IntentQL::for(EagerOrder::class)
        ->ask('All orders')
        ->scope(fn (Builder $query) => $query->with('customer'))
        ->get();

    expect($plain->data()->first()->toArray())->not->toHaveKey('customer')
        ->and($chosen->data()->first()->toArray())->toHaveKey('customer');
});

it('keeps a denied field denied when a relation leads back to the same table', function (): void {
    $plan = ['entity' => 'orders', 'select' => ['id'], 'relations' => [[
        'relation' => 'customer.orders',
        'filters' => [['field' => 'internal_cost', 'operator' => '>', 'value' => 1]],
    ]]];
    IntentQL::fake([$plan, $plan, $plan]);

    expect(fn () => IntentQL::for(Order::class)->denyFields(['internal_cost'])->ask('x')->get())
        ->toThrow(QueryValidationException::class)
        ->and(fn () => IntentQL::for(Order::class)->allowFields(['id', 'total'])->ask('x')->get())
        ->toThrow(QueryValidationException::class)
        ->and(IntentQL::for(Order::class)->ask('x')->get()->count())->toBe(6);
});

it('does not narrow a relation that leads to another table', function (): void {
    IntentQL::fake([['entity' => 'customers', 'select' => ['id'], 'relations' => [[
        'relation' => 'orders',
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'cancelled']],
    ]]]]);

    expect(IntentQL::for(Customer::class)->allowFields(['id'])->ask('x')->get()->data()->pluck('id')->all())
        ->toBe([3]);
});

it('matches text regardless of case on every driver', function (): void {
    IntentQL::fake([['entity' => 'customers', 'select' => ['id'], 'filters' => [
        ['field' => 'name', 'operator' => 'contains', 'value' => 'SIT'],
    ]]]);

    expect(IntentQL::for(Customer::class)->ask('Customers called sit')->get()->data()->pluck('id')->all())->toBe([2]);
});

it('carries the model response, so token usage can be read from the result', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id']]]);

    expect(IntentQL::for(Order::class)->ask('All orders')->get()->response?->provider)->toBe('fake');
});
