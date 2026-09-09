<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Exceptions\MissingPromptException;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\QueryResult;
use Prolaxu\IntentQL\Runtime\QueryRequest;
use Prolaxu\IntentQL\Validation\QueryConstraints;

/**
 * The fluent entry point. Nothing here talks to a model or the database until one of
 * get(), compile() or explain() is called.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 */
final class PendingQuery
{
    private ?string $prompt = null;

    private ?LanguageModel $planner = null;

    private ?Authenticatable $user = null;

    private ?Closure $scope = null;

    /**
     * @param  class-string<TModel>  $model
     */
    public function __construct(
        private readonly IntentQLManager $manager,
        private readonly string $model,
        private QueryConstraints $constraints,
    ) {}

    public function prompt(string $prompt): self
    {
        $this->prompt = $prompt;

        return $this;
    }

    /**
     * Reads better at a call site than prompt(); behaves identically.
     */
    public function ask(string $prompt): self
    {
        return $this->prompt($prompt);
    }

    /**
     * @param  list<string>  $fields
     */
    public function allowFields(array $fields): self
    {
        $this->constraints = $this->constraints->allowingFields($fields);

        return $this;
    }

    /**
     * @param  list<string>  $fields
     */
    public function denyFields(array $fields): self
    {
        $this->constraints = $this->constraints->denyingFields($fields);

        return $this;
    }

    /**
     * @param  list<string>  $relations
     */
    public function allowRelations(array $relations): self
    {
        $this->constraints = $this->constraints->allowingRelations($relations);

        return $this;
    }

    /**
     * @param  list<string>  $relations
     */
    public function relations(array $relations): self
    {
        return $this->allowRelations($relations);
    }

    /**
     * @param  list<string>  $relations
     */
    public function denyRelations(array $relations): self
    {
        $this->constraints = $this->constraints->denyingRelations($relations);

        return $this;
    }

    /**
     * A hard ceiling on returned rows. The planner cannot raise it.
     */
    public function limit(int $limit): self
    {
        $this->constraints = $this->constraints->withMaxResults($limit);

        return $this;
    }

    public function provider(LanguageModel|string $provider): self
    {
        $this->planner = $provider instanceof LanguageModel
            ? $provider
            : $this->manager->provider($provider);

        return $this;
    }

    public function actingAs(?Authenticatable $user): self
    {
        $this->user = $user;

        return $this;
    }

    /**
     * Applied to the compiled builder after validation, for constraints the caller owns
     * such as tenant scoping.
     *
     * @param  Closure(Builder):void  $scope
     */
    public function scope(Closure $scope): self
    {
        $this->scope = $scope;

        return $this;
    }

    public function get(): QueryResult
    {
        return $this->manager->pipeline()->execute($this->request());
    }

    public function compile(): CompiledQuery
    {
        return $this->manager->pipeline()->compile($this->request());
    }

    public function toSql(): string
    {
        return $this->compile()->toSql();
    }

    /**
     * Plans and compiles without executing.
     *
     * @return array{query: QueryDefinition, sql: string, bindings: list<mixed>}
     */
    public function explain(): array
    {
        $compiled = $this->compile();

        return [
            'query' => $compiled->definition,
            'sql' => $compiled->toSql(),
            'bindings' => $compiled->bindings(),
        ];
    }

    public function metadata(): EntityMetadata
    {
        return $this->manager->inspect($this->model);
    }

    public function constraints(): QueryConstraints
    {
        return $this->constraints;
    }

    private function request(): QueryRequest
    {
        if ($this->prompt === null || trim($this->prompt) === '') {
            throw MissingPromptException::make();
        }

        return new QueryRequest(
            model: $this->model,
            prompt: $this->prompt,
            constraints: $this->constraints,
            planner: $this->planner ?? $this->manager->provider(),
            user: $this->user,
            scope: $this->scope,
        );
    }
}
