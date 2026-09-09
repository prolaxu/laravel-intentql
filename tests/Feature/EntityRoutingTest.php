<?php

declare(strict_types=1);

use Prolaxu\IntentQL\AI\Exceptions\UnsupportedQueryException;
use Prolaxu\IntentQL\Exceptions\MissingPromptException;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Runtime\EntityCandidate;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Product;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;
use Prolaxu\IntentQL\Validation\QueryConstraints;

uses(SeedsTestData::class);

beforeEach(function (): void {
    $this->seedTestData();
});

it('routes a free-text prompt to a data source and answers it', function (): void {
    $planner = IntentQL::fake([
        ['entity' => 'orders'],
        [
            'entity' => 'orders',
            'select' => ['id', 'total'],
            'filters' => [['field' => 'total', 'operator' => '>', 'value' => 5000]],
        ],
    ]);

    $result = IntentQL::across([Order::class, Customer::class, Product::class])
        ->ask('Show orders above 5000')
        ->get();

    expect($result->count())->toBe(4)
        ->and($result->model())->toBe(Order::class)
        ->and($planner->received())->toHaveCount(2);
});

it('shows the router a catalogue of every candidate', function (): void {
    $planner = IntentQL::fake([
        ['entity' => 'customers'],
        ['entity' => 'customers', 'select' => ['id', 'name']],
    ]);

    IntentQL::across([Order::class, Customer::class, Product::class])
        ->ask('List our customers')
        ->get();

    $catalogue = $planner->received()[0]->schema['entities'];

    expect(array_column($catalogue, 'entity'))->toBe(['orders', 'customers', 'products'])
        ->and($catalogue[1]['fields'])->toContain('country', 'city');
});

it('skips the routing call when only one candidate is given', function (): void {
    $planner = IntentQL::fake([['entity' => 'orders', 'select' => ['id']]]);

    $result = IntentQL::across([Order::class])->ask('Show orders')->get();

    expect($planner->received())->toHaveCount(1)
        ->and($result->count())->toBe(6);
});

it('rejects a data source that is not in the catalogue', function (): void {
    IntentQL::fake([['entity' => 'users']]);

    IntentQL::across([Order::class, Customer::class])->ask('Show me all users')->get();
})->throws(UnsupportedQueryException::class, 'No data source named [users]');

it('surfaces the router declining to match', function (): void {
    IntentQL::fake([[
        'error' => ['code' => 'NO_MATCHING_ENTITY', 'message' => 'Nothing here holds weather data.'],
    ]]);

    IntentQL::across([Order::class, Customer::class])->ask('What is the weather today')->get();
})->throws(UnsupportedQueryException::class, 'Nothing here holds weather data');

it('applies the chosen candidate constraints to the plan', function (): void {
    $planner = IntentQL::fake([
        ['entity' => 'orders'],
        ['entity' => 'orders', 'select' => ['id', 'internal_cost']],
    ]);

    IntentQL::across([
        new EntityCandidate(
            model: Order::class,
            name: 'orders',
            label: 'Sales orders',
            constraints: (new QueryConstraints)->denyingFields(['internal_cost']),
        ),
        new EntityCandidate(model: Customer::class, name: 'customers'),
    ])->ask('Show internal costs')->get();
})->throws(
    QueryValidationException::class,
    'Unknown or disallowed field [internal_cost]',
);

it('caps rows through the routed api', function (): void {
    IntentQL::fake([
        ['entity' => 'orders'],
        ['entity' => 'orders', 'select' => ['id'], 'limit' => 500],
    ]);

    $result = IntentQL::across([Order::class, Customer::class])
        ->ask('Every order')
        ->limit(2)
        ->get();

    expect($result->count())->toBe(2);
});

it('explains a routed query without executing it', function (): void {
    IntentQL::fake([
        ['entity' => 'customers'],
        ['entity' => 'customers', 'select' => ['id', 'name']],
    ]);

    $explanation = IntentQL::across([Order::class, Customer::class])
        ->prompt('List customers')
        ->explain();

    expect($explanation['entity'])->toBeInstanceOf(EntityCandidate::class)
        ->and($explanation['entity']->model)->toBe(Customer::class)
        ->and($explanation['sql'])->toContain('from "customers"');
});

