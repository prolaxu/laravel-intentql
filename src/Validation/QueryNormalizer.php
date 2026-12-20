<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Illuminate\Support\Str;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Metadata\FieldMetadata;
use Prolaxu\IntentQL\Metadata\RelationMetadata;
use Prolaxu\IntentQL\Query\Aggregate;
use Prolaxu\IntentQL\Query\DateBucket;
use Prolaxu\IntentQL\Query\Filter;
use Prolaxu\IntentQL\Query\FilterGroup;
use Prolaxu\IntentQL\Query\FilterNode;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\RelationFilter;
use Prolaxu\IntentQL\Query\Sort;
use Prolaxu\IntentQL\Schema\RelationResolver;
use Prolaxu\IntentQL\Support\BooleanOperator;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Support\Identifier;
use Prolaxu\IntentQL\Support\Limits;

/**
 * Coerces planner values into the shape the column expects before validation runs:
 * "5000" for an integer column, "Completed" for an enum that stores "completed".
 * Unknown fields are left untouched so the validator still reports them.
 */
final readonly class QueryNormalizer
{
    public function __construct(
        private RelationResolver $resolver,
        private Limits $limits,
    ) {}

    public function normalize(
        QueryDefinition $definition,
        EntityMetadata $entity,
        QueryConstraints $constraints,
    ): QueryDefinition {
        $definition = $this->moveRelatedFilters($definition, $entity);
        $ceiling = min($this->limits->maxResults, $constraints->maxResults ?? $this->limits->maxResults);

        return new QueryDefinition(
            entity: $definition->entity,
            select: $this->selectable($definition, $entity),
            filters: $definition->filters === null ? null : $this->normalizeGroup($definition->filters, $entity),
            relationFilters: array_map(
                fn (RelationFilter $filter): RelationFilter => $this->normalizeRelationFilter($filter, $entity),
                $definition->relationFilters,
            ),
            groupBy: $this->canonicalAll($definition->groupBy, $entity),
            buckets: array_map(
                fn (DateBucket $bucket): DateBucket => new DateBucket(
                    $this->canonical($bucket->field, $entity),
                    $bucket->granularity,
                    $bucket->alias,
                ),
                $definition->buckets,
            ),
            aggregates: array_map(
                fn (Aggregate $aggregate): Aggregate => $this->normalizeAggregate($aggregate, $entity),
                $definition->aggregates,
            ),
            having: $definition->having,
            sort: array_map(
                fn (Sort $sort): Sort => new Sort($this->sortField($sort->field, $definition, $entity), $sort->direction),
                $definition->sort,
            ),
            limit: max(1, min($definition->limit ?? $this->limits->defaultResults, $ceiling)),
            distinct: $definition->distinct,
        );
    }

    /**
     * A planner counting orders often selects the id it counts. On a collapsed row that
     * column means nothing, so it is dropped rather than failing the question.
     *
     * @return list<string>
     */
    private function selectable(QueryDefinition $definition, EntityMetadata $entity): array
    {
        // Aliases the same plan declares are returned already.
        $declared = [...$definition->aggregateAliases(), ...$definition->bucketAliases()];
        $select = array_filter(
            $definition->select,
            static fn (string $field): bool => ! in_array($field, $declared, true) || $entity->hasField($field),
        );

        $counted = array_map(static fn (Aggregate $aggregate): ?string => $aggregate->field, $definition->rowAggregates());

        if ($counted !== []) {
            $meaningless = array_diff(array_filter([$entity->primaryKey, ...$counted]), $definition->groupBy);
            $select = array_diff($select, $meaningless, $declared);
        }

        return $this->canonicalAll(array_values($select), $entity);
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function canonicalAll(array $fields, EntityMetadata $entity): array
    {
        return array_values(array_unique(array_map(
            fn (string $field): string => $this->canonical($field, $entity),
            $fields,
        )));
    }

    /**
     * Accepts the table names planners reach for: orders.total on orders itself, and
     * customers.country where the relation is called customer.
     */
    private function canonical(string $field, EntityMetadata $entity): string
    {
        if (! str_contains($field, '.') || $entity->field($field) !== null) {
            return $field;
        }

        [$prefix, $column] = [Str::beforeLast($field, '.'), Str::afterLast($field, '.')];

        if ($prefix === $entity->table && $entity->hasField($column)) {
            return $column;
        }

        $matches = array_filter(
            $entity->relations,
            static fn (RelationMetadata $relation): bool => $relation->relatedTable === $prefix
                && $entity->field($relation->name.'.'.$column) !== null,
        );

        return count($matches) === 1 ? array_key_first($matches).'.'.$column : $field;
    }

    /**
     * A related column may also be sorted by the name it has in the result.
     */
    private function sortField(string $field, QueryDefinition $definition, EntityMetadata $entity): string
    {
        if (! $entity->hasField($field)) {
            foreach ([...$definition->select, ...$definition->groupBy] as $returned) {
                if (Identifier::outputName($returned) === $field) {
                    return $this->canonical($returned, $entity);
                }
            }
        }

        return $this->canonical($field, $entity);
    }

    /**
     * "tags.name is eco" on a product can only mean a product that has such a tag, so it
     * becomes a relation filter. Two conditions on one relation, or a negative one, could be
     * read more than one way and are left for the validator to report.
     */
    private function moveRelatedFilters(QueryDefinition $definition, EntityMetadata $entity): QueryDefinition
    {
        $filters = $definition->filters;

        if ($filters === null || ($filters->boolean === BooleanOperator::OR && count($filters->conditions) > 1)) {
            return $definition;
        }

        $taken = array_count_values([
            ...array_map(static fn (RelationFilter $filter): string => $filter->relation, $definition->relationFilters),
            ...array_filter(array_map(
                fn (string $field): ?string => $this->manyRelation($field, $entity),
                $filters->fields(),
            )),
        ]);
        $kept = $moved = [];

        foreach ($filters->conditions as $condition) {
            $relation = $condition instanceof Filter ? $this->manyRelation($condition->field, $entity) : null;

            if ($relation === null || $taken[$relation] > 1 || $condition->operator->isNegative()) {
                $kept[] = $condition;

                continue;
            }

            $moved[] = new RelationFilter($relation, FilterGroup::and([
                new Filter(Str::afterLast($condition->field, '.'), $condition->operator, $condition->value, $condition->type),
            ]));
        }

        return $moved === [] ? $definition : new QueryDefinition(
            entity: $definition->entity,
            select: $definition->select,
            filters: $kept === [] ? null : new FilterGroup($filters->boolean, $kept),
            relationFilters: [...$definition->relationFilters, ...$moved],
            groupBy: $definition->groupBy,
            buckets: $definition->buckets,
            aggregates: $definition->aggregates,
            having: $definition->having,
            sort: $definition->sort,
            limit: $definition->limit,
            distinct: $definition->distinct,
        );
    }

    /**
     * The direct relation holding many records that a field such as "reviews.rating" goes
     * through. Planners use its table name as often as its own.
     */
    private function manyRelation(string $field, EntityMetadata $entity): ?string
    {
        if (substr_count($field, '.') !== 1) {
            return null;
        }

        $prefix = Str::before($field, '.');
        $many = array_filter($entity->relations, static fn (RelationMetadata $relation): bool => $relation->returnsMany);

        if (isset($many[$prefix])) {
            return $prefix;
        }

        $matches = array_filter($many, static fn (RelationMetadata $relation): bool => $relation->relatedTable === $prefix);

        return $prefix !== $entity->table && count($matches) === 1 ? array_key_first($matches) : null;
    }

    /**
     * An aggregate whose every field goes through the same relation is an aggregate over it.
     */
    private function aggregatedRelation(Aggregate $aggregate, EntityMetadata $entity): ?string
    {
        $fields = [...array_filter([$aggregate->field]), ...($aggregate->filters?->fields() ?? [])];
        $relations = array_unique(array_map(fn (string $field): ?string => $this->manyRelation($field, $entity), $fields));

        return count($relations) === 1 ? reset($relations) : null;
    }

    private function normalizeAggregate(Aggregate $aggregate, EntityMetadata $entity): Aggregate
    {
        $relation = $aggregate->relation ?? $this->aggregatedRelation($aggregate, $entity);
        $target = $relation === null ? $entity : $this->resolver->resolve($entity, $relation)?->entity;

        if ($target === null) {
            return $aggregate;
        }

        return new Aggregate(
            function: $aggregate->function,
            field: $aggregate->field === null ? null : $this->fieldOn($aggregate->field, $relation, $target),
            alias: $aggregate->alias,
            distinct: $aggregate->distinct,
            relation: $relation,
            filters: $aggregate->filters === null
                ? null
                : $this->normalizeGroup($aggregate->filters, $target, $relation),
        );
    }

    /**
     * Inside a relation the path is already known, so customer.country means country.
     */
    private function fieldOn(string $field, ?string $relation, EntityMetadata $entity): string
    {
        return $relation !== null && str_starts_with($field, $relation.'.')
            ? Str::after($field, $relation.'.')
            : $this->canonical($field, $entity);
    }

    private function normalizeRelationFilter(RelationFilter $filter, EntityMetadata $entity): RelationFilter
    {
        if ($filter->filters === null) {
            return $filter;
        }

        $resolved = $this->resolver->resolve($entity, $filter->relation);

        if ($resolved === null) {
            return $filter;
        }

        return new RelationFilter(
            relation: $filter->relation,
            filters: $this->normalizeGroup($filter->filters, $resolved->entity, $filter->relation),
            negated: $filter->negated,
            countOperator: $filter->countOperator,
            count: $filter->count,
        );
    }

    private function normalizeGroup(FilterGroup $group, EntityMetadata $entity, ?string $relation = null): FilterGroup
    {
        return new FilterGroup(
            $group->boolean,
            array_map(
                fn (FilterNode $node): FilterNode => $node instanceof FilterGroup
                    ? $this->normalizeGroup($node, $entity, $relation)
                    : $this->normalizeFilter($node, $entity, $relation),
                $group->conditions,
            ),
        );
    }

    private function normalizeFilter(FilterNode $node, EntityMetadata $entity, ?string $relation): FilterNode
    {
        if (! $node instanceof Filter) {
            return $node;
        }

        $name = $this->fieldOn($node->field, $relation, $entity);
        $field = $entity->field($name);

        if ($field === null) {
            return $node;
        }

        $value = match (true) {
            ! $node->operator->requiresValue() => $node->value,
            is_array($node->value) => array_map(
                fn (mixed $value): mixed => $this->coerce($field, $value),
                $node->value,
            ),
            default => $this->coerce($field, $node->value),
        };

        return new Filter($name, $node->operator, $value, $field->logicalType);
    }

    private function coerce(FieldMetadata $field, mixed $value): mixed
    {
        if (! is_scalar($value)) {
            return $value;
        }

        return match ($field->logicalType) {
            FieldType::INTEGER => is_numeric($value) && (float) $value === floor((float) $value) ? (int) $value : $value,
            FieldType::NUMBER => is_numeric($value) ? (float) $value : $value,
            FieldType::BOOLEAN => $this->coerceBoolean($value),
            FieldType::ENUM => $this->coerceEnum($field, $value),
            // "In 2025" arrives as a number, which would compare against a raw integer.
            FieldType::DATE, FieldType::DATETIME => is_int($value) && $value >= 1000 && $value <= 9999 ? (string) $value : $value,
            default => $value,
        };
    }

    private function coerceBoolean(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value;
        }

        return match ((string) $value) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => $value,
        };
    }

    /**
     * Resolves a member label to the value the column actually stores, so an int-backed
     * enum is compared as an int rather than as the case name.
     */
    private function coerceEnum(FieldMetadata $field, mixed $value): mixed
    {
        foreach ($field->allowedValues as $allowed) {
            if (strcasecmp($allowed, (string) $value) === 0) {
                return $field->storedValueFor($allowed);
            }
        }

        return $value;
    }
}
