<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

use Illuminate\Support\Collection;
use Prolaxu\IntentQL\Compiler\CompiledQuery;

/**
 * Aggregated queries come back as plain rows, since a grouped result is not a model.
 * Everything else is hydrated normally so relations, casts and accessors still work.
 */
final class QueryExecutor
{
    /**
     * @return Collection<int, mixed>
     */
    public function run(CompiledQuery $compiled): Collection
    {
        if ($compiled->definition->isAggregated()) {
            return $compiled->builder()->toBase()->get();
        }

        return $compiled->builder()->get();
    }
}
