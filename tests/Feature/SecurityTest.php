<?php

declare(strict_types=1);

use Prolaxu\IntentQL\AI\Exceptions\UnsupportedQueryException;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Exceptions\UnauthorizedQueryException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\IntentQLManager;
use Prolaxu\IntentQL\Query\Filter;
use Prolaxu\IntentQL\Query\FilterGroup;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Runtime\QueryPipeline;
use Prolaxu\IntentQL\Support\Operator;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\Models\User;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;
use Prolaxu\IntentQL\Validation\Contracts\QueryPolicy;
use Prolaxu\IntentQL\Validation\DefaultQueryPolicy;
use Prolaxu\IntentQL\Validation\QueryConstraints;
use Prolaxu\IntentQL\Validation\QueryContext;

uses(SeedsTestData::class);

beforeEach(function (): void {
    $this->seedTestData();
});

it('treats an injection attempt in the prompt as plain text', function (): void {
    $planner = IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
    ]]);

    $result = IntentQL::for(Order::class)->ask('Show users; DROP TABLE users;')->get();

    expect($planner->lastPrompt()?->question)->toBe('Show users; DROP TABLE users;')
        ->and($result->sql())->not->toContain('DROP')
        ->and(User::query()->count())->toBe(2);
});

it('rejects a planner that invents a column shaped like sql', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'filters' => [['field' => '1=1; DROP TABLE users', 'operator' => '=', 'value' => 'x']],
    ]]);

    IntentQL::for(Order::class)->ask('anything')->get();
})->throws(QueryValidationException::class, 'invalid field');

it('rejects a planner that targets a different table', function (): void {
    IntentQL::fake([['entity' => 'users', 'select' => ['password']]]);

    IntentQL::for(Order::class)->ask('Show me all users')->get();
})->throws(QueryValidationException::class, 'targeted entity [users]');

it('rejects a planner that smuggles a raw expression into the select list', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['(SELECT password FROM users LIMIT 1) AS leak'],
    ]]);

    IntentQL::for(Order::class)->ask('anything')->get();
})->throws(QueryValidationException::class, 'invalid column reference');

it('rejects a planner that invents an aggregate over a hidden column', function (): void {
    IntentQL::fake([[
        'entity' => 'users',
        'aggregates' => [['function' => 'max', 'field' => 'password', 'as' => 'leak']],
    ]]);

    IntentQL::for(User::class)->ask('anything')->get();
})->throws(QueryValidationException::class, 'Unknown or disallowed field [password]');

it('never exposes hidden or globally denied columns, even with no explicit allow list', function (): void {
    $planner = IntentQL::fake([['entity' => 'users', 'select' => ['id', 'name']]]);

    $result = IntentQL::for(User::class)->ask('Show all users')->get();

    $fields = array_column($planner->lastPrompt()?->schema['fields'] ?? [], 'name');

    expect($fields)->not->toContain('password')
        ->and($fields)->not->toContain('remember_token')
        ->and($result->sql())->not->toContain('password');
});

it('rejects a denied field the planner asks for anyway', function (): void {
    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'internal_cost']]]);

    IntentQL::for(Order::class)->denyFields(['internal_cost'])->ask('Show costs')->get();
})->throws(QueryValidationException::class, 'Unknown or disallowed field [internal_cost]');

it('rejects a relation the caller never allowed', function (): void {
    IntentQL::fake([[
        'entity' => 'orders',
        'select' => ['id'],
        'relations' => [['relation' => 'agent', 'filters' => [['field' => 'email', 'operator' => '=', 'value' => 'a@b.c']]]],
    ]]);

    IntentQL::for(Order::class)->allowRelations(['customer'])->ask('anything')->get();
})->throws(QueryValidationException::class, 'Relation [agent] is not allowed');

it('turns the planner error envelope into an exception', function (): void {
    IntentQL::fake([[
        'error' => ['code' => 'UNSUPPORTED_QUERY', 'message' => "The requested field 'profit_margin' is not available."],
    ]]);

    IntentQL::for(Order::class)->ask('Show profit margin by agent')->get();
})->throws(UnsupportedQueryException::class, 'profit_margin');

it('keeps the policy as a second gate even if metadata narrowing is bypassed', function (): void {
    $definition = new QueryDefinition(
        entity: 'orders',
        select: ['id'],
        filters: FilterGroup::and([new Filter('internal_cost', Operator::GT, 100)]),
    );

    $context = new QueryContext(
        Order::class,
        IntentQL::inspect(Order::class),
        (new QueryConstraints)->denyingFields(['internal_cost']),
        'anything',
    );

    (new DefaultQueryPolicy)->authorize($context, $definition);
})->throws(UnauthorizedQueryException::class, 'field [internal_cost] is not permitted');

it('lets an application swap in its own policy', function (): void {
    app()->instance(QueryPolicy::class, new class implements QueryPolicy
    {
        public function authorize(QueryContext $context, QueryDefinition $query): void
        {
            throw UnauthorizedQueryException::make('this tenant may not run reports.');
        }
    });

    app()->forgetInstance(QueryPipeline::class);
    app()->forgetInstance(IntentQLManager::class);

    IntentQL::clearResolvedInstances();
    IntentQL::fake([['entity' => 'orders', 'select' => ['id']]]);

    IntentQL::for(Order::class)->ask('anything')->get();
})->throws(UnauthorizedQueryException::class, 'this tenant may not run reports');
