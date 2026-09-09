<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * The normalized, immutable intermediate representation of a query. Everything after
 * the planner works on this object; the raw model response is never passed around.
 */
final readonly class QueryDefinition implements Arrayable, JsonSerializable
{
    /**
     * @param  list<string>  $select
     * @param  list<RelationFilter>  $relationFilters
     * @param  list<string>  $groupBy
     * @param  list<DateBucket>  $buckets
     * @param  list<Aggregate>  $aggregates
     * @param  list<Having>  $having
     * @param  list<Sort>  $sort
     */
    public function __construct(
        public string $entity,
        public array $select = [],
        public ?FilterGroup $filters = null,
        public array $relationFilters = [],
        public array $groupBy = [],
        public array $buckets = [],
        public array $aggregates = [],
        public array $having = [],
        public array $sort = [],
        public ?int $limit = null,
        public bool $distinct = false,
    ) {}

    public function isAggregated(): bool
    {
        return $this->aggregates !== [] || $this->groupBy !== [] || $this->buckets !== [];
    }

    /**
     * Columns and bucket aliases a row is grouped by.
     *
     * @return list<string>
     */
    public function groupedNames(): array
    {
        return [...$this->groupBy, ...$this->bucketAliases()];
    }

    /**
     * @return list<string>
     */
    public function bucketAliases(): array
    {
        return array_map(static fn (DateBucket $bucket): string => $bucket->alias, $this->buckets);
    }

    /**
     * @return list<string>
     */
    public function aggregateAliases(): array
    {
        return array_map(static fn (Aggregate $aggregate): string => $aggregate->alias, $this->aggregates);
    }

    public function aggregateByAlias(string $alias): ?Aggregate
    {
        foreach ($this->aggregates as $aggregate) {
            if ($aggregate->alias === $alias) {
                return $aggregate;
            }
        }

        return null;
    }

    /**
     * Every root-entity column the query touches, aggregate aliases excluded.
     *
     * @return list<string>
     */
    public function referencedFields(): array
    {
        $fields = [...$this->select, ...$this->groupBy];

        foreach ($this->buckets as $bucket) {
            $fields[] = $bucket->field;
        }

        foreach ($this->aggregates as $aggregate) {
            if ($aggregate->field !== null) {
                $fields[] = $aggregate->field;
            }
        }

        $aliases = [...$this->aggregateAliases(), ...$this->bucketAliases()];

        foreach ($this->sort as $sort) {
            if (! in_array($sort->field, $aliases, true)) {
                $fields[] = $sort->field;
            }
        }

        if ($this->filters !== null) {
            $fields = [...$fields, ...self::collectFilterFields($this->filters)];
        }

        return array_values(array_unique($fields));
    }

    /**
     * @return list<string>
     */
    private static function collectFilterFields(FilterGroup $group): array
    {
        $fields = [];

        foreach ($group->conditions as $condition) {
            if ($condition instanceof FilterGroup) {
                $fields = [...$fields, ...self::collectFilterFields($condition)];

                continue;
            }

            if ($condition instanceof Filter) {
                $fields[] = $condition->field;
            }
        }

        return $fields;
    }

    public function withLimit(?int $limit): self
    {
        return new self(
            $this->entity,
            $this->select,
            $this->filters,
            $this->relationFilters,
            $this->groupBy,
            $this->buckets,
            $this->aggregates,
            $this->having,
            $this->sort,
            $limit,
            $this->distinct,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'entity' => $this->entity,
            'select' => $this->select,
            'filters' => $this->filters?->toArray(),
            'relations' => array_map(static fn (RelationFilter $r): array => $r->toArray(), $this->relationFilters),
            'group_by' => $this->groupBy,
            'date_buckets' => array_map(static fn (DateBucket $b): array => $b->toArray(), $this->buckets),
            'aggregates' => array_map(static fn (Aggregate $a): array => $a->toArray(), $this->aggregates),
            'having' => array_map(static fn (Having $h): array => $h->toArray(), $this->having),
            'sort' => array_map(static fn (Sort $s): array => $s->toArray(), $this->sort),
            'limit' => $this->limit,
            'distinct' => $this->distinct,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
