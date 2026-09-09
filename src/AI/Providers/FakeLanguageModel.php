<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\Providers;

use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\AI\DTO\AiResponse;
use Prolaxu\IntentQL\AI\Exceptions\InvalidAiResponseException;
use Prolaxu\IntentQL\Prompt\QueryPrompt;
use Throwable;

/**
 * A deterministic planner for tests: hand it the payloads (or exceptions) it should
 * return, and assert on the prompts it received.
 */
final class FakeLanguageModel implements LanguageModel
{
    /** @var list<array<string, mixed>|Throwable> */
    private array $queue;

    /** @var list<QueryPrompt> */
    private array $received = [];

    /**
     * @param  list<array<string, mixed>|Throwable>  $responses
     */
    public function __construct(array $responses = [])
    {
        $this->queue = $responses;
    }

    public function name(): string
    {
        return 'fake';
    }

    /**
     * @param  array<string, mixed>|Throwable  $response
     */
    public function push(array|Throwable $response): self
    {
        $this->queue[] = $response;

        return $this;
    }

    public function generate(QueryPrompt $prompt): AiResponse
    {
        $this->received[] = $prompt;

        if ($this->queue === []) {
            throw InvalidAiResponseException::emptyCompletion($this->name(), 'no fake response queued');
        }

        $next = count($this->queue) > 1 ? array_shift($this->queue) : $this->queue[0];

        if ($next instanceof Throwable) {
            throw $next;
        }

        return AiResponse::fromPayload($this->name(), $next, json_encode($next) ?: null);
    }

    /**
     * @return list<QueryPrompt>
     */
    public function received(): array
    {
        return $this->received;
    }

    public function lastPrompt(): ?QueryPrompt
    {
        return $this->received === [] ? null : $this->received[count($this->received) - 1];
    }
}
