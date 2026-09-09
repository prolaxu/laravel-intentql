<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Metadata\FieldMetadata;

final class FieldValidator
{
    /**
     * @return array{FieldMetadata|null, list<string>}
     */
    public function resolve(EntityMetadata $entity, string $field, string $context): array
    {
        $metadata = $entity->field($field);

        if ($metadata === null) {
            return [null, [sprintf(
                'Unknown or disallowed field [%s] referenced in %s of entity [%s].',
                $field,
                $context,
                $entity->table,
            )]];
        }

        return [$metadata, []];
    }
}
