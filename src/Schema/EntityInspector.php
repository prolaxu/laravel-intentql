<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Prolaxu\IntentQL\Exceptions\EntityNotInspectableException;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Metadata\FieldMetadata;
use Prolaxu\IntentQL\Metadata\IndexMetadata;
use Prolaxu\IntentQL\Metadata\RelationMetadata;
use Prolaxu\IntentQL\Schema\Contracts\SchemaInspector;
use Prolaxu\IntentQL\Support\FieldType;

/**
 * Merges what the model declares with what the database actually contains into one
 * normalized description of an entity.
 */
final readonly class EntityInspector
{
    public function __construct(
        private ModelInspector $models,
        private RelationInspector $relations,
        private SchemaInspector $schema,
        private bool $discoverRelations = true,
    ) {}

    public function inspect(string $model): EntityMetadata
    {
        $definition = $this->models->inspect($model);

        $indexes = $this->schema->indexes($definition->table, $definition->connection);
        $indexedColumns = $this->indexedColumns($indexes);

        $fields = [];

        foreach ($this->schema->columns($definition->table, $definition->connection) as $column) {
            $cast = $definition->cast($column->name);

            $fields[$column->name] = new FieldMetadata(
                name: $column->name,
                databaseType: $column->type,
                logicalType: $this->logicalType($column, $cast),
                nullable: $column->nullable,
                cast: $cast,
                fillable: $definition->isFillable($column->name),
                hidden: $definition->isHidden($column->name),
                primary: $column->name === $definition->primaryKey,
                indexed: in_array($column->name, $indexedColumns, true),
                comment: $column->comment,
                allowedValues: $column->allowedValues,
            );
        }

        if ($fields === []) {
            throw EntityNotInspectableException::noColumns(
                $definition->model,
                $definition->table,
                $definition->connection,
            );
        }

        return new EntityMetadata(
            model: $definition->model,
            table: $definition->table,
            connection: $definition->connection,
            primaryKey: $definition->primaryKey,
            fields: $fields,
            relations: $this->resolveRelations($definition),
            indexes: $indexes,
            foreignKeys: $this->schema->foreignKeys($definition->table, $definition->connection),
            softDeletes: $definition->softDeletes,
        );
    }

    /**
     * A model-declared cast is a stronger signal than the storage type: an integer column
     * cast to boolean should be filtered as a boolean.
     */
    private function logicalType(ColumnDefinition $column, ?string $cast): FieldType
    {
        if ($column->allowedValues !== []) {
            return FieldType::ENUM;
        }

        if ($cast !== null) {
            $fromCast = FieldType::fromCast($cast);

            if ($fromCast !== null) {
                return $fromCast;
            }

            if (enum_exists($cast)) {
                return FieldType::ENUM;
            }
        }

        return FieldType::fromDatabaseType($column->type);
    }

    /**
     * @return array<string, RelationMetadata>
     */
    private function resolveRelations(ModelDefinition $definition): array
    {
        if ($definition->declaredRelations !== null) {
            $topLevel = array_values(array_unique(array_map(
                static fn (string $path): string => explode('.', $path)[0],
                $definition->declaredRelations,
            )));

            return $this->relations->discover($definition->model, $topLevel);
        }

        return $this->discoverRelations ? $this->relations->discover($definition->model) : [];
    }

    /**
     * @param  list<IndexMetadata>  $indexes
     * @return list<string>
     */
    private function indexedColumns(array $indexes): array
    {
        $columns = [];

        foreach ($indexes as $index) {
            foreach ($index->columns as $column) {
                $columns[] = $column;
            }
        }

        return array_values(array_unique($columns));
    }
}
