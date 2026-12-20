<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prolaxu\IntentQL\Events\QueryPlanRejected;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class);

beforeEach(fn () => $this->seedTestData());

$bad = ['entity' => 'orders', 'select' => ['profit']];
$good = ['entity' => 'orders', 'select' => ['total']];

it('shows the model why its plan was rejected and uses the corrected one', function () use ($bad, $good): void {
    Event::fake([QueryPlanRejected::class]);
    $planner = IntentQL::fake([$bad, $good]);

    expect(IntentQL::for(Order::class)->ask('Order totals')->get()->count())->toBe(6)
        ->and($planner->received())->toHaveCount(2)
        ->and($planner->lastPrompt()->userMessage())->toContain('Order totals', '"profit"', 'Unknown or disallowed field [profit]');

    Event::assertDispatchedTimes(QueryPlanRejected::class, 1);
});

it('gives up after the configured number of attempts', function () use ($bad): void {
    $planner = IntentQL::fake([$bad]);

    expect(fn () => IntentQL::for(Order::class)->ask('x')->get())->toThrow(QueryValidationException::class)
        ->and($planner->received())->toHaveCount(2);
});

it('can be turned off', function () use ($bad, $good): void {
    config()->set('intentql.planner.repair_attempts', 0);
    IntentQL::fake([$bad, $good]);

    IntentQL::for(Order::class)->ask('x')->get();
})->throws(QueryValidationException::class);

it('asks again when the reply was not JSON', function (): void {
    $reply = fn (string $text): array => ['candidates' => [['content' => ['parts' => [['text' => $text]]]]]];
    Http::fakeSequence()->push($reply('Sure! Here you go'))->push($reply('{"entity":"orders","select":["id"]}'));

    expect(IntentQL::for(Order::class)->ask('x')->get()->count())->toBe(6);
});

it('accepts plans that count a column they also select', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'n'], 'aggregates' => [['function' => 'count', 'field' => 'id', 'as' => 'n']]]]);

    expect((int) IntentQL::for(Order::class)->ask('How many orders?')->get()->data()->sole()->n)->toBe(6);
});

it('reads a filter on many related records as having one that matches', function (): void {
    IntentQL::fake([['entity' => 'customers', 'select' => ['name'], 'filters' => [
        ['field' => 'country', 'operator' => '=', 'value' => 'Nepal'],
        ['field' => 'orders.total', 'operator' => '>', 'value' => 9000],
    ]]]);

    $expected = Customer::query()->where('country', 'Nepal')->whereHas('orders', fn ($query) => $query->where('total', '>', 9000))->pluck('name')->all();

    expect($expected)->not->toBeEmpty()
        ->and(IntentQL::for(Customer::class)->ask('x')->get()->data()->pluck('name')->all())->toBe($expected);
});

it('does not guess when such a filter could mean two things', function (array $filters): void {
    IntentQL::fake([['entity' => 'customers', 'select' => ['name'], 'filters' => $filters]]);

    IntentQL::for(Customer::class)->ask('x')->get();
})->with([
    'negative' => [[['field' => 'orders.status', 'operator' => '!=', 'value' => 'completed']]],
    'two conditions' => [[['field' => 'orders.total', 'operator' => '>', 'value' => 1], ['field' => 'orders.status', 'operator' => '=', 'value' => 'completed']]],
    'or' => [['boolean' => 'or', 'conditions' => [['field' => 'orders.total', 'operator' => '>', 'value' => 1], ['field' => 'country', 'operator' => '=', 'value' => 'Nepal']]]],
])->throws(QueryValidationException::class, 'Each row has many [orders]');

it('keeps relation rules when it moves a filter or an aggregate', function (array $plan): void {
    IntentQL::fake([['entity' => 'customers', 'select' => ['name'], ...$plan]]);

    IntentQL::for(Customer::class)->denyRelations(['orders'])->ask('x')->get();
})->with([
    'filter' => [['filters' => [['field' => 'orders.total', 'operator' => '>', 'value' => 1]]]],
    'aggregate' => [['aggregates' => [['function' => 'sum', 'field' => 'orders.total', 'as' => 'spent']]]],
])->throws(QueryValidationException::class);

it('works out the relation of an aggregate from its fields', function (): void {
    IntentQL::fake([['entity' => 'customers', 'select' => ['name', 'spent', 'done'], 'aggregates' => [
        ['function' => 'sum', 'field' => 'orders.total', 'as' => 'spent'],
        ['function' => 'count', 'as' => 'done', 'filters' => [['field' => 'orders.status', 'operator' => '=', 'value' => 'completed']]],
    ], 'sort' => [['field' => 'spent', 'direction' => 'desc']], 'limit' => 1]]);

    $row = IntentQL::for(Customer::class)->ask('x')->get()->data()->sole();

    expect((float) $row->spent)->toBeGreaterThan(0.0)->and((int) $row->done)->toBeGreaterThan(0);
});

it('reports a part of the plan it would otherwise skip', function (array $plan, string $message): void {
    IntentQL::fake([['entity' => 'orders', ...$plan]]);

    expect(fn () => IntentQL::for(Order::class)->ask('x')->get())->toThrow(QueryValidationException::class, $message);
})->with([
    'having inside an aggregate' => [
        ['aggregates' => [['function' => 'count', 'as' => 'n', 'having' => [['alias' => 'n', 'operator' => '>', 'value' => 5]]]]],
        'An aggregate cannot have the key "having"',
    ],
    'or at the top level' => [
        ['boolean' => 'or', 'conditions' => [['field' => 'total', 'operator' => '>', 'value' => 5]]],
        'The plan cannot have the key "boolean"',
    ],
    'limit on a relation' => [['relations' => [['relation' => 'customer', 'limit' => 5]]], 'A relation cannot have the key "limit"'],
    'filters beside a condition' => [
        ['filters' => [['field' => 'total', 'operator' => '>', 'value' => 5, 'and' => ['field' => 'id', 'value' => 1]]]],
        'A filter cannot have the key "and"',
    ],
]);

it('ignores remarks and empty extras', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id'], 'explanation' => 'All orders', 'offset' => null, 'joins' => []]]);

    expect(IntentQL::for(Order::class)->ask('x')->get()->count())->toBe(6);
});

it('reads a relation named beside the field', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id'], 'filters' => ['boolean' => 'or', 'conditions' => [
        ['relation' => 'customer', 'field' => 'name', 'operator' => '=', 'value' => 'John'],
        ['field' => 'total', 'operator' => '>', 'value' => 10000],
    ]]]]);

    expect(IntentQL::for(Order::class)->ask('x')->get()->count())->toBe(2);
});
