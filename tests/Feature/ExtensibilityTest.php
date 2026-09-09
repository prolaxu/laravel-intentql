<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Event;
use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\AI\DTO\AiResponse;
use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Compiler\Contracts\QueryCompiler;
use Prolaxu\IntentQL\Compiler\DateRangeResolver;
use Prolaxu\IntentQL\Compiler\EloquentQueryCompiler;
use Prolaxu\IntentQL\Events\QueryExecuted;
use Prolaxu\IntentQL\Events\QueryPlanned;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\IntentQLManager;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Prompt\QueryPrompt;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Runtime\QueryPipeline;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\SeedsTestData;

uses(SeedsTestData::class);

beforeEach(function (): void {
    $this->seedTestData();
});

it('registers a custom provider through the manager', function (): void {
    IntentQL::forgetOverride();

    IntentQL::extend('acme', fn (array $config, Container $container): LanguageModel => new class implements LanguageModel
    {
        public function name(): string
        {
            return 'acme';
        }

        public function generate(QueryPrompt $prompt): AiResponse
        {
            return AiResponse::fromPayload('acme', ['entity' => 'orders', 'select' => ['id']]);
        }
    });

    $result = IntentQL::for(Order::class)->provider('acme')->prompt('All orders')->get();

    expect(IntentQL::provider('acme')->name())->toBe('acme')
        ->and($result->count())->toBe(6);
});

it('reports an unknown provider clearly', function (): void {
    IntentQL::forgetOverride();

    IntentQL::provider('does-not-exist');
})->throws(InvalidArgumentException::class, 'No AI query provider named [does-not-exist]');

it('lets an application replace the compiler', function (): void {
    app()->instance(QueryCompiler::class, new class(app(DateRangeResolver::class)) implements QueryCompiler
    {
        public function __construct(private readonly DateRangeResolver $dates) {}

        public function compile(QueryDefinition $definition, EntityMetadata $entity): CompiledQuery
        {
            $compiled = (new EloquentQueryCompiler($this->dates))->compile($definition, $entity);
            $compiled->builder()->where('status', 'cancelled');

            return $compiled;
        }
    });

    app()->forgetInstance(QueryPipeline::class);
    app()->forgetInstance(IntentQLManager::class);
    IntentQL::clearResolvedInstances();

    IntentQL::fake([['entity' => 'orders', 'select' => ['id', 'status']]]);

    expect(IntentQL::for(Order::class)->prompt('All orders')->get()->count())->toBe(1);
});

it('emits events for planning and execution', function (): void {
    Event::fake([QueryPlanned::class, QueryExecuted::class]);

    IntentQL::fake([['entity' => 'orders', 'select' => ['id']]]);
    IntentQL::for(Order::class)->prompt('All orders')->get();

    Event::assertDispatched(
        QueryPlanned::class,
        fn (QueryPlanned $event): bool => $event->definition->entity === 'orders'
            && $event->context->prompt === 'All orders',
    );

    Event::assertDispatched(
        QueryExecuted::class,
        fn (QueryExecuted $event): bool => $event->rows === 6 && $event->durationMs >= 0.0,
    );
});

it('exposes entity metadata for building a schema explorer', function (): void {
    $metadata = IntentQL::inspect(Order::class);

    expect($metadata->table)->toBe('orders')
        ->and($metadata->fieldNames())->toContain('total')
        ->and($metadata->relationNames())->toContain('customer');
});
