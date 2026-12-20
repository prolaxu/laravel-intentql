<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;
use Prolaxu\IntentQL\Compiler\Contracts\QueryCompiler;
use Prolaxu\IntentQL\Compiler\DateRangeResolver;
use Prolaxu\IntentQL\Compiler\EloquentQueryCompiler;
use Prolaxu\IntentQL\Console\ClearSchemaCacheCommand;
use Prolaxu\IntentQL\Prompt\EntityCatalogPromptBuilder;
use Prolaxu\IntentQL\Prompt\PromptSchemaSerializer;
use Prolaxu\IntentQL\Prompt\QueryPromptBuilder;
use Prolaxu\IntentQL\Query\QueryDefinitionFactory;
use Prolaxu\IntentQL\Runtime\EntityRouter;
use Prolaxu\IntentQL\Runtime\LabelResolver;
use Prolaxu\IntentQL\Runtime\QueryExecutor;
use Prolaxu\IntentQL\Runtime\QueryPipeline;
use Prolaxu\IntentQL\Schema\Contracts\SchemaInspector;
use Prolaxu\IntentQL\Schema\DatabaseSchemaInspector;
use Prolaxu\IntentQL\Schema\EntityInspector;
use Prolaxu\IntentQL\Schema\ModelInspector;
use Prolaxu\IntentQL\Schema\RelationInspector;
use Prolaxu\IntentQL\Schema\RelationResolver;
use Prolaxu\IntentQL\Schema\SchemaRegistry;
use Prolaxu\IntentQL\Support\Clock;
use Prolaxu\IntentQL\Support\Limits;
use Prolaxu\IntentQL\Support\SystemClock;
use Prolaxu\IntentQL\Validation\AggregateValidator;
use Prolaxu\IntentQL\Validation\Contracts\QueryPolicy;
use Prolaxu\IntentQL\Validation\DefaultQueryPolicy;
use Prolaxu\IntentQL\Validation\FieldValidator;
use Prolaxu\IntentQL\Validation\FilterValidator;
use Prolaxu\IntentQL\Validation\OperatorValidator;
use Prolaxu\IntentQL\Validation\QueryNormalizer;
use Prolaxu\IntentQL\Validation\QueryValidator;
use Prolaxu\IntentQL\Validation\RelationValidator;
use Prolaxu\IntentQL\Validation\ValueValidator;

