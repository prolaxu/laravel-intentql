<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Runtime\LabelResolver;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class);

beforeEach(function (): void {
    $this->seedTestData();
});

it('resolves a grouped foreign key into readable labels', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['agent_id'],
        'group_by' => ['agent_id'],
        'aggregates' => [['function' => 'sum', 'field' => 'total', 'as' => 'revenue']],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Revenue by agent')->get();
    $entity = IntentQL::inspect(Order::class);

    $labels = app(LabelResolver::class)->resolve($result->definition(), $entity, $result->data());

    expect($labels)->toHaveKey('agent_id')
        ->and(array_values($labels['agent_id']))->toContain('Alice', 'Bob');
});

it('labels a plain selected foreign key too', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'customer_id']]]);

    $result = IntentQL::for(Order::class)->ask('Show orders')->get();
    $labels = app(LabelResolver::class)->resolve(
        $result->definition(),
        IntentQL::inspect(Order::class),
        $result->data(),
    );

    expect(array_values($labels['customer_id']))->toContain('Ram', 'Sita', 'John');
});

it('ignores columns the query did not return', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'total']]]);

    $result = IntentQL::for(Order::class)->ask('Show orders')->get();
    $labels = app(LabelResolver::class)->resolve(
        $result->definition(),
        IntentQL::inspect(Order::class),
        $result->data(),
    );

    expect($labels)->toBe([]);
});

it('returns nothing for an empty result', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id', 'agent_id'],
        'filters' => [['field' => 'total', 'operator' => '>', 'value' => 999999]],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Show huge orders')->get();

    expect(app(LabelResolver::class)->resolve(
        $result->definition(),
        IntentQL::inspect(Order::class),
        $result->data(),
    ))->toBe([]);
});

it('never lets a label lookup break a report', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'agent_id']]]);

    $result = IntentQL::for(Order::class)->ask('Show orders')->get();

    // A metadata object whose relation points at a class that cannot be queried.
    $broken = EntityMetadata::fromArray([
        ...IntentQL::inspect(Order::class)->toArray(),
        'relations' => [[
            'name' => 'agent',
            'type' => 'belongsTo',
            'related_model' => 'Prolaxu\\IntentQL\\Tests\\Fixtures\\Models\\DoesNotExist',
            'related_table' => 'nope',
            'returns_many' => false,
            'local_key' => 'agent_id',
        ]],
    ]);

    expect(app(LabelResolver::class)->resolve($result->definition(), $broken, $result->data()))
        ->toBe([]);
});
