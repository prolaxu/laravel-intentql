<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Illuminate\Support\Str;
use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Metadata\FieldMetadata;
use Prolaxu\IntentQL\Query\Aggregate;
use Prolaxu\IntentQL\Query\Having;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\Sort;
use Prolaxu\IntentQL\Schema\RelationResolver;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Support\Identifier;
use Prolaxu\IntentQL\Support\Limits;

/**
 * The gate between planner output and the compiler. Every identifier is checked against
 * the narrowed metadata; anything unrecognised is rejected rather than passed through.
 */
final readonly class QueryValidator
{
    public function __construct(
        private FieldValidator $fields,
        private FilterValidator $filters,
        private RelationValidator $relations,
        private AggregateValidator $aggregates,
        private ValueValidator $values,
        private RelationResolver $resolver,
        private Limits $limits,
    ) {}

    public function validate(
        QueryDefinition $definition,
        EntityMetadata $entity,
        QueryConstraints $constraints,
    ): void {
        $errors = [
            ...$this->validateEntity($definition, $entity),
            ...$this->validateSelect($definition, $entity),
            ...$this->validateGroupBy($definition, $entity),
            ...$this->validateBuckets($definition, $entity),
            ...$this->aggregates->validate($entity, $definition->aggregates, $constraints),
            ...$this->validateOutputNames($definition),
            ...$this->validateProjectionConsistency($definition),
            ...$this->validateHaving($definition, $entity),
            ...$this->validateSort($definition, $entity),
            ...$this->validateLimit($definition, $constraints),
        ];

        if ($definition->filters !== null && ! $definition->filters->isEmpty()) {
            $errors = [...$errors, ...$this->filters->validate($entity, $definition->filters, 'the filter tree')];
        }

        $errors = [...$errors, ...$this->relations->validate($entity, $definition->relationFilters, $constraints)];

        if ($errors !== []) {
            throw QueryValidationException::withErrors(array_values(array_unique($errors)));
        }
    }

    /**
     * @return list<string>
     */
    private function validateEntity(QueryDefinition $definition, EntityMetadata $entity): array
    {
        $accepted = [
            $entity->table,
            $entity->model,
            class_basename($entity->model),
            Str::snake(class_basename($entity->model)),
        ];

        foreach ($accepted as $candidate) {
            if (strcasecmp($definition->entity, $candidate) === 0) {
                return [];
            }
        }

        return [sprintf(
            'The planner targeted entity [%s], but only [%s] is available for this query.',
            $definition->entity,
            $entity->table,
        )];
    }

    /**
     * @return list<string>
     */
    private function validateSelect(QueryDefinition $definition, EntityMetadata $entity): array
    {
        if (count($definition->select) > $this->limits->maxSelect) {
            return [sprintf(
                'The query selects %d columns, exceeding the maximum of %d.',
                count($definition->select),
                $this->limits->maxSelect,
            )];
        }

        $errors = [];

        foreach ($definition->select as $column) {
            [, $columnErrors] = $this->fields->resolve($entity, $column, 'the select list');
            $errors = [...$errors, ...$columnErrors];
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateGroupBy(QueryDefinition $definition, EntityMetadata $entity): array
    {
        if (count($definition->groupBy) > $this->limits->maxGroupBy) {
            return [sprintf(
                'The query groups by %d columns, exceeding the maximum of %d.',
                count($definition->groupBy),
                $this->limits->maxGroupBy,
            )];
        }

        $errors = [];

        foreach ($definition->groupBy as $column) {
            [, $columnErrors] = $this->fields->resolve($entity, $column, 'the group by list');
            $errors = [...$errors, ...$columnErrors];
        }

        return $errors;
    }

    /**
     * A bucket collapses a date column to a period, so the column must actually be
     * temporal and the alias must not collide with anything already in the row.
     *
     * @return list<string>
     */
    private function validateBuckets(QueryDefinition $definition, EntityMetadata $entity): array
    {
        if ($definition->buckets === []) {
            return [];
        }

        if (count($definition->buckets) > $this->limits->maxGroupBy) {
            return [sprintf(
                'The query declares %d date buckets, exceeding the maximum of %d.',
                count($definition->buckets),
                $this->limits->maxGroupBy,
            )];
        }

        $errors = [];
        $seen = [];

        foreach ($definition->buckets as $bucket) {
            if (isset($seen[$bucket->alias])) {
                $errors[] = sprintf('Date bucket alias [%s] is declared more than once.', $bucket->alias);

                continue;
            }

            $seen[$bucket->alias] = true;

            if ($entity->hasField($bucket->alias)) {
                $errors[] = sprintf(
                    'Date bucket alias [%s] collides with a real column on [%s]; pick a distinct alias.',
                    $bucket->alias,
                    $entity->table,
                );
            }

            if (in_array($bucket->alias, $definition->aggregateAliases(), true)) {
                $errors[] = sprintf('Date bucket alias [%s] collides with an aggregate alias.', $bucket->alias);
            }

            [$field, $fieldErrors] = $this->fields->resolve($entity, $bucket->field, 'a date bucket');

            if ($field === null) {
                $errors = [...$errors, ...$fieldErrors];

                continue;
            }

            if (! $field->logicalType->isTemporal()) {
                $errors[] = sprintf(
                    'Date bucket on [%s] requires a date or datetime field, but it is [%s].',
                    $field->name,
                    $field->logicalType->value,
                );
            }
        }

        return $errors;
    }

    /**
     * Keeps the projection legal under strict SQL modes: an aggregated query may only
     * select columns it also groups by.
     *
     * @return list<string>
     */
    private function validateProjectionConsistency(QueryDefinition $definition): array
    {
        if (count($definition->aggregates) > $this->limits->maxAggregates) {
            return [sprintf(
                'The query declares %d aggregates, exceeding the maximum of %d.',
                count($definition->aggregates),
                $this->limits->maxAggregates,
            )];
        }

        if (! $definition->isAggregated()) {
            return [];
        }

        $errors = [];

        foreach ($definition->relationAggregates() as $aggregate) {
            if (! $definition->havingReferences($aggregate->alias)) {
                $errors[] = sprintf(
                    'Aggregate [%s] over relation [%s] gives one value per row, so it cannot be combined with grouping. Use it in "having", or drop the grouping.',
                    $aggregate->alias,
                    $aggregate->relation,
                );
            }
        }

        foreach ($definition->select as $column) {
            if (! in_array($column, $definition->groupBy, true)) {
                $errors[] = sprintf(
                    'Column [%s] is selected alongside aggregates but is not grouped by; add it to group_by or drop it.',
                    $column,
                );
            }
        }

        return $errors;
    }

    /**
     * customer.name is returned as customer_name, which must not overwrite another column.
     *
     * @return list<string>
     */
    private function validateOutputNames(QueryDefinition $definition): array
    {
        $columns = $definition->isAggregated() ? $definition->groupBy : $definition->select;
        $names = [
            ...array_map(Identifier::outputName(...), $columns),
            ...$definition->bucketAliases(),
            ...$definition->aggregateAliases(),
        ];

        return array_map(
            static fn (string $name): string => sprintf('More than one value would be returned as [%s].', $name),
            array_keys(array_filter(array_count_values($names), static fn (int $count): bool => $count > 1)),
        );
    }

    /**
     * @return list<string>
     */
    private function validateHaving(QueryDefinition $definition, EntityMetadata $entity): array
    {
        if ($definition->having === []) {
            return [];
        }

        if (count($definition->having) > $this->limits->maxHaving) {
            return [sprintf(
                'The query declares %d having conditions, exceeding the maximum of %d.',
                count($definition->having),
                $this->limits->maxHaving,
            )];
        }

        $errors = [];

        foreach ($definition->having as $having) {
            $aggregate = $definition->aggregateByAlias($having->alias);

            if ($aggregate === null) {
                $errors[] = sprintf(
                    'Having condition references [%s], which is not a declared aggregate alias.',
                    $having->alias,
                );

                continue;
            }

            $errors = [...$errors, ...$this->values->validate(
                $this->syntheticField($having, $aggregate, $entity),
                $having->operator,
                $having->value,
            )];
        }

        return $errors;
    }

    private function syntheticField(Having $having, Aggregate $aggregate, EntityMetadata $entity): FieldMetadata
    {
        $target = $aggregate->relation === null
            ? $entity
            : $this->resolver->resolve($entity, $aggregate->relation)?->entity;

        $operand = $aggregate->field === null
            ? FieldType::INTEGER
            : ($target?->field($aggregate->field)?->logicalType ?? FieldType::INTEGER);

        $resultType = $aggregate->function->resultType($operand);

        return new FieldMetadata(
            name: $having->alias,
            databaseType: $resultType->value,
            logicalType: $resultType,
            nullable: false,
        );
    }

    /**
     * @return list<string>
     */
    private function validateSort(QueryDefinition $definition, EntityMetadata $entity): array
    {
        if (count($definition->sort) > $this->limits->maxSort) {
            return [sprintf(
                'The query sorts by %d columns, exceeding the maximum of %d.',
                count($definition->sort),
                $this->limits->maxSort,
            )];
        }

        $aliases = [...$definition->aggregateAliases(), ...$definition->bucketAliases()];

        // Grouping leaves no single row for a value taken from related records to belong to.
        if ($definition->isAggregated()) {
            $perRow = array_map(static fn (Aggregate $aggregate): string => $aggregate->alias, $definition->relationAggregates());
            $aliases = array_values(array_diff($aliases, $perRow));
        }

        $errors = [];

        foreach ($definition->sort as $sort) {
            $errors = [...$errors, ...$this->validateSortField($definition, $entity, $sort, $aliases)];
        }

        return $errors;
    }

    /**
     * @param  list<string>  $aliases
     * @return list<string>
     */
    private function validateSortField(
        QueryDefinition $definition,
        EntityMetadata $entity,
        Sort $sort,
        array $aliases,
    ): array {
        if (in_array($sort->field, $aliases, true)) {
            return [];
        }

        if ($definition->isAggregated()) {
            if (in_array($sort->field, $definition->groupedNames(), true)) {
                return [];
            }

            return [sprintf(
                'Sort field [%s] must be a grouped column or a declared aggregate alias.',
                $sort->field,
            )];
        }

        [$field, $errors] = $this->fields->resolve($entity, $sort->field, 'the sort list');

        // Duplicates are removed by the returned columns, so nothing else has an order left.
        $returned = $definition->select === [] ? $entity->fieldNames() : $definition->select;

        if ($field !== null && $definition->distinct && ! in_array($sort->field, $returned, true)) {
            return [sprintf('Sort field [%s] must be selected when "distinct" is used.', $sort->field)];
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateLimit(QueryDefinition $definition, QueryConstraints $constraints): array
    {
        if ($definition->limit === null) {
            return [];
        }

        if ($definition->limit < 1) {
            return ['The query limit must be a positive integer.'];
        }

        $ceiling = min($this->limits->maxResults, $constraints->maxResults ?? $this->limits->maxResults);

        if ($definition->limit > $ceiling) {
            return [sprintf('The query limit of %d exceeds the maximum of %d.', $definition->limit, $ceiling)];
        }

        return [];
    }
}
