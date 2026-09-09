<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Exceptions\UnauthorizedQueryException;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Query\RelationFilter;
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
            if (! $context->constraints->fieldAllowed($field)) {
                throw UnauthorizedQueryException::make(sprintf('field [%s] is not permitted.', $field));
            }
        }

        foreach ($query->relationFilters as $filter) {
            $this->authorizeRelation($context, $filter);
        }
    }

    private function authorizeRelation(QueryContext $context, RelationFilter $filter): void
    {
        if (! $context->constraints->relationAllowed($filter->relation)) {
            throw UnauthorizedQueryException::make(sprintf('relation [%s] is not permitted.', $filter->relation));
        }
    }
}