it('requires a prompt', function (): void {
    IntentQL::fake([['entity' => 'orders']]);

    IntentQL::across([Order::class, Customer::class])->get();
})->throws(MissingPromptException::class);

it('splits a multi-topic prompt into one report per data source', function (): void {
    $planner = IntentQL::fake([
        ['tasks' => [
            ['prompt' => 'Show orders above 5000', 'entity' => 'orders'],
            ['prompt' => 'List our customers', 'entity' => 'customers'],
        ]],
        [
            'entity' => 'orders',
            'select' => ['id', 'total'],
            'filters' => [['field' => 'total', 'operator' => '>', 'value' => 5000]],
        ],
        ['entity' => 'customers', 'select' => ['id', 'name']],
    ]);

    $reports = IntentQL::across([Order::class, Customer::class, Product::class])
        ->ask("Show orders above 5000\nList our customers")
        ->getAll();

    expect($reports)->toHaveCount(2)
        ->and($reports[0]->succeeded())->toBeTrue()
        ->and($reports[0]->entity?->model)->toBe(Order::class)
        ->and($reports[0]->result?->count())->toBe(4)
        ->and($reports[1]->entity?->model)->toBe(Customer::class)
        ->and($reports[1]->prompt)->toBe('List our customers')
        ->and($planner->received())->toHaveCount(3)
        ->and($planner->received()[0]->instructions)->toContain('independent')
        ->and($planner->received()[0]->instructions)->toContain('tasks');
});

it('keeps later reports when an earlier plan is rejected', function (): void {
    IntentQL::fake([
        ['tasks' => [
            ['prompt' => 'What is the weather', 'entity' => 'orders'],
            ['prompt' => 'List our customers', 'entity' => 'customers'],
        ]],
        ['error' => ['code' => 'UNSUPPORTED_QUERY', 'message' => 'Not a data question.']],
        ['entity' => 'customers', 'select' => ['id', 'name']],
    ]);

    $reports = IntentQL::across([Order::class, Customer::class])
        ->ask("What is the weather\nList our customers")
        ->getAll();

    expect($reports)->toHaveCount(2)
        ->and($reports[0]->succeeded())->toBeFalse()
        ->and($reports[0]->error?->message)->toBe('Not a data question.')
        ->and($reports[1]->succeeded())->toBeTrue()
        ->and($reports[1]->entity?->model)->toBe(Customer::class);
});

it('caps the number of routed tasks', function (): void {
    $tasks = array_map(
        fn (int $i): array => ['prompt' => "Show orders batch {$i}", 'entity' => 'orders'],
        range(1, 12),
    );

    IntentQL::fake([
        ['tasks' => $tasks],
        ['entity' => 'orders', 'select' => ['id']],
    ]);

    $reports = IntentQL::across([Order::class, Customer::class])->ask('lots of questions')->getAll();

    expect($reports)->toHaveCount(8);
});

it('yields each report as it finishes so a caller can stream them', function (): void {
    IntentQL::fake([
        ['tasks' => [
            ['prompt' => 'Show orders above 5000', 'entity' => 'orders'],
            ['prompt' => 'List our customers', 'entity' => 'customers'],
        ]],
        [
            'entity' => 'orders',
            'select' => ['id', 'total'],
            'filters' => [['field' => 'total', 'operator' => '>', 'value' => 5000]],
        ],
        ['entity' => 'customers', 'select' => ['id', 'name']],
    ]);

    $seen = [];

    foreach (
        IntentQL::across([Order::class, Customer::class, Product::class])
            ->ask("Show orders above 5000\nList our customers")
            ->getEach() as $index => $report
    ) {
        $seen[$index] = $report->prompt;
    }

    expect($seen)->toBe([
        0 => 'Show orders above 5000',
        1 => 'List our customers',
    ]);
});
