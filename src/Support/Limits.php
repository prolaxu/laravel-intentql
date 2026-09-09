<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

final readonly class Limits
{
    public function __construct(
        public int $maxResults = 1000,
        public int $defaultResults = 100,
        public int $maxSelect = 50,
        public int $maxFilters = 25,
        public int $maxGroupBy = 10,
        public int $maxAggregates = 10,
        public int $maxHaving = 10,
        public int $maxSort = 5,
        public int $maxRelationFilters = 5,
        public int $maxRelationDepth = 2,
        public int $maxFilterDepth = 5,
        public int $maxInValues = 100,
        public int $maxValueLength = 500,
        public int $maxTasks = 8,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $defaults = new self;

        return new self(
            maxResults: (int) ($config['max_results'] ?? $defaults->maxResults),
            defaultResults: (int) ($config['default_results'] ?? $defaults->defaultResults),
            maxSelect: (int) ($config['max_select'] ?? $defaults->maxSelect),
            maxFilters: (int) ($config['max_filters'] ?? $defaults->maxFilters),
            maxGroupBy: (int) ($config['max_group_by'] ?? $defaults->maxGroupBy),
            maxAggregates: (int) ($config['max_aggregates'] ?? $defaults->maxAggregates),
            maxHaving: (int) ($config['max_having'] ?? $defaults->maxHaving),
            maxSort: (int) ($config['max_sort'] ?? $defaults->maxSort),
            maxRelationFilters: (int) ($config['max_relation_filters'] ?? $defaults->maxRelationFilters),
            maxRelationDepth: (int) ($config['max_relation_depth'] ?? $defaults->maxRelationDepth),
            maxFilterDepth: (int) ($config['max_filter_depth'] ?? $defaults->maxFilterDepth),
            maxInValues: (int) ($config['max_in_values'] ?? $defaults->maxInValues),
            maxValueLength: (int) ($config['max_value_length'] ?? $defaults->maxValueLength),
            maxTasks: (int) ($config['max_tasks'] ?? $defaults->maxTasks),
        );
    }

    public function cap(?int $requested): int
    {
        $limit = $requested ?? $this->defaultResults;

        return max(1, min($limit, $this->maxResults));
    }
}
