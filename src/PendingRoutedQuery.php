<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\AI\DTO\AiError;
use Prolaxu\IntentQL\AI\Exceptions\UnsupportedQueryException;
use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Exceptions\MissingPromptException;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\QueryResult;
use Prolaxu\IntentQL\Runtime\EntityCandidate;
use Prolaxu\IntentQL\Runtime\EntityRouter;
use Prolaxu\IntentQL\Runtime\RoutedReport;
use Prolaxu\IntentQL\Runtime\RoutedTask;
use Throwable;

/**
 * A prompt with no named entity. The data source is chosen from the supplied candidates
 * before planning, so the caller can offer a single free-text box. A prompt that asks
 * several independent questions becomes several reports.
 */
final class PendingRoutedQuery
{
    private ?string $prompt = null;

    private ?LanguageModel $planner = null;

    private ?Authenticatable $user = null;

    private ?Closure $scope = null;

    private ?int $limit = null;

    private ?EntityCandidate $resolved = null;

    /** @var list<RoutedTask>|null */
    private ?array $tasks = null;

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
        $this->tasks = null;
        $this->resolved = null;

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
        $task = $this->firstTask();
        $result = $this->pendingFor($task)->get()->withModel($task->entity->model);
        $this->resolved = $task->entity;

        return $result;
    }

    /**
     * @return list<RoutedReport>
     */
    public function getAll(): array
    {
        return iterator_to_array($this->getEach(), false);
    }

    /**
     * Runs each task as it is reached so a caller can stream a report the moment it is ready.
     *
     * @return \Generator<int, RoutedReport>
     */
    public function getEach(): \Generator
    {
        foreach ($this->tasks() as $index => $task) {
            yield $index => $this->run($task);
        }
    }

    public function compile(): CompiledQuery
    {
        return $this->pendingFor($this->firstTask())->compile();
    }

    /**
     * @return array{entity: EntityCandidate, query: QueryDefinition, sql: string, bindings: list<mixed>}
     */
    public function explain(): array
    {
        $task = $this->firstTask();
        $explanation = $this->pendingFor($task)->explain();

        return ['entity' => $task->entity, ...$explanation];
    }

    /**
     * @return list<RoutedReport>
     */
    public function explainAll(): array
    {
        return iterator_to_array($this->explainEach(), false);
    }

    /**
     * @return \Generator<int, RoutedReport>
     */
    public function explainEach(): \Generator
    {
        foreach ($this->tasks() as $index => $task) {
            yield $index => $this->explainTask($task);
        }
    }

    /**
     * The data source that was chosen, available after the query has run.
     */
    public function resolvedEntity(): ?EntityCandidate
    {
        return $this->resolved;
    }

    /**
     * Route now and return the data source of the first task, without planning. Lets a
     * caller report progress between the two model calls; the routing decision is
     * memoised, so compile() and get() do not repeat it.
     */
    public function resolveEntity(): EntityCandidate
    {
        return $this->firstTask()->entity;
    }

    /**
     * @return list<RoutedTask>
     */
    public function tasks(): array
    {
        if ($this->prompt === null || trim($this->prompt) === '') {
            throw MissingPromptException::make();
        }

        return $this->tasks ??= $this->router->tasks(
            $this->prompt,
            $this->candidates,
            $this->planner ?? $this->manager->provider(),
        );
    }

    private function firstTask(): RoutedTask
    {
        return $this->tasks()[0];
    }

    private function run(RoutedTask $task): RoutedReport
    {
        try {
            $result = $this->pendingFor($task)->get()->withModel($task->entity->model);
            $this->resolved ??= $task->entity;

            return new RoutedReport($task->prompt, $task->entity, $result);
        } catch (UnsupportedQueryException $exception) {
            return new RoutedReport($task->prompt, $task->entity, error: $exception->error);
        } catch (QueryValidationException $exception) {
            return new RoutedReport(
                $task->prompt,
                $task->entity,
                error: new AiError('INVALID_QUERY', $exception->getMessage()),
                reasons: $exception->errors(),
            );
        } catch (Throwable $exception) {
            return new RoutedReport(
                $task->prompt,
                $task->entity,
                error: new AiError('QUERY_FAILED', $exception->getMessage()),
            );
        }
    }

    private function explainTask(RoutedTask $task): RoutedReport
    {
        try {
            $compiled = $this->pendingFor($task)->compile();
            $this->resolved ??= $task->entity;

            return new RoutedReport(
                $task->prompt,
                $task->entity,
                result: new QueryResult($compiled->definition, collect(), $compiled),
            );
        } catch (UnsupportedQueryException $exception) {
            return new RoutedReport($task->prompt, $task->entity, error: $exception->error);
        } catch (QueryValidationException $exception) {
            return new RoutedReport(
                $task->prompt,
                $task->entity,
                error: new AiError('INVALID_QUERY', $exception->getMessage()),
                reasons: $exception->errors(),
            );
        } catch (Throwable $exception) {
            return new RoutedReport(
                $task->prompt,
                $task->entity,
                error: new AiError('QUERY_FAILED', $exception->getMessage()),
            );
        }
    }

    private function pendingFor(RoutedTask $task): PendingQuery
    {
        $constraints = $task->entity->constraints;

        $pending = $this->manager->for($task->entity->model)
            ->denyFields($constraints->denyFields)
            ->denyRelations($constraints->denyRelations)
            ->prompt($task->prompt)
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
