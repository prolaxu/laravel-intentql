<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\RelationFilter;
use Prolaxu\IntentQL\Schema\RelationResolver;
use Prolaxu\IntentQL\Support\Limits;

final readonly class RelationValidator
{
    public function __construct(
        private RelationResolver $resolver,
        private FilterValidator $filters,
        private Limits $limits,
    ) {}

    /**
     * @param  list<RelationFilter>  $relationFilters
     * @return list<string>
     */
    public function validate(EntityMetadata $entity, array $relationFilters, QueryConstraints $constraints): array
    {
        if (count($relationFilters) > $this->limits->maxRelationFilters) {
            return [sprintf(
                'The query uses %d relation filters, exceeding the maximum of %d.',
                count($relationFilters),
                $this->limits->maxRelationFilters,
            )];
        }

        $errors = [];

        foreach ($relationFilters as $filter) {
            $errors = [...$errors, ...$this->validateOne($entity, $filter, $constraints)];
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateOne(EntityMetadata $entity, RelationFilter $filter, QueryConstraints $constraints): array
    {
        if (! $constraints->relationAllowed($filter->relation)) {
            return [sprintf('Relation [%s] is not allowed for entity [%s].', $filter->relation, $entity->table)];
        }

        $resolved = $this->resolver->resolve($entity, $filter->relation);

        if ($resolved === null) {
            return [sprintf('Unknown or untraversable relation [%s] on entity [%s].', $filter->relation, $entity->table)];
        }

        if ($resolved->depth() > $this->limits->maxRelationDepth) {
            return [sprintf(
                'Relation [%s] is %d levels deep, exceeding the maximum of %d.',
                $filter->relation,
                $resolved->depth(),
                $this->limits->maxRelationDepth,
            )];
        }

        $errors = [];

        if ($filter->hasCountConstraint() && ! $resolved->returnsMany()) {
            $errors[] = sprintf('Relation [%s] returns a single record, so it cannot be counted.', $filter->relation);
        }

        if ($filter->hasCountConstraint() && $filter->count < 0) {
            $errors[] = sprintf('Relation [%s] has a negative count constraint.', $filter->relation);
        }

        if ($filter->filters !== null && ! $filter->filters->isEmpty()) {
            $errors = [...$errors, ...$this->filters->validate(
                $resolved->entity,
                $filter->filters,
                sprintf('relation [%s]', $filter->relation),
            )];
        }

        return $errors;
    }
}
