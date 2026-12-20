<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Illuminate\Support\Str;
use Prolaxu\IntentQL\Exceptions\UnauthorizedQueryException;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Validation\Contracts\QueryPolicy;

/**
 * Defence in depth. Schema validation already works against narrowed metadata; this
 * re-checks the finished definition against the raw constraints so a mistake in the
 * narrowing step cannot widen access on its own.
 */
final class DefaultQueryPolicy implements QueryPolicy
{
    public function authorize(QueryContext $context, QueryDefinition $query): void
    {
        foreach ($query->referencedFields() as $field) {
            if (! $this->fieldAllowed($context, $field)) {
                throw UnauthorizedQueryException::make(sprintf('field [%s] is not permitted.', $field));
            }
        }

        foreach ($query->relationFilters as $filter) {
            $this->authorizeRelation($context, $filter->relation);
        }

        foreach ($query->relationAggregates() as $aggregate) {
            $this->authorizeRelation($context, (string) $aggregate->relation);
        }
    }

    private function fieldAllowed(QueryContext $context, string $field): bool
    {
        if (! str_contains($field, '.')) {
            return $context->constraints->fieldAllowed($field);
        }

        return $context->constraints->relationAllowed(Str::beforeLast($field, '.'))
            && $context->entity->field($field) !== null;
    }

    private function authorizeRelation(QueryContext $context, string $relation): void
    {
        if (! $context->constraints->relationAllowed($relation)) {
            throw UnauthorizedQueryException::make(sprintf('relation [%s] is not permitted.', $relation));
        }
    }
}
