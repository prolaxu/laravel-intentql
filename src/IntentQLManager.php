<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Factory as HttpFactory;
use InvalidArgumentException;
use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\AI\Providers\FakeLanguageModel;
use Prolaxu\IntentQL\AI\Providers\GeminiProvider;
use Prolaxu\IntentQL\AI\Providers\OllamaProvider;
use Prolaxu\IntentQL\AI\Providers\OpenAiProvider;
use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\QueryResult;
use Prolaxu\IntentQL\Runtime\EntityCandidate;
use Prolaxu\IntentQL\Runtime\EntityRouter;
use Prolaxu\IntentQL\Runtime\QueryExecutor;
use Prolaxu\IntentQL\Runtime\QueryPipeline;
use Prolaxu\IntentQL\Schema\SchemaRegistry;
use Prolaxu\IntentQL\Validation\QueryConstraints;

final class IntentQLManager
{
    /**
     * OpenRouter speaks the OpenAI chat-completions shape, so it reuses that transport
     * and only differs in base URL and the attribution headers it asks callers to send.
     */
    private const OPENROUTER = 'openrouter';

    /** @var array<string, Closure(array<string, mixed>, Container): LanguageModel> */
    private array $customCreators = [];

    /** @var array<string, LanguageModel> */
    private array $resolved = [];

