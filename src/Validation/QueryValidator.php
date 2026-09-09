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
use Prolaxu\IntentQL\Support\FieldType;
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
            ...$this->aggregates->validate($entity, $definition->aggregates),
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
        $operand = $aggregate->field === null
            ? FieldType::INTEGER
            : ($entity->field($aggregate->field)?->logicalType ?? FieldType::INTEGER);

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

        $aliases = $definition->aggregateAliases();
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
            if (in_array($sort->field, $definition->groupBy, true)) {
                return [];
            }

            return [sprintf(
                'Sort field [%s] must be a grouped column or a declared aggregate alias.',
                $sort->field,
            )];
        }

        [, $errors] = $this->fields->resolve($entity, $sort->field, 'the sort list');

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
