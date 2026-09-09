<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Metadata\FieldMetadata;
use Prolaxu\IntentQL\Support\Operator;

final class OperatorValidator
{
    /**
     * @return list<string>
     */
    public function validate(FieldMetadata $field, Operator $operator): array
    {
        if ($operator->supports($field->logicalType)) {
            return [];
        }

        return [sprintf(
            'Operator [%s] cannot be applied to field [%s] of type [%s]. Allowed operators: %s.',
            $operator->value,
            $field->name,
            $field->logicalType->value,
            implode(', ', array_map(
                static fn (Operator $allowed): string => $allowed->value,
                Operator::allowedFor($field->logicalType),
            )),
        )];
    }
}
