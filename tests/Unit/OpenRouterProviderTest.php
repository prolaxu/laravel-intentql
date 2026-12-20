<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prolaxu\IntentQL\AI\Exceptions\AiProviderException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Prompt\QueryPrompt;

beforeEach(function (): void {
    IntentQL::forgetOverride();

    config()->set('intentql.providers.openrouter', [
        'driver' => 'openrouter',
        'api_key' => 'sk-or-test',
        'model' => 'google/gemini-3.5-flash-lite',
        'base_url' => 'https://openrouter.ai/api/v1',
        'retries' => 1,
        'retry_delay' => 0,
        'site_url' => 'https://app.example.test',
        'app_name' => 'Sociair Reports',
    ]);
});

it('resolves the openrouter driver', function (): void {
    expect(IntentQL::provider('openrouter')->name())->toBe('openrouter');
});

it('posts to openrouter with the attribution headers', function (): void {
    Http::fake(['*' => Http::response([
        'choices' => [['message' => ['content' => '{"entity":"orders"}'], 'finish_reason' => 'stop']],
        'usage' => ['total_tokens' => 180],
    ])]);

    $response = IntentQL::provider('openrouter')->generate(
        new QueryPrompt('instructions', ['entity' => 'orders'], 'Show orders'),
    );

    expect($response->payload)->toBe(['entity' => 'orders'])
        ->and($response->provider)->toBe('openrouter');

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://openrouter.ai/api/v1/chat/completions'
            && $request->header('Authorization')[0] === 'Bearer sk-or-test'
            && $request->header('HTTP-Referer')[0] === 'https://app.example.test'
            && $request->header('X-Title')[0] === 'Sociair Reports'
            && $request->data()['model'] === 'google/gemini-3.5-flash-lite'
            && $request->data()['temperature'] === 0.0;
    });
});

it('omits attribution headers when they are not configured', function (): void {
    config()->set('intentql.providers.openrouter.site_url', null);
    config()->set('intentql.providers.openrouter.app_name', null);

    Http::fake(['*' => Http::response([
        'choices' => [['message' => ['content' => '{"entity":"orders"}']]],
    ])]);

    IntentQL::provider('openrouter')->generate(
        new QueryPrompt('i', [], 'q'),
    );

    Http::assertSent(fn (Request $request): bool => $request->header('HTTP-Referer') === []
        && $request->header('X-Title') === []);
});

it('reports openrouter rate limiting distinctly', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'rate limit exceeded']], 429)]);

    IntentQL::provider('openrouter')->generate(new QueryPrompt('i', [], 'q'));
})->throws(AiProviderException::class, 'rate limited');

it('never leaks the openrouter key in an error', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'bad key sk-or-test here']], 401)]);

    try {
        IntentQL::provider('openrouter')->generate(new QueryPrompt('i', [], 'q'));
    } catch (AiProviderException $exception) {
        expect($exception->getMessage())->not->toContain('sk-or-test')
            ->and($exception->getMessage())->toContain('[redacted]');

        return;
    }

    $this->fail('Expected an AiProviderException.');
});

it('refuses to call openrouter without a key', function (): void {
    config()->set('intentql.providers.openrouter.api_key', '');
    Http::fake();

    IntentQL::provider('openrouter')->generate(new QueryPrompt('i', [], 'q'));
})->throws(AiProviderException::class, 'missing required configuration [api_key]');
