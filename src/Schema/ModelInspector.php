<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Prolaxu\IntentQL\Exceptions\EntityNotSupportedException;

/**
 * Reads what the Eloquent model itself declares: table, casts, mass-assignment rules,
 * hidden attributes and any explicit AI relation allow-list.
 */
final class ModelInspector
{
    public function inspect(Model|string $model): ModelDefinition
    {
        $instance = $this->instance($model);

        $casts = [];

        foreach ($instance->getCasts() as $column => $cast) {
            $casts[(string) $column] = is_string($cast) ? $cast : get_debug_type($cast);
        }

        return new ModelDefinition(
            model: $instance::class,
            table: $instance->getTable(),
            connection: $instance->getConnectionName(),
            primaryKey: $instance->getKeyName() !== '' ? $instance->getKeyName() : null,
            casts: $casts,
            fillable: array_values($instance->getFillable()),
            guarded: array_values($instance->getGuarded()),
            hidden: array_values($instance->getHidden()),
            softDeletes: in_array(SoftDeletes::class, class_uses_recursive($instance::class), true),
            declaredRelations: $this->declaredRelations($instance),
        );
    }

    public function instance(Model|string $model): Model
    {
        if ($model instanceof Model) {
            return $model;
        }

        if (! is_subclass_of($model, Model::class)) {
            throw EntityNotSupportedException::notAModel($model);
        }

        return new $model;
    }

    /**
     * @return list<string>|null
     */
    private function declaredRelations(Model $instance): ?array
    {
        if (! method_exists($instance, 'intentqlRelations')) {
            return null;
        }

        $declared = $instance->intentqlRelations();

        if (! is_array($declared)) {
            return null;
        }

        return array_values(array_filter(array_map(
            static fn (mixed $relation): string => is_string($relation) ? $relation : '',
            $declared,
        )));
    }
}