final class IntentQLServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/intentql.php', 'intentql');

        $this->registerSupport();
        $this->registerSchema();
        $this->registerValidation();
        $this->registerCompiler();
        $this->registerRuntime();

        $this->app->singleton(IntentQLManager::class, fn ($app): IntentQLManager => new IntentQLManager(
            $app,
            $app->make(Config::class),
            $app->make(QueryPipeline::class),
            $app->make(SchemaRegistry::class),
            $app->make(EntityRouter::class),
        ));

        $this->app->alias(IntentQLManager::class, 'intentql');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/intentql.php' => $this->app->configPath('intentql.php'),
            ], 'intentql-config');

            $this->commands([ClearSchemaCacheCommand::class]);
        }
    }

    private function registerSupport(): void
    {
        $this->app->singleton(Limits::class, fn ($app): Limits => Limits::fromArray(
            (array) $app->make(Config::class)->get('intentql.limits', []),
        ));

        $this->app->singleton(Clock::class, fn ($app): Clock => new SystemClock(
            $app->make(Config::class)->get('intentql.dates.timezone'),
        ));
    }

    private function registerSchema(): void
    {
        $this->app->singleton(SchemaInspector::class, fn ($app): SchemaInspector => new DatabaseSchemaInspector(
            $app->make(ConnectionResolverInterface::class),
        ));

        $this->app->singleton(ModelInspector::class);
        $this->app->singleton(RelationInspector::class);

        $this->app->singleton(EntityInspector::class, fn ($app): EntityInspector => new EntityInspector(
            $app->make(ModelInspector::class),
            $app->make(RelationInspector::class),
            $app->make(SchemaInspector::class),
            (bool) $app->make(Config::class)->get('intentql.relations.auto_discover', true),
        ));

        $this->app->singleton(SchemaRegistry::class, function ($app): SchemaRegistry {
            $config = $app->make(Config::class);

            return new SchemaRegistry(
                $app->make(EntityInspector::class),
                $app->make(CacheFactory::class),
                (bool) $config->get('intentql.cache.enabled', true),
                (int) $config->get('intentql.cache.ttl', 3600),
                (string) $config->get('intentql.cache.prefix', 'intentql_schema:'),
                $config->get('intentql.cache.store'),
            );
        });

        $this->app->singleton(RelationResolver::class, function ($app): RelationResolver {
            $config = $app->make(Config::class);

            return new RelationResolver(
                $app->make(SchemaRegistry::class),
                $app->make(Limits::class)->maxRelationDepth,
                array_values((array) $config->get('intentql.security.denied_fields', [])),
                (bool) $config->get('intentql.security.exclude_hidden', true),
            );
        });
    }

    private function registerValidation(): void
    {
        $this->app->singleton(FieldValidator::class);
        $this->app->singleton(OperatorValidator::class);
        $this->app->singleton(ValueValidator::class);
        $this->app->singleton(FilterValidator::class);
        $this->app->singleton(RelationValidator::class);
        $this->app->singleton(AggregateValidator::class);
        $this->app->singleton(QueryNormalizer::class);
        $this->app->singleton(QueryValidator::class);
        $this->app->singleton(QueryDefinitionFactory::class);

        $this->app->singletonIf(QueryPolicy::class, DefaultQueryPolicy::class);
    }

    private function registerCompiler(): void
    {
        $this->app->singleton(DateRangeResolver::class, fn ($app): DateRangeResolver => new DateRangeResolver(
            $app->make(Clock::class),
            (string) $app->make(Config::class)->get('intentql.dates.week_starts_at', 'monday'),
        ));

        $this->app->singletonIf(QueryCompiler::class, EloquentQueryCompiler::class);
    }

    private function registerRuntime(): void
    {
        $this->app->singleton(PromptSchemaSerializer::class, fn ($app): PromptSchemaSerializer => new PromptSchemaSerializer(
            (int) $app->make(Config::class)->get('intentql.prompt.max_relation_fields', 25),
        ));

        $this->app->singleton(QueryPromptBuilder::class, fn ($app): QueryPromptBuilder => new QueryPromptBuilder(
            $app->make(PromptSchemaSerializer::class),
            $app->make(RelationResolver::class),
            $app->make(Limits::class),
            $app->make(Clock::class),
            (bool) $app->make(Config::class)->get('intentql.prompt.include_relations', true),
        ));

        $this->app->singleton(EntityCatalogPromptBuilder::class, fn ($app): EntityCatalogPromptBuilder => new EntityCatalogPromptBuilder(
            $app->make(SchemaRegistry::class),
            (bool) $app->make(Config::class)->get('intentql.catalog.include_fields', true),
            (int) $app->make(Config::class)->get('intentql.catalog.max_fields_per_entity', 30),
            $app->make(Limits::class)->maxTasks,
        ));

        $this->app->singleton(EntityRouter::class);

        $this->app->singleton(LabelResolver::class, fn ($app): LabelResolver => new LabelResolver(
            $app->make(SchemaRegistry::class),
            (int) $app->make(Config::class)->get('intentql.labels.max_ids_per_column', 500),
        ));

        $this->app->singleton(QueryExecutor::class);

        $this->app->singleton(QueryPipeline::class, function ($app): QueryPipeline {
            $config = $app->make(Config::class);

            return new QueryPipeline(
                $app->make(SchemaRegistry::class),
                $app->make(QueryPromptBuilder::class),
                $app->make(QueryDefinitionFactory::class),
                $app->make(QueryNormalizer::class),
                $app->make(QueryValidator::class),
                $app->make(QueryPolicy::class),
                $app->make(QueryCompiler::class),
                $app->make(QueryExecutor::class),
                $app->bound(Dispatcher::class) ? $app->make(Dispatcher::class) : null,
                array_values((array) $config->get('intentql.security.denied_fields', [])),
                (bool) $config->get('intentql.security.exclude_hidden', true),
                $app->make(RelationResolver::class),
                (int) $config->get('intentql.planner.repair_attempts', 1),
            );
        });
    }
}
