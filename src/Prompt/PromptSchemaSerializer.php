<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Prompt;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Metadata\FieldMetadata;
use Prolaxu\IntentQL\Schema\ResolvedRelation;
use Prolaxu\IntentQL\Support\AggregateFunction;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Support\Operator;

/**
 * Renders the narrowed metadata into the smallest description a planner needs.
 * Operators are listed once per type rather than once per field to keep the prompt
 * affordable on wide tables.
 */
final readonly class PromptSchemaSerializer
{
    public function __construct(private int $maxRelationFields = 25) {}

    /**
     * @param  list<ResolvedRelation>  $relations
     * @return array<string, mixed>
     */
    public function serialize(EntityMetadata $entity, array $relations = []): array
    {
        $backing = $this->relationColumns($entity);

        $fields = array_map(
            fn (FieldMetadata $field): array => $this->field($field, $backing),
            array_values($entity->fields),
        );
        $types = $this->typesIn($entity->fields);

        $serializedRelations = [];

        foreach ($relations as $relation) {
            $relationFields = array_slice(array_values($relation->entity->fields), 0, $this->maxRelationFields);

            $serializedRelations[] = [
                'path' => $relation->path,
                'type' => $relation->type(),
                'many' => $relation->returnsMany(),
                ...($relation->isJoinable() ? ['use_as' => $relation->path.'.<field>'] : []),
                'fields' => array_map(fn (FieldMetadata $field): array => $this->field($field), $relationFields),
            ];

            $types = [...$types, ...$this->typesIn($relation->entity->fields)];
        }

        return array_filter([
            'entity' => $entity->table,
            'primary_key' => $entity->primaryKey,
            'fields' => $fields,
            'relations' => $serializedRelations,
            'operators_by_type' => $this->operatorsByType(array_unique($types, SORT_REGULAR)),
            'aggregate_functions' => $this->aggregateFunctions(),
        ], static fn (mixed $value): bool => $value !== []);
    }

    /**
     * @param  array<string, array{relation: string, table: string}>  $backing
     * @return array<string, mixed>
     */
    private function field(FieldMetadata $field, array $backing = []): array
    {
        $reference = $backing[$field->name] ?? null;

        return array_filter([
            'name' => $field->name,
            'type' => $field->logicalType->value,
            'nullable' => $field->nullable,
            'values' => $field->allowedValues,
            // Without this a planner asked to group "by pipeline" cannot tell that
            // crm_pipeline_id is the pipeline, and declines instead of using it.
            'is' => $reference['relation'] ?? null,
            'references' => $reference['table'] ?? null,
            'note' => $field->comment,
        ], static fn (mixed $value): bool => $value !== null && $value !== [] && $value !== false);
    }

    /**
     * Maps each foreign key column to the relation it carries, so the planner can group
     * or filter by a related thing using the column that actually exists.
     *
     * @return array<string, array{relation: string, table: string}>
     */
    private function relationColumns(EntityMetadata $entity): array
    {
        $backing = [];

        foreach ($entity->relations as $relation) {
            if ($relation->localKey !== null && $entity->hasField($relation->localKey)) {
                $backing[$relation->localKey] = [
                    'relation' => $relation->name,
                    'table' => $relation->relatedTable,
                ];
            }
        }

        return $backing;
    }

    /**
     * @param  array<string, FieldMetadata>  $fields
     * @return list<FieldType>
     */
    private function typesIn(array $fields): array
    {
        return array_values(array_map(
            static fn (FieldMetadata $field): FieldType => $field->logicalType,
            $fields,
        ));
    }

    /**
     * @param  array<int, FieldType>  $types
     * @return array<string, list<string>>
     */
    private function operatorsByType(array $types): array
    {
        $map = [];

        foreach ($types as $type) {
            $map[$type->value] = array_map(
                static fn (Operator $operator): string => $operator->value,
                Operator::allowedFor($type),
            );
        }

        ksort($map);

        return $map;
    }

    /**
     * @return array<string, string>
     */
    private function aggregateFunctions(): array
    {
        $map = [];

        foreach (AggregateFunction::cases() as $function) {
            $supported = array_values(array_filter(
                FieldType::cases(),
                static fn (FieldType $type): bool => $function->supports($type),
            ));

            $map[$function->value] = count($supported) === count(FieldType::cases())
                ? 'any field'
                : implode('|', array_map(static fn (FieldType $type): string => $type->value, $supported));
        }

        return $map;
    }
}
