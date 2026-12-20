<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Illuminate\Support\Str;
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
                'Unknown or disallowed field [%s] referenced in %s of entity [%s].%s',
                $field,
                $context,
                $entity->table,
                $this->hint($entity, $field),
            )]];
        }

        return [$metadata, []];
    }

    /**
     * Tells a planner asked to correct itself where a field of a to-many relation belongs.
     */
    private function hint(EntityMetadata $entity, string $field): string
    {
        $relation = $entity->relation(Str::before($field, '.'));

        return str_contains($field, '.') && $relation?->returnsMany === true
            ? sprintf(' Each row has many [%1$s]: filter by them in "relations", or total them with an aggregate that has "relation": "%1$s".', $relation->name)
            : '';
    }
}
