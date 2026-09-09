<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Events;

use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Validation\QueryContext;

final readonly class QueryExecuted
{
    public function __construct(
        public QueryContext $context,
        public CompiledQuery $compiled,
        public int $rows,
        public float $durationMs,
    ) {}
}
