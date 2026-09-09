<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\AI\DTO\AiError;
use Prolaxu\IntentQL\AI\Exceptions\UnsupportedQueryException;
use Prolaxu\IntentQL\Prompt\EntityCatalogPromptBuilder;
use Prolaxu\IntentQL\Support\Limits;

/**
 * Chooses which data source a free-text request is about. A request that asks several
 * independent questions becomes several tasks, each named against the catalogue. The
 * planner returns names, never model classes, and a name that is not in the catalogue
 * is rejected outright.
 */
final readonly class EntityRouter
{
    public function __construct(
        private EntityCatalogPromptBuilder $prompts,
        private Limits $limits = new Limits,
    ) {}

    /**
     * @param  list<EntityCandidate>  $candidates
     */
    public function route(string $question, array $candidates, LanguageModel $planner): EntityCandidate
    {
        $task = $this->tasks($question, $candidates, $planner)[0]
            ?? throw new UnsupportedQueryException(new AiError(
                'NO_MATCHING_ENTITY',
                'The router did not name a data source for this request.',
            ));

        return $task->entity;
    }

    /**
     * @param  list<EntityCandidate>  $candidates
     * @return list<RoutedTask>
     */
    public function tasks(string $question, array $candidates, LanguageModel $planner): array
    {
        if ($candidates === []) {
            throw new UnsupportedQueryException(new AiError(
                'NO_MATCHING_ENTITY',
                'No data sources are available to answer this request.',
            ));
        }

        if (count($candidates) === 1) {
            return [new RoutedTask($question, $candidates[0])];
        }

        $response = $planner->generate($this->prompts->build($candidates, $question));

        if ($response->failed()) {
            throw new UnsupportedQueryException($response->error);
        }

        $tasks = $this->parse($response->payload, $question, $candidates);

        if ($tasks === []) {
            throw new UnsupportedQueryException(new AiError(
                'NO_MATCHING_ENTITY',
                'The router did not name a data source for this request.',
            ));
        }

        return $tasks;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<EntityCandidate>  $candidates
     * @return list<RoutedTask>
     */
    private function parse(array $payload, string $question, array $candidates): array
    {
        $raw = $payload['tasks'] ?? null;

        if (! is_array($raw)) {
            $chosen = $payload['entity'] ?? null;

            if (! is_string($chosen) || $chosen === '') {
                return [];
            }

            return [new RoutedTask($question, $this->requireMatch($chosen, $candidates))];
        }

        $tasks = [];
        $unknown = null;

        foreach ($raw as $item) {
            if (count($tasks) >= $this->limits->maxTasks) {
                break;
            }

            if (! is_array($item)) {
                continue;
            }

            $prompt = $this->taskPrompt($item, $question);
            $chosen = $item['entity'] ?? null;

            if ($prompt === null || ! is_string($chosen) || $chosen === '') {
                continue;
            }

            $entity = $this->match($chosen, $candidates);

            if ($entity === null) {
                $unknown = $chosen;

                continue;
            }

            $tasks[] = new RoutedTask($prompt, $entity);
        }

        if ($tasks === [] && $unknown !== null) {
            $this->requireMatch($unknown, $candidates);
        }

        return $tasks;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function taskPrompt(array $item, string $fallback): ?string
    {
        $prompt = $item['prompt'] ?? $item['question'] ?? $fallback;

        if (! is_string($prompt)) {
            return null;
        }

        $prompt = trim($prompt);

        return $prompt === '' ? null : $prompt;
    }

    /**
     * @param  list<EntityCandidate>  $candidates
     */
    private function requireMatch(string $chosen, array $candidates): EntityCandidate
    {
        return $this->match($chosen, $candidates) ?? throw new UnsupportedQueryException(new AiError(
            'NO_MATCHING_ENTITY',
            sprintf('No data source named [%s] is available for this request.', mb_substr($chosen, 0, 60)),
        ));
    }

    /**
     * @param  list<EntityCandidate>  $candidates
     */
    private function match(string $chosen, array $candidates): ?EntityCandidate
    {
        foreach ($candidates as $candidate) {
            if ($candidate->matches($chosen)) {
                return $candidate;
            }
        }

        return null;
    }
}
