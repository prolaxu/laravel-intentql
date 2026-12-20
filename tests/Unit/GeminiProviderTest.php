<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prolaxu\IntentQL\AI\Exceptions\AiProviderException;
use Prolaxu\IntentQL\AI\Exceptions\InvalidAiResponseException;
use Prolaxu\IntentQL\AI\Providers\GeminiProvider;
use Prolaxu\IntentQL\Prompt\QueryPrompt;

function geminiBody(string $text): array
{
    return [
        'candidates' => [[
            'content' => ['parts' => [['text' => $text]]],
            'finishReason' => 'STOP',
        ]],
        'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 40],
    ];
}

function gemini(string $apiKey = 'secret-key'): GeminiProvider
{
    return new GeminiProvider(
        http: app(HttpFactory::class),
        apiKey: $apiKey,
        model: 'gemini-3.5-flash-lite',
        retries: 1,
        retryDelay: 0,
    );
}

function samplePrompt(): QueryPrompt
{
    return new QueryPrompt('instructions', ['entity' => 'orders'], 'Show completed orders');
}

it('sends the schema and the question and returns the decoded payload', function (): void {
    Http::fake([
        '*' => Http::response(geminiBody('{"entity":"orders","limit":10}')),
    ]);

    $response = gemini()->generate(samplePrompt());

    expect($response->payload)->toBe(['entity' => 'orders', 'limit' => 10])
        ->and($response->failed())->toBeFalse()
        ->and($response->usage['promptTokenCount'])->toBe(120);

    Http::assertSent(function (Request $request): bool {
        $body = $request->data();

        return str_contains($request->url(), '/v1beta/models/gemini-3.5-flash-lite:generateContent')
            && $request->header('x-goog-api-key')[0] === 'secret-key'
            && $body['generationConfig']['temperature'] === 0.0
            && $body['generationConfig']['responseMimeType'] === 'application/json'
            && $body['system_instruction']['parts'][0]['text'] === 'instructions'
            && str_contains($body['contents'][0]['parts'][0]['text'], 'Show completed orders')
            && str_contains($body['contents'][0]['parts'][0]['text'], '"entity":"orders"');
    });
});

it('recovers json wrapped in a markdown fence', function (): void {
    Http::fake(['*' => Http::response(geminiBody("```json\n{\"entity\":\"orders\"}\n```"))]);

    expect(gemini()->generate(samplePrompt())->payload)->toBe(['entity' => 'orders']);
});

it('surfaces the planner error envelope', function (): void {
    Http::fake(['*' => Http::response(geminiBody(
        '{"error":{"code":"UNSUPPORTED_QUERY","message":"The requested field \'profit_margin\' is not available."}}'
    ))]);

    $response = gemini()->generate(samplePrompt());

    expect($response->failed())->toBeTrue()
        ->and($response->error?->code)->toBe('UNSUPPORTED_QUERY')
        ->and($response->error?->message)->toContain('profit_margin');
});

it('fails cleanly on malformed json', function (): void {
    Http::fake(['*' => Http::response(geminiBody('I am afraid I cannot do that.'))]);

    gemini()->generate(samplePrompt());
})->throws(InvalidAiResponseException::class, 'did not return parsable JSON');

it('fails cleanly on an empty completion', function (): void {
    Http::fake(['*' => Http::response([
        'candidates' => [['content' => ['parts' => []], 'finishReason' => 'SAFETY']],
    ])]);

    gemini()->generate(samplePrompt());
})->throws(InvalidAiResponseException::class, 'empty completion');

it('reports rate limiting distinctly', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'quota']], 429, ['Retry-After' => '30'])]);

    gemini()->generate(samplePrompt());
})->throws(AiProviderException::class, 'rate limited');

it('reports api errors with their status', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);

    gemini()->generate(samplePrompt());
})->throws(AiProviderException::class, 'returned HTTP 400: API key not valid');

it('never leaks the api key in an error message', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'bad key secret-key here']], 403)]);

    try {
        gemini()->generate(samplePrompt());
    } catch (AiProviderException $exception) {
        expect($exception->getMessage())->not->toContain('secret-key')
            ->and($exception->getMessage())->toContain('[redacted]');

        return;
    }

    $this->fail('Expected an AiProviderException.');
});

it('reports an unreachable endpoint', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    gemini()->generate(samplePrompt());
})->throws(AiProviderException::class, 'Could not reach the [gemini] provider');

it('refuses to call out without an api key', function (): void {
    Http::fake();

    gemini('')->generate(samplePrompt());
})->throws(AiProviderException::class, 'missing required configuration [api_key]');
