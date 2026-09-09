<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Prolaxu\IntentQL\Metadata\RelationMetadata;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * Discovers relations conservatively: only public, parameterless methods that *declare*
 * a supported Relation return type are considered, so no arbitrary model method is ever
 * invoked speculatively.
 */
final class RelationInspector
{
    /**
     * Ordered most-specific first: HasOneThrough extends HasManyThrough, so a looser
     * entry placed above it would swallow the narrower type. Polymorphic parents are
     * excluded entirely, since their target table is not knowable up front.
     */
    private const SUPPORTED = [
        MorphOne::class => 'morphOne',
        MorphMany::class => 'morphMany',
        HasOneThrough::class => 'hasOneThrough',
        HasManyThrough::class => 'hasManyThrough',
        BelongsToMany::class => 'belongsToMany',
        BelongsTo::class => 'belongsTo',
        HasOne::class => 'hasOne',
        HasMany::class => 'hasMany',
    ];

    public function __construct(private readonly ModelInspector $models) {}

    /**
     * @param  list<string>|null  $only  Restrict discovery to these relation names.
     * @return array<string, RelationMetadata>
     */
    public function discover(Model|string $model, ?array $only = null): array
    {
        $instance = $this->models->instance($model);
        $candidates = $only ?? $this->candidateNames($instance);

        $relations = [];

        foreach ($candidates as $name) {
            $metadata = $this->inspect($instance, $name);

            if ($metadata !== null) {
                $relations[$name] = $metadata;
            }
        }

        return $relations;
    }

    public function inspect(Model|string $model, string $name): ?RelationMetadata
    {
        $instance = $this->models->instance($model);

        if (! $this->isRelationMethod($instance, $name)) {
            return null;
        }

        try {
            $relation = $instance->{$name}();
        } catch (Throwable) {
            return null;
        }

        if (! $relation instanceof Relation || $relation instanceof MorphTo) {
            return null;
        }

        $type = $this->typeOf($relation);

        if ($type === null) {
            return null;
        }

        $related = $relation->getRelated();

        return new RelationMetadata(
            name: $name,
            type: $type,
            relatedModel: $related::class,
            relatedTable: $related->getTable(),
            returnsMany: $this->returnsMany($relation),
            localKey: $relation instanceof BelongsTo ? $relation->getForeignKeyName() : null,
        );
    }

    /**
     * @return list<string>
     */
    private function candidateNames(Model $instance): array
    {
        $names = [];

        foreach ((new ReflectionClass($instance))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $this->looksLikeRelation($method)) {
                continue;
            }

            $names[] = $method->getName();
        }

        return $names;
    }

    private function isRelationMethod(Model $instance, string $name): bool
    {
        if (! method_exists($instance, $name)) {
            return false;
        }

        return $this->looksLikeRelation(new ReflectionMethod($instance, $name));
    }

    private function looksLikeRelation(ReflectionMethod $method): bool
    {
        if ($method->isStatic() || $method->getNumberOfParameters() > 0 || ! $method->isPublic()) {
            return false;
        }

        if (str_starts_with($method->getDeclaringClass()->getName(), 'Illuminate\\')) {
            return false;
        }

        $returnType = $method->getReturnType();

        if (! $returnType instanceof ReflectionNamedType || $returnType->isBuiltin()) {
            return false;
        }

        $type = $returnType->getName();

        return $type === Relation::class || is_subclass_of($type, Relation::class);
    }

    private function typeOf(Relation $relation): ?string
    {
        foreach (self::SUPPORTED as $class => $type) {
            if ($relation instanceof $class) {
                return $type;
            }
        }

        return null;
    }

    private function returnsMany(Relation $relation): bool
    {
        return ! ($relation instanceof BelongsTo
            || $relation instanceof HasOne
            || $relation instanceof HasOneThrough
            || $relation instanceof MorphOne);
    }
}
