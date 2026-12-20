<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\AI\DTO\AiResponse;
use Prolaxu\IntentQL\AI\Exceptions\AiProviderException;
use Prolaxu\IntentQL\AI\Exceptions\InvalidAiResponseException;
use Prolaxu\IntentQL\AI\Support\JsonExtractor;
use Prolaxu\IntentQL\Prompt\QueryPrompt;

/**
 * A locally hosted planner through Ollama's /api/chat endpoint. Runs with format=json
 * and a zero temperature so a local model stays as deterministic as a hosted one.
 */
final readonly class OllamaProvider implements LanguageModel
{
    public const NAME = 'ollama';

    /** Ollama's own default is small enough to cut the schema out of the prompt unnoticed. */
    public const CONTEXT_LENGTH = 16384;

    public function __construct(
        private HttpFactory $http,
        private string $model = 'llama3.1',
        private string $baseUrl = 'http://localhost:11434',
        private int $timeout = 120,
        private int $retries = 1,
        private int $retryDelay = 500,
        private float $temperature = 0.0,
        private ?string $apiKey = null,
        private ?int $numCtx = self::CONTEXT_LENGTH,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function generate(QueryPrompt $prompt): AiResponse
    {
        $response = $this->send($prompt);

        if (! $response->successful()) {
            if ($response->status() === 429) {
                throw AiProviderException::rateLimited(self::NAME, $response->header('Retry-After') ?: null);
            }

            throw AiProviderException::requestFailed(self::NAME, $response->status(), $this->errorDetail($response));
        }

        $text = $response->json('message.content');

        if (! is_string($text) || trim($text) === '') {
            throw InvalidAiResponseException::emptyCompletion(self::NAME, $response->json('done_reason'));
        }

        $payload = JsonExtractor::decode($text);

        if ($payload === null) {
            throw InvalidAiResponseException::notJson(self::NAME, $text);
        }

        return AiResponse::fromPayload(self::NAME, $payload, $text, $this->usage($response));
    }

    private function send(QueryPrompt $prompt): Response
    {
        $options = ['temperature' => $this->temperature];

        if ($this->numCtx !== null) {
            $options['num_ctx'] = $this->numCtx;
        }

        try {
            $request = $this->http
                ->baseUrl(rtrim($this->baseUrl, '/'))
                ->timeout($this->timeout)
                ->retry($this->retries, $this->retryDelay, throw: false);

            if ($this->apiKey !== null && $this->apiKey !== '') {
                $request = $request->withToken($this->apiKey);
            }

            return $request->post('/api/chat', [
                'model' => $this->model,
                'stream' => false,
                'format' => 'json',
                'options' => $options,
                'messages' => [
                    ['role' => 'system', 'content' => $prompt->instructions],
                    ['role' => 'user', 'content' => $prompt->userMessage()],
                ],
            ]);
        } catch (ConnectionException $exception) {
            throw AiProviderException::unreachable(self::NAME, $exception);
        }
    }

    private function errorDetail(Response $response): string
    {
        $message = $response->json('error');

        return mb_substr(is_string($message) && $message !== '' ? $message : 'no error message returned', 0, 300);
    }

    /**
     * @return array<string, mixed>
     */
    private function usage(Response $response): array
    {
        return array_filter([
            'promptTokenCount' => $response->json('prompt_eval_count'),
            'candidatesTokenCount' => $response->json('eval_count'),
            'totalDurationNs' => $response->json('total_duration'),
        ], static fn (mixed $value): bool => $value !== null);
    }
}
