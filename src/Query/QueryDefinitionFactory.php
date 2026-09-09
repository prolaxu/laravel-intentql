<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Exceptions\QueryValidationException;
use Prolaxu\IntentQL\Support\AggregateFunction;
use Prolaxu\IntentQL\Support\BooleanOperator;
use Prolaxu\IntentQL\Support\DateGranularity;
use Prolaxu\IntentQL\Support\Identifier;
use Prolaxu\IntentQL\Support\Operator;
use Prolaxu\IntentQL\Support\SortDirection;

/**
 * Turns the planner's raw JSON into the typed IR. This stage only judges shape:
 * whether identifiers look like identifiers and enums resolve. Whether a column
 * actually exists is the validator's job.
 */
final class QueryDefinitionFactory
{
    /**
     * Guards against stack exhaustion from a maliciously deep payload. The
     * business-level nesting limit is enforced separately by the validator.
     */
    private const STRUCTURAL_DEPTH_LIMIT = 20;

    /** @var list<string> */
    private array $errors = [];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function make(array $payload, string $fallbackEntity): QueryDefinition
    {
        $parser = clone $this;
        $parser->errors = [];

        $definition = $parser->parse($payload, $fallbackEntity);

        if ($parser->errors !== []) {
            throw QueryValidationException::withErrors($parser->errors);
        }

        return $definition;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function parse(array $payload, string $fallbackEntity): QueryDefinition
    {
        $entity = $payload['entity'] ?? $payload['table'] ?? $fallbackEntity;

        if (! is_string($entity) || $entity === '') {
            $this->errors[] = 'The "entity" key must be a non-empty string.';
            $entity = $fallbackEntity;
        }

        $aggregates = $this->parseAggregates($this->pick($payload, ['aggregates', 'aggregations']));

        return new QueryDefinition(
            entity: $entity,
            select: $this->parseColumns($this->pick($payload, ['select', 'columns', 'fields']), 'select'),
            filters: $this->parseFilterNode($this->pick($payload, ['filters', 'where', 'conditions']), 0),
            relationFilters: $this->parseRelationFilters($this->pick($payload, ['relations', 'relation_filters'])),
            groupBy: $this->parseColumns($this->pick($payload, ['group_by', 'groupBy']), 'group_by'),
            buckets: $this->parseBuckets($this->pick($payload, ['date_buckets', 'dateBuckets', 'buckets', 'group_by_date'])),
            aggregates: $aggregates,
            having: $this->parseHaving($this->pick($payload, ['having']), $aggregates),
            sort: $this->parseSort($this->pick($payload, ['sort', 'order_by', 'orderBy'])),
            limit: $this->parseLimit($payload['limit'] ?? null),
            distinct: (bool) ($payload['distinct'] ?? false),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     */
    private function pick(array $payload, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null) {
                return $payload[$key];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parseColumns(mixed $value, string $context): array
    {
        if ($value === null) {
            return [];
        }

        if (is_string($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            $this->errors[] = "The \"{$context}\" key must be an array of column names.";

            return [];
        }

        $columns = [];

        foreach ($value as $column) {
            if (! Identifier::isColumn($column)) {
                $this->errors[] = sprintf(
                    'The "%s" key contains an invalid column reference [%s].',
                    $context,
                    $this->printable($column),
                );

                continue;
            }

            $columns[] = $column;
        }

        return array_values(array_unique($columns));
    }

    private function parseFilterNode(mixed $value, int $depth): ?FilterGroup
    {
        if ($value === null) {
            return null;
        }

        if ($depth >= self::STRUCTURAL_DEPTH_LIMIT) {
            $this->errors[] = 'The filter tree is nested beyond the structural depth limit.';

            return null;
        }

        if (! is_array($value)) {
            $this->errors[] = 'The "filters" key must be an object or an array of conditions.';

            return null;
        }

        if (array_key_exists('conditions', $value) || array_key_exists('boolean', $value)) {
            return $this->parseGroup($value, $depth);
        }

        return FilterGroup::and($this->parseConditions($value, $depth));
    }

    /**
     * @param  array<mixed>  $value
     */
    private function parseGroup(array $value, int $depth): ?FilterGroup
    {
        if ($depth >= self::STRUCTURAL_DEPTH_LIMIT) {
            $this->errors[] = 'The filter tree is nested beyond the structural depth limit.';

            return null;
        }

        $boolean = BooleanOperator::tryFromLoose($value['boolean'] ?? 'and');

        if ($boolean === null) {
            $this->errors[] = sprintf('Unsupported boolean connector [%s].', $this->printable($value['boolean'] ?? null));
            $boolean = BooleanOperator::AND;
        }

        $conditions = $value['conditions'] ?? [];

        if (! is_array($conditions)) {
            $this->errors[] = 'The "conditions" key must be an array.';

            return null;
        }

        return new FilterGroup($boolean, $this->parseConditions($conditions, $depth));
    }

    /**
     * @param  array<mixed>  $conditions
     * @return list<FilterNode>
     */
    private function parseConditions(array $conditions, int $depth): array
    {
        $nodes = [];

        foreach ($conditions as $condition) {
            if (! is_array($condition)) {
                $this->errors[] = sprintf('Each filter condition must be an object, got [%s].', $this->printable($condition));

                continue;
            }

            if (array_key_exists('conditions', $condition) || array_key_exists('boolean', $condition)) {
                $group = $this->parseGroup($condition, $depth + 1);

                if ($group !== null) {
                    $nodes[] = $group;
                }

                continue;
            }

            $filter = $this->parseFilter($condition);

            if ($filter !== null) {
                $nodes[] = $filter;
            }
        }

        return $nodes;
    }

    /**
     * @param  array<mixed>  $condition
     */
    private function parseFilter(array $condition): ?Filter
    {
        $field = $condition['field'] ?? $condition['column'] ?? null;

        if (! Identifier::isColumn($field)) {
            $this->errors[] = sprintf('Filter references an invalid field [%s].', $this->printable($field));

            return null;
        }

        $operator = Operator::tryFromLoose($condition['operator'] ?? $condition['op'] ?? '=');

        if ($operator === null) {
            $this->errors[] = sprintf(
                'Filter on [%s] uses an unsupported operator [%s].',
                $field,
                $this->printable($condition['operator'] ?? $condition['op'] ?? null),
            );

            return null;
        }

        $value = $this->normalizeValue($condition['value'] ?? $condition['values'] ?? null);

        return new Filter($field, $operator, $operator->requiresValue() ? $value : null);
    }

    /**
     * @return list<RelationFilter>
     */
    private function parseRelationFilters(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (! is_array($value)) {
            $this->errors[] = 'The "relations" key must be an array.';

            return [];
        }

        $filters = [];

        foreach ($value as $index => $item) {
            if (is_string($item)) {
                $item = ['relation' => $item];
            }

            if (! is_array($item)) {
                $this->errors[] = sprintf('Relation filter #%s must be an object.', (string) $index);

                continue;
            }

            $relation = $item['relation'] ?? $item['name'] ?? null;

            if (! is_string($relation) || $relation === '') {
                $this->errors[] = sprintf('Relation filter #%s is missing a relation name.', (string) $index);

                continue;
            }

            $countOperator = null;
            $count = null;
            $rawCountOperator = $item['count_operator'] ?? $item['countOperator'] ?? null;

            if (array_key_exists('count', $item) && $item['count'] !== null) {
                $countOperator = Operator::tryFromLoose($rawCountOperator ?? '>=');
                $count = is_numeric($item['count']) ? (int) $item['count'] : null;

                if ($countOperator === null || ! $countOperator->isComparison()) {
                    $this->errors[] = sprintf(
                        'Relation [%s] uses an unsupported count operator [%s].',
                        $relation,
                        $this->printable($rawCountOperator),
                    );

                    $countOperator = null;
                }

                if ($count === null) {
                    $this->errors[] = sprintf('Relation [%s] has a non-numeric count constraint.', $relation);
                    $countOperator = null;
                }
            }

            $filters[] = new RelationFilter(
                relation: $relation,
                filters: $this->parseFilterNode($this->pick($item, ['filters', 'where', 'conditions']), 1),
                negated: (bool) ($item['negated'] ?? $item['absent'] ?? false),
                countOperator: $countOperator,
                count: $countOperator === null ? null : $count,
            );
        }

        return $filters;
    }

    /**
     * @return list<DateBucket>
     */
    private function parseBuckets(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (! is_array($value)) {
            $this->errors[] = 'The "date_buckets" key must be an array.';

            return [];
        }

        $buckets = [];

        foreach ($value as $index => $item) {
            if (! is_array($item)) {
                $this->errors[] = sprintf('Date bucket #%s must be an object.', (string) $index);

                continue;
            }

            $field = $item['field'] ?? $item['column'] ?? null;

            if (! Identifier::isColumn($field)) {
                $this->errors[] = sprintf('Date bucket #%s references an invalid field [%s].', (string) $index, $this->printable($field));

                continue;
            }

            $granularity = DateGranularity::tryFromLoose($item['granularity'] ?? $item['unit'] ?? $item['period'] ?? null);

            if ($granularity === null) {
                $this->errors[] = sprintf(
                    'Date bucket on [%s] uses an unsupported granularity [%s]. Allowed: %s.',
                    $field,
                    $this->printable($item['granularity'] ?? $item['unit'] ?? $item['period'] ?? null),
                    implode(', ', DateGranularity::values()),
                );

                continue;
            }

            $alias = $item['as'] ?? $item['alias'] ?? $granularity->value;

            if (! Identifier::isAlias($alias)) {
                $this->errors[] = sprintf('Date bucket #%s uses an invalid alias [%s].', (string) $index, $this->printable($alias));

                continue;
            }

            $buckets[] = new DateBucket($field, $granularity, $alias);
        }

        return $buckets;
    }

    /**
     * @return list<Aggregate>
     */
    private function parseAggregates(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (! is_array($value)) {
            $this->errors[] = 'The "aggregates" key must be an array.';

            return [];
        }

        $aggregates = [];

        foreach ($value as $index => $item) {
            if (! is_array($item)) {
                $this->errors[] = sprintf('Aggregate #%s must be an object.', (string) $index);

                continue;
            }

            $function = AggregateFunction::tryFromLoose($item['function'] ?? $item['fn'] ?? null);

            if ($function === null) {
                $this->errors[] = sprintf(
                    'Aggregate #%s uses an unsupported function [%s].',
                    (string) $index,
                    $this->printable($item['function'] ?? $item['fn'] ?? null),
                );

                continue;
            }

            $field = $item['field'] ?? $item['column'] ?? null;

            if ($field === '*' || $field === null) {
                $field = null;
            } elseif (! Identifier::isColumn($field)) {
                $this->errors[] = sprintf('Aggregate #%s references an invalid field [%s].', (string) $index, $this->printable($field));

                continue;
            }

            $alias = $item['as'] ?? $item['alias'] ?? $this->defaultAlias($function, $field);

            if (! Identifier::isAlias($alias)) {
                $this->errors[] = sprintf('Aggregate #%s uses an invalid alias [%s].', (string) $index, $this->printable($alias));

                continue;
            }

            $aggregates[] = new Aggregate($function, $field, $alias, (bool) ($item['distinct'] ?? false));
        }

        return $aggregates;
    }

    /**
     * @param  list<Aggregate>  $aggregates
     * @return list<Having>
     */
    private function parseHaving(mixed $value, array $aggregates): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (! is_array($value)) {
            $this->errors[] = 'The "having" key must be an array.';

            return [];
        }

        $having = [];

        foreach ($value as $index => $item) {
            if (! is_array($item)) {
                $this->errors[] = sprintf('Having condition #%s must be an object.', (string) $index);

                continue;
            }

            $alias = $item['alias'] ?? $item['as'] ?? null;

            if (! Identifier::isAlias($alias)) {
                $alias = $this->aliasForFunctionAndField($item, $aggregates);
            }

            if ($alias === null) {
                $this->errors[] = sprintf(
                    'Having condition #%s must reference a declared aggregate alias.',
                    (string) $index,
                );

                continue;
            }

            $operator = Operator::tryFromLoose($item['operator'] ?? $item['op'] ?? null);

            if ($operator === null || ! $operator->isComparison()) {
                $this->errors[] = sprintf(
                    'Having condition on [%s] uses an unsupported operator [%s].',
                    $alias,
                    $this->printable($item['operator'] ?? $item['op'] ?? null),
                );

                continue;
            }

            $having[] = new Having($alias, $operator, $this->normalizeValue($item['value'] ?? null));
        }

        return $having;
    }

    /**
     * @param  array<mixed>  $item
     * @param  list<Aggregate>  $aggregates
     */
    private function aliasForFunctionAndField(array $item, array $aggregates): ?string
    {
        $function = AggregateFunction::tryFromLoose($item['function'] ?? $item['fn'] ?? null);

        if ($function === null) {
            return null;
        }

        $field = $item['field'] ?? $item['column'] ?? null;
        $field = ($field === '*' || $field === null) ? null : $field;

        foreach ($aggregates as $aggregate) {
            if ($aggregate->function === $function && $aggregate->field === $field) {
                return $aggregate->alias;
            }
        }

        return null;
    }

    /**
     * @return list<Sort>
     */
    private function parseSort(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (is_string($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            $this->errors[] = 'The "sort" key must be an array.';

            return [];
        }

        $sorts = [];

        foreach ($value as $key => $item) {
            if (is_string($item) && is_string($key)) {
                $item = ['field' => $key, 'direction' => $item];
            } elseif (is_string($item)) {
                $item = ['field' => $item];
            }

            if (! is_array($item)) {
                $this->errors[] = 'Each sort entry must be an object or a column name.';

                continue;
            }

            $field = $item['field'] ?? $item['column'] ?? null;

            if (! Identifier::isColumn($field)) {
                $this->errors[] = sprintf('Sort references an invalid field [%s].', $this->printable($field));

                continue;
            }

            $direction = SortDirection::tryFromLoose($item['direction'] ?? $item['order'] ?? 'asc');

            if ($direction === null) {
                $this->errors[] = sprintf(
                    'Sort on [%s] uses an invalid direction [%s].',
                    $field,
                    $this->printable($item['direction'] ?? $item['order'] ?? null),
                );

                continue;
            }

            $sorts[] = new Sort($field, $direction);
        }

        return $sorts;
    }

    private function parseLimit(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (int) $value != $value) {
            $this->errors[] = sprintf('The "limit" key must be an integer, got [%s].', $this->printable($value));

            return null;
        }

        return (int) $value;
    }

    /**
     * Values stay data. Nested structures are flattened away so nothing shaped like an
     * expression can survive into the compiler.
     */
    private function normalizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $item) {
                if (is_array($item) || is_object($item)) {
                    $this->errors[] = 'Filter values may not contain nested structures.';

                    continue;
                }

                $normalized[] = $item;
            }

            return array_values($normalized);
        }

        if (is_object($value)) {
            $this->errors[] = 'Filter values may not be objects.';

            return null;
        }

        return $value;
    }

    private function defaultAlias(AggregateFunction $function, ?string $field): string
    {
        return $field === null ? $function->value : $function->value.'_'.$field;
    }

    private function printable(mixed $value): string
    {
        if (is_string($value)) {
            return mb_substr($value, 0, 60);
        }

        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
