<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Exceptions\MissingPromptException;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\QueryResult;
use Prolaxu\IntentQL\Runtime\EntityCandidate;
use Prolaxu\IntentQL\Runtime\EntityRouter;

/**
 * A prompt with no named entity. The data source is chosen from the supplied candidates
 * before planning, so the caller can offer a single free-text box.
 */
final class PendingRoutedQuery
{
    private ?string $prompt = null;

    private ?LanguageModel $planner = null;

    private ?Authenticatable $user = null;

    private ?Closure $scope = null;

    private ?int $limit = null;

    private ?EntityCandidate $resolved = null;

    /**
     * @param  list<EntityCandidate>  $candidates
     */
    public function __construct(
        private readonly IntentQLManager $manager,
        private readonly EntityRouter $router,
        private readonly array $candidates,
    ) {}

    public function prompt(string $prompt): self
    {
        $this->prompt = $prompt;

        return $this;
    }

    public function ask(string $prompt): self
    {
        return $this->prompt($prompt);
    }

    public function limit(int $limit): self
    {
        $this->limit = $limit;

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
     * @param  Closure(Builder):void  $scope
     */
    public function scope(Closure $scope): self
    {
        $this->scope = $scope;

        return $this;
    }

    public function get(): QueryResult
    {
        $candidate = $this->route();

        return $this->pendingFor($candidate)->get()->withModel($candidate->model);
    }

    public function compile(): CompiledQuery
    {
        return $this->pendingFor($this->route())->compile();
    }

    /**
     * @return array{entity: EntityCandidate, query: QueryDefinition, sql: string, bindings: list<mixed>}
     */
    public function explain(): array
    {
        $candidate = $this->route();
        $explanation = $this->pendingFor($candidate)->explain();

        return ['entity' => $candidate, ...$explanation];
    }

    /**
     * The data source that was chosen, available after the query has run.
     */
    public function resolvedEntity(): ?EntityCandidate
    {
        return $this->resolved;
    }

    private function route(): EntityCandidate
    {
        if ($this->prompt === null || trim($this->prompt) === '') {
            throw MissingPromptException::make();
        }

        return $this->resolved ??= $this->router->route(
            $this->prompt,
            $this->candidates,
            $this->planner ?? $this->manager->provider(),
        );
    }

    private function pendingFor(EntityCandidate $candidate): PendingQuery
    {
        $constraints = $candidate->constraints;

        $pending = $this->manager->for($candidate->model)
            ->denyFields($constraints->denyFields)
            ->denyRelations($constraints->denyRelations)
            ->prompt((string) $this->prompt)
            ->actingAs($this->user);

        if ($constraints->allowFields !== null) {
            $pending->allowFields($constraints->allowFields);
        }

        if ($constraints->allowRelations !== null) {
            $pending->allowRelations($constraints->allowRelations);
        }

        $ceiling = $this->ceiling($constraints->maxResults);

        if ($ceiling !== null) {
            $pending->limit($ceiling);
        }

        if ($this->planner !== null) {
            $pending->provider($this->planner);
        }

        if ($this->scope !== null) {
            $pending->scope($this->scope);
        }

        return $pending;
    }

    private function ceiling(?int $configured): ?int
    {
        $values = array_filter([$configured, $this->limit], static fn (?int $v): bool => $v !== null && $v > 0);

        return $values === [] ? null : (int) min($values);
    }
}
