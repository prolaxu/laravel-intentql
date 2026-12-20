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
 * Google Gemini over the plain generateContent REST endpoint. No SDK: the request is
 * three JSON keys, and Laravel's HTTP client already gives retries, timeouts and fakes.
 */
final readonly class GeminiProvider implements LanguageModel
{
    public const NAME = 'gemini';

    public function __construct(
        private HttpFactory $http,
        private string $apiKey,
        private string $model = 'gemini-3.5-flash-lite',
        private string $baseUrl = 'https://generativelanguage.googleapis.com',
        private string $apiVersion = 'v1beta',
        private int $timeout = 30,
        private int $retries = 2,
        private int $retryDelay = 500,
        private float $temperature = 0.0,
        private int $maxOutputTokens = 2048,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function generate(QueryPrompt $prompt): AiResponse
    {
        if (trim($this->apiKey) === '') {
            throw AiProviderException::notConfigured(self::NAME, 'api_key');
        }

        $response = $this->send($prompt);

        $this->guardTransport($response);

        $body = $response->json();

        if (! is_array($body)) {
            throw InvalidAiResponseException::notJson(self::NAME, $response->body());
        }

        $text = $this->completionText($body);
        $payload = JsonExtractor::decode($text);

        if ($payload === null) {
            throw InvalidAiResponseException::notJson(self::NAME, $text);
        }

        return AiResponse::fromPayload(self::NAME, $payload, $text, $this->usage($body));
    }

    private function send(QueryPrompt $prompt): Response
    {
        try {
            return $this->http
                ->baseUrl(rtrim($this->baseUrl, '/'))
                ->withHeaders([
                    'x-goog-api-key' => $this->apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->timeout($this->timeout)
                ->retry($this->retries, $this->retryDelay, throw: false)
                ->post($this->endpoint(), $this->payload($prompt));
        } catch (ConnectionException $exception) {
            throw AiProviderException::unreachable(self::NAME, $exception);
        }
    }

    private function endpoint(): string
    {
        return sprintf('/%s/models/%s:generateContent', $this->apiVersion, $this->model);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(QueryPrompt $prompt): array
    {
        return [
            'system_instruction' => [
                'parts' => [['text' => $prompt->instructions]],
            ],
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => $prompt->userMessage()]],
            ]],
            'generationConfig' => [
                'temperature' => $this->temperature,
                'candidateCount' => 1,
                'maxOutputTokens' => $this->maxOutputTokens,
                'responseMimeType' => 'application/json',
            ],
        ];
    }

    private function guardTransport(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        if ($response->status() === 429) {
            throw AiProviderException::rateLimited(self::NAME, $response->header('Retry-After') ?: null);
        }

        throw AiProviderException::requestFailed(self::NAME, $response->status(), $this->errorDetail($response));
    }

    /**
     * Only the provider's own message is surfaced, never the request that carried the key.
     */
    private function errorDetail(Response $response): string
    {
        $message = $response->json('error.message');

        if (! is_string($message) || $message === '') {
            $message = $response->json('error.status');
        }

        if (! is_string($message) || $message === '') {
            $message = 'no error message returned';
        }

        return mb_substr(str_replace($this->apiKey, '[redacted]', $message), 0, 300);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function completionText(array $body): string
    {
        $parts = data_get($body, 'candidates.0.content.parts', []);
        $text = '';

        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $text .= $part['text'];
                }
            }
        }

        if (trim($text) !== '') {
            return $text;
        }

        $reason = data_get($body, 'promptFeedback.blockReason')
            ?? data_get($body, 'candidates.0.finishReason');

        throw InvalidAiResponseException::emptyCompletion(self::NAME, is_string($reason) ? $reason : null);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function usage(array $body): array
    {
        $usage = $body['usageMetadata'] ?? [];

        return is_array($usage) ? $usage : [];
    }
}
