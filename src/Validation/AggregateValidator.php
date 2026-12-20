<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\Aggregate;
use Prolaxu\IntentQL\Schema\RelationResolver;
use Prolaxu\IntentQL\Support\AggregateFunction;

final readonly class AggregateValidator
{
    public function __construct(
        private FieldValidator $fields,
        private FilterValidator $filters,
        private RelationResolver $resolver,
    ) {}

    /**
     * @param  list<Aggregate>  $aggregates
     * @return list<string>
     */
    public function validate(EntityMetadata $entity, array $aggregates, QueryConstraints $constraints): array
    {
        $errors = [];
        $seen = [];

        foreach ($aggregates as $aggregate) {
            if (isset($seen[$aggregate->alias])) {
                $errors[] = sprintf('Aggregate alias [%s] is declared more than once.', $aggregate->alias);

                continue;
            }

            $seen[$aggregate->alias] = true;

            if ($entity->hasField($aggregate->alias)) {
                $errors[] = sprintf(
                    'Aggregate alias [%s] collides with a real column on [%s]; pick a distinct alias.',
                    $aggregate->alias,
                    $entity->table,
                );
            }

            [$target, $relationErrors] = $this->target($entity, $aggregate, $constraints);
            $errors = [...$errors, ...$relationErrors, ...$this->validateFilters($target, $aggregate)];

            if ($target === null) {
                continue;
            }

            if ($aggregate->field === null) {
                if (! $aggregate->function->allowsMissingField()) {
                    $errors[] = sprintf('Aggregate [%s] requires a field.', $aggregate->function->value);
                }

                continue;
            }

            [$field, $fieldErrors] = $this->fields->resolve($target, $aggregate->field, 'an aggregate');

            if ($field === null) {
                $errors = [...$errors, ...$fieldErrors];

                continue;
            }

            if (! $aggregate->function->supports($field->logicalType)) {
                $errors[] = sprintf(
                    'Aggregate [%s] cannot be applied to field [%s] of type [%s].',
                    $aggregate->function->value,
                    $field->name,
                    $field->logicalType->value,
                );
            }
        }

        return $errors;
    }

    /**
     * The entity whose columns the aggregate may use.
     *
     * @return array{EntityMetadata|null, list<string>}
     */
    private function target(EntityMetadata $entity, Aggregate $aggregate, QueryConstraints $constraints): array
    {
        if ($aggregate->relation === null) {
            return [$entity, []];
        }

        if (! $constraints->relationAllowed($aggregate->relation)) {
            return [null, [sprintf('Relation [%s] is not allowed for entity [%s].', $aggregate->relation, $entity->table)]];
        }

        $resolved = $this->resolver->resolve($entity, $aggregate->relation);

        if ($resolved === null || $resolved->depth() > 1 || ! $resolved->returnsMany()) {
            return [null, [sprintf(
                'Aggregate [%s] needs a direct relation of [%s] that holds many records, and [%s] is not one.',
                $aggregate->alias,
                $entity->table,
                $aggregate->relation,
            )]];
        }

        if ($aggregate->distinct || $aggregate->function === AggregateFunction::PERCENT) {
            return [null, [sprintf('Aggregate [%s] cannot be distinct or a percentage over a relation.', $aggregate->alias)]];
        }

        return [$resolved->entity, []];
    }

    /**
     * @return list<string>
     */
    private function validateFilters(?EntityMetadata $target, Aggregate $aggregate): array
    {
        if ($aggregate->filters === null) {
            return $aggregate->function === AggregateFunction::PERCENT
                ? [sprintf('Aggregate [%s] is a percentage, so it needs "filters" saying which rows count.', $aggregate->alias)]
                : [];
        }

        return $target === null
            ? []
            : $this->filters->validate($target, $aggregate->filters, sprintf('aggregate [%s]', $aggregate->alias));
    }
}
