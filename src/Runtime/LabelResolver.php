<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Schema\SchemaRegistry;
use Throwable;

/**
 * Turns foreign keys in a result into something a person can read.
 *
 * Grouping by "pipeline" necessarily groups by crm_pipeline_id, so the rows come back
 * keyed by number. This looks up a display label for those ids in one extra query per
 * column, leaving the original values untouched.
 */
final readonly class LabelResolver
{
    /** Checked in order; the first column the related table actually has wins. */
    private const LABEL_COLUMNS = ['name', 'title', 'label', 'display_name', 'full_name', 'code', 'email', 'subject'];

    public function __construct(
        private SchemaRegistry $registry,
        private int $maxIdsPerColumn = 500,
    ) {}

    /**
     * @param  Collection<int, mixed>  $rows
     * @return array<string, array<string, string>> Column name to id-label map.
     */
    public function resolve(QueryDefinition $definition, EntityMetadata $entity, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $labels = [];

        foreach ($this->foreignKeyColumns($definition, $entity) as $column => $relatedModel) {
            $ids = $this->idsIn($rows, $column);

            if ($ids === []) {
                continue;
            }

            $resolved = $this->labelsFor($relatedModel, $ids);

            if ($resolved !== []) {
                $labels[$column] = $resolved;
            }
        }

        return $labels;
    }

    /**
     * Only columns the query actually returned, and only those backing a belongsTo.
     *
     * @return array<string, class-string<Model>>
     */
    private function foreignKeyColumns(QueryDefinition $definition, EntityMetadata $entity): array
    {
        $returned = [...$definition->select, ...$definition->groupBy];
        $columns = [];

        foreach ($entity->relations as $relation) {
            if ($relation->localKey === null || ! in_array($relation->localKey, $returned, true)) {
                continue;
            }

            $columns[$relation->localKey] = $relation->relatedModel;
        }

        return $columns;
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @return list<int|string>
     */
    private function idsIn(Collection $rows, string $column): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $value = is_array($row) ? ($row[$column] ?? null) : ($row->{$column} ?? null);

            if ($value !== null && $value !== '' && (is_int($value) || is_string($value))) {
                $ids[(string) $value] = $value;
            }
        }

        return array_slice(array_values($ids), 0, $this->maxIdsPerColumn);
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<int|string>  $ids
     * @return array<string, string>
     */
    private function labelsFor(string $model, array $ids): array
    {
        try {
            $related = $this->registry->get($model);
            $key = $related->primaryKey;

            if ($key === null) {
                return [];
            }

            $labelColumn = $this->labelColumn($related);

            if ($labelColumn === null) {
                return [];
            }

            /** @var Model $instance */
            $instance = new $model;

            $rows = $instance->newQuery()
                ->whereIn($key, $ids)
                ->limit(count($ids))
                ->pluck($labelColumn, $key);

            $labels = [];

            foreach ($rows as $id => $label) {
                if ($label !== null && $label !== '') {
                    $labels[(string) $id] = (string) $label;
                }
            }

            return $labels;
        } catch (Throwable) {
            // A label is a nicety; never let it take down a report that already ran.
            return [];
        }
    }

    private function labelColumn(EntityMetadata $related): ?string
    {
        foreach (self::LABEL_COLUMNS as $candidate) {
            $field = $related->field($candidate);

            if ($field !== null && ! $field->hidden) {
                return $candidate;
            }
        }

        return null;
    }
}
