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
 * Any endpoint speaking the OpenAI chat-completions shape: OpenAI itself, Azure OpenAI,
 * OpenRouter, or a self-hosted gateway. Point base_url at the gateway, add whatever
 * headers it wants, and the engine downstream is unchanged.
 */
final readonly class OpenAiProvider implements LanguageModel
{
    public const NAME = 'openai';

    public function __construct(
        private HttpFactory $http,
        private string $apiKey,
        private string $model = 'gpt-4o-mini',
        private string $baseUrl = 'https://api.openai.com/v1',
        private int $timeout = 30,
        private int $retries = 2,
        private int $retryDelay = 500,
        private float $temperature = 0.0,
        private ?int $maxOutputTokens = 2048,
        private string $name = self::NAME,
        private array $headers = [],
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function generate(QueryPrompt $prompt): AiResponse
    {
        if (trim($this->apiKey) === '') {
            throw AiProviderException::notConfigured($this->name, 'api_key');
        }

        $response = $this->send($prompt);

        if (! $response->successful()) {
            if ($response->status() === 429) {
                throw AiProviderException::rateLimited($this->name, $response->header('Retry-After') ?: null);
            }

            throw AiProviderException::requestFailed($this->name, $response->status(), $this->errorDetail($response));
        }

        $text = $response->json('choices.0.message.content');

        if (! is_string($text) || trim($text) === '') {
            throw InvalidAiResponseException::emptyCompletion($this->name, $response->json('choices.0.finish_reason'));
        }

        $payload = JsonExtractor::decode($text);

        if ($payload === null) {
            throw InvalidAiResponseException::notJson($this->name, $text);
        }

        $usage = $response->json('usage');

        return AiResponse::fromPayload($this->name, $payload, $text, is_array($usage) ? $usage : []);
    }

    private function send(QueryPrompt $prompt): Response
    {
        $body = [
            'model' => $this->model,
            'temperature' => $this->temperature,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $prompt->instructions],
                ['role' => 'user', 'content' => $prompt->userMessage()],
            ],
        ];

        if ($this->maxOutputTokens !== null) {
            $body['max_completion_tokens'] = $this->maxOutputTokens;
        }

        try {
            $request = $this->http
                ->baseUrl(rtrim($this->baseUrl, '/'))
                ->withToken($this->apiKey)
                ->timeout($this->timeout)
                ->retry($this->retries, $this->retryDelay, throw: false);

            if ($this->headers !== []) {
                $request = $request->withHeaders($this->headers);
            }

            return $request->post('/chat/completions', $body);
        } catch (ConnectionException $exception) {
            throw AiProviderException::unreachable($this->name, $exception);
        }
    }

    private function errorDetail(Response $response): string
    {
        $message = $response->json('error.message');

        if (! is_string($message) || $message === '') {
            $message = 'no error message returned';
        }

        return mb_substr(str_replace($this->apiKey, '[redacted]', $message), 0, 300);
    }
}
