<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

use Illuminate\Contracts\Events\Dispatcher;
use Prolaxu\IntentQL\AI\DTO\AiResponse;
use Prolaxu\IntentQL\AI\Exceptions\UnsupportedQueryException;
use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Compiler\Contracts\QueryCompiler;
use Prolaxu\IntentQL\Events\QueryExecuted;
use Prolaxu\IntentQL\Events\QueryPlanned;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Prompt\QueryPromptBuilder;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\QueryDefinitionFactory;
use Prolaxu\IntentQL\Query\QueryResult;
use Prolaxu\IntentQL\Schema\SchemaRegistry;
use Prolaxu\IntentQL\Validation\Contracts\QueryPolicy;
use Prolaxu\IntentQL\Validation\QueryConstraints;
use Prolaxu\IntentQL\Validation\QueryContext;
use Prolaxu\IntentQL\Validation\QueryNormalizer;
use Prolaxu\IntentQL\Validation\QueryValidator;

/**
 * The fixed order of operations: inspect, narrow, plan, parse, normalize, validate,
 * authorize, compile. Nothing downstream of the planner trusts anything it returned.
 */
final readonly class QueryPipeline
{
    /**
     * @param  list<string>  $globallyDeniedFields
     */
    public function __construct(
        private SchemaRegistry $schema,
        private QueryPromptBuilder $prompts,
        private QueryDefinitionFactory $factory,
        private QueryNormalizer $normalizer,
        private QueryValidator $validator,
        private QueryPolicy $policy,
        private QueryCompiler $compiler,
        private QueryExecutor $executor,
        private ?Dispatcher $events = null,
        private array $globallyDeniedFields = [],
        private bool $excludeHiddenFields = true,
    ) {}

    public function compile(QueryRequest $request): CompiledQuery
    {
        [, $compiled] = $this->planAndCompile($request);

        return $compiled;
    }

    public function execute(QueryRequest $request): QueryResult
    {
        [$context, $compiled, $response] = $this->planAndCompile($request);

        $startedAt = microtime(true);
        $data = $this->executor->run($compiled);
        $duration = (microtime(true) - $startedAt) * 1000;

        $this->events?->dispatch(new QueryExecuted($context, $compiled, $data->count(), $duration));

        return new QueryResult($compiled->definition, $data, $compiled, $response);
    }

    /**
     * @return array{QueryContext, CompiledQuery, AiResponse}
     */
    private function planAndCompile(QueryRequest $request): array
    {
        $constraints = $this->effectiveConstraints($request->constraints);
        $entity = $this->narrowedEntity($request->model, $constraints);
        $context = new QueryContext($request->model, $entity, $constraints, $request->prompt, $request->user);

        [$definition, $response] = $this->plan($context, $request);
        $compiled = $this->compiler->compile($definition, $entity);

        if ($request->scope !== null) {
            ($request->scope)($compiled->builder());
        }

        return [$context, $compiled, $response];
    }

    /**
     * @return array{QueryDefinition, AiResponse}
     */
    private function plan(QueryContext $context, QueryRequest $request): array
    {
        $prompt = $this->prompts->build($context->entity, $context->constraints, $request->prompt);
        $response = $request->planner->generate($prompt);

        if ($response->failed()) {
            throw new UnsupportedQueryException($response->error);
        }

        $definition = $this->factory->make($response->payload, $context->entity->table);
        $definition = $this->normalizer->normalize($definition, $context->entity, $context->constraints);

        $this->validator->validate($definition, $context->entity, $context->constraints);
        $this->policy->authorize($context, $definition);

        $this->events?->dispatch(new QueryPlanned($context, $definition, $response));

        return [$definition, $response];
    }

    private function effectiveConstraints(QueryConstraints $constraints): QueryConstraints
    {
        return $constraints->denyingFields($this->globallyDeniedFields);
    }

    private function narrowedEntity(string $model, QueryConstraints $constraints): EntityMetadata
    {
        return $this->schema->get($model)->restrict(
            allowFields: $constraints->allowFields,
            denyFields: $constraints->denyFields,
            allowRelations: $constraints->rootRelations(),
            denyRelations: $constraints->denyRelations,
            excludeHidden: $this->excludeHiddenFields,
        );
    }
}
