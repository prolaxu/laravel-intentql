<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Prolaxu\IntentQL\Exceptions\UnsafeQueryException;
use Prolaxu\IntentQL\Support\Identifier;

/**
 * Columns reached through belongsTo relations, such as customer.country. Each relation is
 * left joined once, as a subquery built by Eloquent, so its global scopes and soft deletes
 * still apply.
 *
 * Every column inside those subqueries is renamed, so a caller's scope can keep writing
 * where('store_id', 1) without the name becoming ambiguous.
 */
final class RelatedColumns
{
    private const PREFIX = 'iq_';

    /** @var array<string, array<string, true>> Relation path to the columns needed from it. */
    private array $needed = [];

    public function __construct(private readonly Builder $builder) {}

    /**
     * The qualified column for a field, remembering any join it needs.
     */
    public function qualify(string $field): string
    {
        if (! Identifier::isField($field)) {
            throw UnsafeQueryException::make(sprintf('[%s] is not a valid column identifier.', $field));
        }

        $position = strrpos($field, '.');

        if ($position === false) {
            return $this->builder->qualifyColumn($field);
        }

        $path = substr($field, 0, $position);
        $column = substr($field, $position + 1);
        $this->needed[$path][$column] = true;

        return $this->alias($path).'.'.self::PREFIX.$column;
    }

    /**
     * Adds the joins, once every column the query uses is known.
     */
    public function join(): void
    {
        $relations = [];

        foreach (array_keys($this->needed) as $path) {
            $this->collect($path, $relations);
        }

        // Parents before children, since a child joins onto its parent's columns.
        ksort($relations);

        foreach ($relations as $path => $relation) {
            $this->joinRelation($path, $relation);
        }
    }

    /**
     * @param  array<string, BelongsTo>  $relations
     */
    private function collect(string $path, array &$relations): void
    {
        $model = $this->builder->getModel();
        $walked = [];

        foreach (explode('.', $path) as $name) {
            $relation = $this->relation($model, $name);
            $parent = implode('.', $walked);
            $walked[] = $name;
            $current = implode('.', $walked);

            if ($parent !== '') {
                $this->needed[$parent][$relation->getForeignKeyName()] = true;
            }

            $this->needed[$current][$relation->getOwnerKeyName()] = true;
            $relations[$current] = $relation;
            $model = $relation->getRelated();
        }
    }

    private function relation(Model $model, string $name): BelongsTo
    {
        $relation = Relation::noConstraints(static fn (): mixed => $model->{$name}());

        if (! $relation instanceof BelongsTo) {
            throw UnsafeQueryException::make(sprintf('relation [%s] cannot be joined.', $name));
        }

        return $relation;
    }

    private function joinRelation(string $path, BelongsTo $relation): void
    {
        $query = $relation->getQuery();
        $columns = array_map(
            static fn (string $column): string => $query->qualifyColumn($column).' as '.self::PREFIX.$column,
            array_keys($this->needed[$path]),
        );

        $parent = strrpos($path, '.');
        $foreignKey = $parent === false
            ? $this->builder->qualifyColumn($relation->getForeignKeyName())
            : $this->alias(substr($path, 0, $parent)).'.'.self::PREFIX.$relation->getForeignKeyName();

        $this->builder->leftJoinSub(
            $query->withoutEagerLoads()->select($columns),
            $this->alias($path),
            $foreignKey,
            '=',
            $this->alias($path).'.'.self::PREFIX.$relation->getOwnerKeyName(),
        );
    }

    private function alias(string $path): string
    {
        return self::PREFIX.str_replace('.', '__', $path);
    }
}
