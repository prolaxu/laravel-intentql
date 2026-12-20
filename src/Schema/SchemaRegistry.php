<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Str;
use Prolaxu\IntentQL\Exceptions\EntityNotInspectableException;
use Prolaxu\IntentQL\Metadata\EntityMetadata;

/**
 * Caches entity metadata so schema introspection does not run on every prompt.
 * Metadata is stored as plain arrays rather than serialized objects, so a package
 * upgrade can never rehydrate a stale object graph.
 */
final class SchemaRegistry
{
    /**
     * Bump whenever the cached metadata shape changes: entries written by an older
     * release rehydrate into the new DTOs with the new fields silently missing, and
     * flush() can only forget models this instance has already resolved.
     */
    private const CACHE_VERSION = 'v2';

    /** @var array<string, EntityMetadata> */
    private array $resolved = [];

    private ?string $generation = null;

    public function __construct(
        private readonly EntityInspector $inspector,
        private readonly CacheFactory $cache,
        private readonly bool $enabled = true,
        private readonly int $ttl = 3600,
        private readonly string $prefix = 'intentql_schema:',
        private readonly ?string $store = null,
    ) {}

    public function get(string $model): EntityMetadata
    {
        if (isset($this->resolved[$model])) {
            return $this->resolved[$model];
        }

        if (! $this->enabled) {
            return $this->resolved[$model] = $this->inspector->inspect($model);
        }

        $cached = $this->cache->store($this->store)->remember(
            $this->key($model),
            $this->ttl,
            fn (): array => $this->inspector->inspect($model)->toArray(),
        );

        $metadata = EntityMetadata::fromArray($cached);

        // An entry cached before the table existed, or by an older release, would hand
        // back an empty schema that silently widens nothing and answers nothing.
        if ($metadata->fields === []) {
            $this->forget($model);

            throw EntityNotInspectableException::noColumns($model, $metadata->table, $metadata->connection);
        }

        return $this->resolved[$model] = $metadata;
    }

    public function forget(string $model): void
    {
        unset($this->resolved[$model]);

        if ($this->enabled) {
            $this->cache->store($this->store)->forget($this->key($model));
        }
    }

    /**
     * Moves every key to a new generation. Deleting entries one by one would miss the
     * models this process never loaded, which is all of them in a deploy script.
     */
    public function flush(): void
    {
        $this->resolved = [];

        if (! $this->enabled) {
            return;
        }

        $this->generation = Str::random(12).':';
        $this->cache->store($this->store)->forever($this->generationKey(), $this->generation);
    }

    private function key(string $model): string
    {
        $this->generation ??= (string) $this->cache->store($this->store)->get($this->generationKey(), '');

        return $this->prefix.self::CACHE_VERSION.':'.$this->generation.str_replace('\\', '.', $model);
    }

    private function generationKey(): string
    {
        return $this->prefix.'generation';
    }
}
