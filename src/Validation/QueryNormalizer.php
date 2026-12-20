<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Metadata\FieldMetadata;
use Prolaxu\IntentQL\Query\Filter;
use Prolaxu\IntentQL\Query\FilterGroup;
use Prolaxu\IntentQL\Query\FilterNode;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\RelationFilter;
use Prolaxu\IntentQL\Schema\RelationResolver;
use Prolaxu\IntentQL\Support\FieldType;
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
        $ceiling = min($this->limits->maxResults, $constraints->maxResults ?? $this->limits->maxResults);

        return new QueryDefinition(
            entity: $definition->entity,
            select: $definition->select,
            filters: $definition->filters === null ? null : $this->normalizeGroup($definition->filters, $entity),
            relationFilters: array_map(
                fn (RelationFilter $filter): RelationFilter => $this->normalizeRelationFilter($filter, $entity),
                $definition->relationFilters,
            ),
            groupBy: $definition->groupBy,
            buckets: $definition->buckets,
            aggregates: $definition->aggregates,
            having: $definition->having,
            sort: $definition->sort,
            limit: max(1, min($definition->limit ?? $this->limits->defaultResults, $ceiling)),
            distinct: $definition->distinct,
        );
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
            filters: $this->normalizeGroup($filter->filters, $resolved->entity),
            negated: $filter->negated,
            countOperator: $filter->countOperator,
            count: $filter->count,
        );
    }

    private function normalizeGroup(FilterGroup $group, EntityMetadata $entity): FilterGroup
    {
        return new FilterGroup(
            $group->boolean,
            array_map(
                fn (FilterNode $node): FilterNode => $node instanceof FilterGroup
                    ? $this->normalizeGroup($node, $entity)
                    : $this->normalizeFilter($node, $entity),
                $group->conditions,
            ),
        );
    }

    private function normalizeFilter(FilterNode $node, EntityMetadata $entity): FilterNode
    {
        if (! $node instanceof Filter) {
            return $node;
        }

        $field = $entity->field($node->field);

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

        return new Filter($node->field, $node->operator, $value, $field->logicalType);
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
