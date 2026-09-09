<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prolaxu\IntentQL\AI\Exceptions\AiProviderException;
use Prolaxu\IntentQL\AI\Providers\OpenAiProvider;
use Prolaxu\IntentQL\Prompt\QueryPrompt;

function openAi(string $baseUrl = 'https://api.openai.com/v1', string $name = 'openai'): OpenAiProvider
{
    return new OpenAiProvider(
        http: app(HttpFactory::class),
        apiKey: 'sk-test',
        model: 'gpt-4o-mini',
        baseUrl: $baseUrl,
        retries: 1,
        retryDelay: 0,
        name: $name,
    );
}

it('talks to any chat-completions endpoint', function (): void {
    Http::fake(['*' => Http::response([
        'choices' => [['message' => ['content' => '{"entity":"orders"}'], 'finish_reason' => 'stop']],
        'usage' => ['total_tokens' => 210],
    ])]);

    $response = openAi()->generate(new QueryPrompt('instructions', [], 'question'));

    expect($response->payload)->toBe(['entity' => 'orders'])
        ->and($response->usage['total_tokens'])->toBe(210);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openai.com/v1/chat/completions'
        && $request->header('Authorization')[0] === 'Bearer sk-test'
        && $request->data()['response_format']['type'] === 'json_object');
});

it('can be pointed at a self hosted gateway under its own name', function (): void {
    Http::fake(['*' => Http::response([
        'choices' => [['message' => ['content' => '{"entity":"orders"}']]],
    ])]);

    $response = openAi('https://llm.internal/v1', 'local-gateway')->generate(new QueryPrompt('i', [], 'q'));

    expect($response->provider)->toBe('local-gateway');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://llm.internal/v1/chat/completions');
});

it('reports rate limiting from a chat completions endpoint', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'slow down']], 429)]);

    openAi()->generate(new QueryPrompt('i', [], 'q'));
})->throws(AiProviderException::class, 'rate limited');
