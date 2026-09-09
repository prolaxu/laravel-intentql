<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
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

    public function flush(): void
    {
        $models = array_keys($this->resolved);
        $this->resolved = [];

        if (! $this->enabled) {
            return;
        }

        foreach ($models as $model) {
            $this->cache->store($this->store)->forget($this->key($model));
        }
    }

    private function key(string $model): string
    {
        return $this->prefix.self::CACHE_VERSION.':'.str_replace('\\', '.', $model);
    }
}
