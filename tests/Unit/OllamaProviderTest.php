<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prolaxu\IntentQL\AI\Exceptions\AiProviderException;
use Prolaxu\IntentQL\AI\Exceptions\InvalidAiResponseException;
use Prolaxu\IntentQL\AI\Providers\OllamaProvider;
use Prolaxu\IntentQL\Prompt\QueryPrompt;

function ollama(): OllamaProvider
{
    return new OllamaProvider(
        http: app(HttpFactory::class),
        model: 'llama3.1',
        baseUrl: 'http://localhost:11434',
        retries: 1,
        retryDelay: 0,
    );
}

function ollamaPrompt(): QueryPrompt
{
    return new QueryPrompt('instructions', ['entity' => 'orders'], 'Top agents this month');
}

it('asks a local model for json and decodes the payload', function (): void {
    Http::fake(['*' => Http::response([
        'message' => ['role' => 'assistant', 'content' => '{"entity":"orders","limit":5}'],
        'prompt_eval_count' => 300,
        'eval_count' => 42,
    ])]);

    $response = ollama()->generate(ollamaPrompt());

    expect($response->payload)->toBe(['entity' => 'orders', 'limit' => 5])
        ->and($response->name ?? null)->toBeNull()
        ->and($response->provider)->toBe('ollama')
        ->and($response->usage['candidatesTokenCount'])->toBe(42);

    Http::assertSent(function (Request $request): bool {
        $body = $request->data();

        return $request->url() === 'http://localhost:11434/api/chat'
            && $body['model'] === 'llama3.1'
            && $body['stream'] === false
            && $body['format'] === 'json'
            && $body['options']['temperature'] === 0.0
            && $body['messages'][0]['role'] === 'system';
    });
});

it('fails cleanly when a local model returns prose', function (): void {
    Http::fake(['*' => Http::response(['message' => ['content' => 'Sure! Here you go.']])]);

    ollama()->generate(ollamaPrompt());
})->throws(InvalidAiResponseException::class, 'did not return parsable JSON');

it('fails cleanly when the local model is not running', function (): void {
    Http::fake(['*' => Http::response(['error' => 'model "llama3.1" not found'], 404)]);

    ollama()->generate(ollamaPrompt());
})->throws(AiProviderException::class, 'returned HTTP 404: model "llama3.1" not found');

it('fails cleanly on an empty local completion', function (): void {
    Http::fake(['*' => Http::response(['message' => ['content' => '   '], 'done_reason' => 'length'])]);

    ollama()->generate(ollamaPrompt());
})->throws(InvalidAiResponseException::class, 'empty completion');
