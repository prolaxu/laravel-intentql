<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Metadata;

final readonly class EntityMetadata
{
    /**
     * @param  array<string, FieldMetadata>  $fields  Keyed by column name.
     * @param  array<string, RelationMetadata>  $relations  Keyed by relation name.
     * @param  list<IndexMetadata>  $indexes
     * @param  list<ForeignKeyMetadata>  $foreignKeys
     * @param  array<string, FieldMetadata>  $relatedFields  Keyed by path, such as customer.country.
     *                                                       Added per query and never cached.
     */
    public function __construct(
        public string $model,
        public string $table,
        public ?string $connection,
        public ?string $primaryKey,
        public array $fields,
        public array $relations = [],
        public array $indexes = [],
        public array $foreignKeys = [],
        public bool $softDeletes = false,
        public array $relatedFields = [],
    ) {}

    public function field(string $name): ?FieldMetadata
    {
        return $this->fields[$name] ?? $this->relatedFields[$name] ?? null;
    }

    public function hasField(string $name): bool
    {
        return isset($this->fields[$name]);
    }

    /**
     * @return list<string>
     */
    public function fieldNames(): array
    {
        return array_keys($this->fields);
    }

    public function relation(string $name): ?RelationMetadata
    {
        return $this->relations[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function relationNames(): array
    {
        return array_keys($this->relations);
    }

    /**
     * @param  array<string, RelationMetadata>  $relations
     */
    public function withRelations(array $relations): self
    {
        return new self(
            $this->model,
            $this->table,
            $this->connection,
            $this->primaryKey,
            $this->fields,
            $relations,
            $this->indexes,
            $this->foreignKeys,
            $this->softDeletes,
        );
    }

    /**
     * @param  array<string, FieldMetadata>  $relatedFields
     */
    public function withRelatedFields(array $relatedFields): self
    {
        return new self(
            $this->model,
            $this->table,
            $this->connection,
            $this->primaryKey,
            $this->fields,
            $this->relations,
            $this->indexes,
            $this->foreignKeys,
            $this->softDeletes,
            $relatedFields,
        );
    }

    /**
     * Narrow the exposed surface. Anything filtered out here is invisible to the planner
     * and rejected by validation, even though it still exists in the database.
     *
     * @param  list<string>|null  $allowFields  Null keeps every field not explicitly denied.
     * @param  list<string>  $denyFields
     * @param  list<string>|null  $allowRelations
     * @param  list<string>  $denyRelations
     */
    public function restrict(
        ?array $allowFields = null,
        array $denyFields = [],
        ?array $allowRelations = null,
        array $denyRelations = [],
        bool $excludeHidden = true,
    ): self {
        $fields = [];

        foreach ($this->fields as $name => $field) {
            if ($allowFields !== null && ! in_array($name, $allowFields, true)) {
                continue;
            }

            if (in_array($name, $denyFields, true)) {
                continue;
            }

            if ($excludeHidden && $field->hidden) {
                continue;
            }

            $fields[$name] = $field;
        }

        $relations = [];

        foreach ($this->relations as $name => $relation) {
            if ($allowRelations !== null && ! in_array($name, $allowRelations, true)) {
                continue;
            }

            if (in_array($name, $denyRelations, true)) {
                continue;
            }

            $relations[$name] = $relation;
        }

        return new self(
            $this->model,
            $this->table,
            $this->connection,
            $this->primaryKey,
            $fields,
            $relations,
            $this->indexes,
            $this->foreignKeys,
            $this->softDeletes,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $fields = [];

        foreach ($data['fields'] ?? [] as $field) {
            $metadata = FieldMetadata::fromArray($field);
            $fields[$metadata->name] = $metadata;
        }

        $relations = [];

        foreach ($data['relations'] ?? [] as $relation) {
            $metadata = RelationMetadata::fromArray($relation);
            $relations[$metadata->name] = $metadata;
        }

        return new self(
            model: (string) $data['model'],
            table: (string) $data['table'],
            connection: isset($data['connection']) ? (string) $data['connection'] : null,
            primaryKey: isset($data['primary_key']) ? (string) $data['primary_key'] : null,
            fields: $fields,
            relations: $relations,
            indexes: array_map(IndexMetadata::fromArray(...), $data['indexes'] ?? []),
            foreignKeys: array_map(ForeignKeyMetadata::fromArray(...), $data['foreign_keys'] ?? []),
            softDeletes: (bool) ($data['soft_deletes'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'model' => $this->model,
            'table' => $this->table,
            'connection' => $this->connection,
            'primary_key' => $this->primaryKey,
            'fields' => array_values(array_map(static fn (FieldMetadata $f): array => $f->toArray(), $this->fields)),
            'relations' => array_values(array_map(static fn (RelationMetadata $r): array => $r->toArray(), $this->relations)),
            'indexes' => array_map(static fn (IndexMetadata $i): array => $i->toArray(), $this->indexes),
            'foreign_keys' => array_map(static fn (ForeignKeyMetadata $f): array => $f->toArray(), $this->foreignKeys),
            'soft_deletes' => $this->softDeletes,
        ];
    }
}