    private ?LanguageModel $override = null;

    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
        private readonly QueryPipeline $pipeline,
        private readonly SchemaRegistry $schema,
        private readonly EntityRouter $router,
    ) {}

    /**
     * @param  class-string<Model>  $model
     */
    public function for(string $model): PendingQuery
    {
        return new PendingQuery($this, $model, $this->defaultConstraints());
    }

    /**
     * Answer a prompt that does not name its data source: the entity is chosen from the
     * given candidates before planning.
     *
     * @param  list<EntityCandidate|class-string<Model>>  $candidates
     */
    public function across(array $candidates): PendingRoutedQuery
    {
        return new PendingRoutedQuery(
            $this,
            $this->router,
            array_values(array_map($this->toCandidate(...), $candidates)),
        );
    }

    /**
     * @param  EntityCandidate|class-string<Model>  $candidate
     */
    private function toCandidate(EntityCandidate|string $candidate): EntityCandidate
    {
        if ($candidate instanceof EntityCandidate) {
            return $candidate;
        }

        return new EntityCandidate(
            model: $candidate,
            name: $this->schema->get($candidate)->table,
        );
    }

    public function pipeline(): QueryPipeline
    {
        return $this->pipeline;
    }

    /**
     * Run a query that was already compiled. Separating compilation from execution lets a
     * caller show the plan before the rows arrive, or run a builder it has adjusted.
     */
    public function execute(CompiledQuery $compiled, ?string $model = null): QueryResult
    {
        $executor = $this->container->make(QueryExecutor::class);

        return new QueryResult(
            definition: $compiled->definition,
            data: $executor->run($compiled),
            compiled: $compiled,
            model: $model,
        );
    }

    /**
     * @param  class-string<Model>  $model
     */
    public function inspect(string $model): EntityMetadata
    {
        return $this->schema->get($model);
    }

    /**
     * @param  class-string<Model>|null  $model
     */
    public function clearSchemaCache(?string $model = null): void
    {
        $model === null ? $this->schema->flush() : $this->schema->forget($model);
    }

    public function provider(?string $name = null): LanguageModel
    {
        if ($this->override !== null) {
            return $this->override;
        }

        $name ??= (string) $this->config->get('intentql.provider', GeminiProvider::NAME);

        return $this->resolved[$name] ??= $this->build($name);
    }

    /**
     * @param  Closure(array<string, mixed>, Container): LanguageModel  $factory
     */
    public function extend(string $name, Closure $factory): self
    {
        $this->customCreators[$name] = $factory;
        unset($this->resolved[$name]);

        return $this;
    }

    /**
     * Replaces the planner for the rest of the process. Intended for tests.
     *
     * @param  list<array<string, mixed>|\Throwable>  $responses
     */
    public function fake(array $responses = []): FakeLanguageModel
    {
        $fake = new FakeLanguageModel($responses);
        $this->override = $fake;

        return $fake;
    }

    public function swap(LanguageModel $planner): LanguageModel
    {
        return $this->override = $planner;
    }

    public function forgetOverride(): void
    {
        $this->override = null;
    }

    public function defaultConstraints(): QueryConstraints
    {
        $autoDiscover = (bool) $this->config->get('intentql.relations.auto_discover', true);

        return new QueryConstraints(
            allowRelations: $autoDiscover ? null : [],
        );
    }

    private function build(string $name): LanguageModel
    {
        /** @var array<string, mixed> $settings */
        $settings = $this->config->get("intentql.providers.{$name}", []);

        if (isset($this->customCreators[$name])) {
            return ($this->customCreators[$name])($settings, $this->container);
        }

        $driver = (string) ($settings['driver'] ?? $name);

        return match ($driver) {
            GeminiProvider::NAME => $this->gemini($settings),
            OpenAiProvider::NAME => $this->openAi($settings, $name),
            self::OPENROUTER => $this->openRouter($settings, $name),
            OllamaProvider::NAME => $this->ollama($settings),
            default => throw new InvalidArgumentException(
                "No AI query provider named [{$name}] is configured. Register one with IntentQL::extend()."
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function gemini(array $settings): GeminiProvider
    {
        return new GeminiProvider(
            http: $this->container->make(HttpFactory::class),
            apiKey: (string) ($settings['api_key'] ?? ''),
            model: (string) ($settings['model'] ?? 'gemini-3.5-flash-lite'),
            baseUrl: (string) ($settings['base_url'] ?? 'https://generativelanguage.googleapis.com'),
            apiVersion: (string) ($settings['api_version'] ?? 'v1beta'),
            timeout: (int) ($settings['timeout'] ?? 30),
            retries: (int) ($settings['retries'] ?? 2),
            retryDelay: (int) ($settings['retry_delay'] ?? 500),
            temperature: (float) ($settings['temperature'] ?? 0.0),
            maxOutputTokens: (int) ($settings['max_output_tokens'] ?? 2048),
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function openAi(array $settings, string $name): OpenAiProvider
    {
        return new OpenAiProvider(
            http: $this->container->make(HttpFactory::class),
            apiKey: (string) ($settings['api_key'] ?? ''),
            model: (string) ($settings['model'] ?? 'gpt-4o-mini'),
            baseUrl: (string) ($settings['base_url'] ?? 'https://api.openai.com/v1'),
            timeout: (int) ($settings['timeout'] ?? 30),
            retries: (int) ($settings['retries'] ?? 2),
            retryDelay: (int) ($settings['retry_delay'] ?? 500),
            temperature: (float) ($settings['temperature'] ?? 0.0),
            maxOutputTokens: isset($settings['max_output_tokens']) ? (int) $settings['max_output_tokens'] : 2048,
            name: $name,
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function openRouter(array $settings, string $name): OpenAiProvider
    {
        $headers = [];

        if (! empty($settings['site_url'])) {
            $headers['HTTP-Referer'] = (string) $settings['site_url'];
        }

        if (! empty($settings['app_name'])) {
            $headers['X-Title'] = (string) $settings['app_name'];
        }

        return new OpenAiProvider(
            http: $this->container->make(HttpFactory::class),
            apiKey: (string) ($settings['api_key'] ?? ''),
            model: (string) ($settings['model'] ?? 'google/gemini-3.5-flash-lite'),
            baseUrl: (string) ($settings['base_url'] ?? 'https://openrouter.ai/api/v1'),
            timeout: (int) ($settings['timeout'] ?? 60),
            retries: (int) ($settings['retries'] ?? 2),
            retryDelay: (int) ($settings['retry_delay'] ?? 500),
            temperature: (float) ($settings['temperature'] ?? 0.0),
            maxOutputTokens: isset($settings['max_output_tokens']) ? (int) $settings['max_output_tokens'] : 2048,
            name: $name,
            headers: $headers,
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function ollama(array $settings): OllamaProvider
    {
        return new OllamaProvider(
            http: $this->container->make(HttpFactory::class),
            model: (string) ($settings['model'] ?? 'llama3.1'),
            baseUrl: (string) ($settings['base_url'] ?? 'http://localhost:11434'),
            timeout: (int) ($settings['timeout'] ?? 120),
            retries: (int) ($settings['retries'] ?? 1),
            retryDelay: (int) ($settings['retry_delay'] ?? 500),
            temperature: (float) ($settings['temperature'] ?? 0.0),
            apiKey: isset($settings['api_key']) ? (string) $settings['api_key'] : null,
            numCtx: (int) ($settings['num_ctx'] ?? OllamaProvider::CONTEXT_LENGTH),
        );
    }
}
