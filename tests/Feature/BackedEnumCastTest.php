<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class);

beforeEach(function (): void {
    $this->seedTestData();
});

it('reads members from a model cast to a backed enum', function (): void {
    $field = IntentQL::inspect(Order::class)->field('stage');

    expect($field?->logicalType)->toBe(FieldType::ENUM)
        ->and($field?->allowedValues)->toBe(['DRAFT', 'SUBMITTED', 'COMPLETED', 'CANCELLED'])
        ->and($field?->valueMap)->toBe(['DRAFT' => 0, 'SUBMITTED' => 1, 'COMPLETED' => 12, 'CANCELLED' => 2]);
});

it('shows the member labels to the planner', function (): void {
    $planner = IntentQL::fake([['entity' => 'orders', 'select' => ['id']]]);

    IntentQL::for(Order::class)->ask('anything')->get();

    $fields = $planner->lastPrompt()?->schema['fields'] ?? [];
    $stage = collect($fields)->firstWhere('name', 'stage');

    expect($stage['type'])->toBe('enum')
        ->and($stage['values'])->toContain('COMPLETED');
});

it('binds the stored value rather than the label', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id', 'stage'],
        'filters' => [['field' => 'stage', 'operator' => '=', 'value' => 'COMPLETED']],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Show completed orders')->get();

    expect($result->bindings())->toBe([12])
        ->and($result->count())->toBe(4);
});

it('accepts a lowercase label from the planner', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'stage', 'operator' => '=', 'value' => 'completed']],
    ]]);

    expect(IntentQL::for(Order::class)->ask('Show completed orders')->get()->bindings())->toBe([12]);
});

it('accepts the stored value when the planner already resolved it', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'stage', 'operator' => '=', 'value' => 12]],
    ]]);

    expect(IntentQL::for(Order::class)->ask('Show completed orders')->get()->count())->toBe(4);
});

it('resolves each label in an in clause', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'stage', 'operator' => 'in', 'value' => ['COMPLETED', 'DRAFT']]],
    ]]);

    expect(IntentQL::for(Order::class)->ask('Completed or draft orders')->get()->bindings())->toBe([12, 0]);
});

it('rejects a member that does not exist', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'stage', 'operator' => '=', 'value' => 'REFUNDED']],
    ]]);

    IntentQL::for(Order::class)->ask('Show refunded orders')->get();
})->throws(QueryValidationException::class, 'only accepts one of: DRAFT, SUBMITTED, COMPLETED, CANCELLED');

it('survives the metadata cache round trip', function (): void {
    $restored = EntityMetadata::fromArray(
        IntentQL::inspect(Order::class)->toArray(),
    );

    expect($restored->field('stage')?->valueMap)->toBe(
        ['DRAFT' => 0, 'SUBMITTED' => 1, 'COMPLETED' => 12, 'CANCELLED' => 2],
    );
});
