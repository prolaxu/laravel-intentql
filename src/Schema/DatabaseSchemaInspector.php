<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Schema\Builder;
use Prolaxu\IntentQL\Metadata\ForeignKeyMetadata;
use Prolaxu\IntentQL\Metadata\IndexMetadata;
use Prolaxu\IntentQL\Schema\Contracts\SchemaInspector;
use Throwable;

/**
 * Reads the live schema through Laravel's driver-agnostic introspection API.
 */
final readonly class DatabaseSchemaInspector implements SchemaInspector
{
    public function __construct(private ConnectionResolverInterface $connections) {}

    public function columns(string $table, ?string $connection = null): array
    {
        $columns = $this->builder($connection)->getColumns($table);

        return array_map(function (array $column): ColumnDefinition {
            $type = (string) ($column['type'] ?? $column['type_name'] ?? 'string');

            return new ColumnDefinition(
                name: (string) $column['name'],
                type: $type,
                typeName: (string) ($column['type_name'] ?? $type),
                nullable: (bool) ($column['nullable'] ?? true),
                comment: isset($column['comment']) ? (string) $column['comment'] : null,
                allowedValues: $this->parseAllowedValues($type),
            );
        }, $columns);
    }

    public function indexes(string $table, ?string $connection = null): array
    {
        try {
            $indexes = $this->builder($connection)->getIndexes($table);
        } catch (Throwable) {
            return [];
        }

        return array_map(static fn (array $index): IndexMetadata => IndexMetadata::fromArray([
            'name' => $index['name'] ?? null,
            'columns' => $index['columns'] ?? [],
            'unique' => $index['unique'] ?? false,
            'primary' => $index['primary'] ?? false,
        ]), $indexes);
    }

    public function foreignKeys(string $table, ?string $connection = null): array
    {
        try {
            $keys = $this->builder($connection)->getForeignKeys($table);
        } catch (Throwable) {
            return [];
        }

        return array_map(static fn (array $key): ForeignKeyMetadata => ForeignKeyMetadata::fromArray([
            'name' => $key['name'] ?? null,
            'columns' => $key['columns'] ?? [],
            'foreign_table' => $key['foreign_table'] ?? '',
            'foreign_columns' => $key['foreign_columns'] ?? [],
        ]), $keys);
    }

    /**
     * @return list<string>
     */
    private function parseAllowedValues(string $type): array
    {
        if (preg_match('/^(?:enum|set)\((.*)\)$/i', trim($type), $matches) !== 1) {
            return [];
        }

        preg_match_all("/'((?:[^']|'')*)'/", $matches[1], $values);

        return array_map(static fn (string $value): string => str_replace("''", "'", $value), $values[1]);
    }

    private function builder(?string $connection): Builder
    {
        return $this->connections->connection($connection)->getSchemaBuilder();
    }
}
