<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\Aggregate;

final readonly class AggregateValidator
{
    public function __construct(private FieldValidator $fields) {}

    /**
     * @param  list<Aggregate>  $aggregates
     * @return list<string>
     */
    public function validate(EntityMetadata $entity, array $aggregates): array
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

            if ($aggregate->field === null) {
                if (! $aggregate->function->allowsMissingField()) {
                    $errors[] = sprintf('Aggregate [%s] requires a field.', $aggregate->function->value);
                }

                continue;
            }

            [$field, $fieldErrors] = $this->fields->resolve($entity, $aggregate->field, 'an aggregate');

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
}
