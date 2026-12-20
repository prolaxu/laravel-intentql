<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Events;

use Prolaxu\IntentQL\Validation\QueryContext;

/**
 * The model returned a plan that cannot be used. It is asked to correct it if any repair
 * attempts are left.
 */
final readonly class QueryPlanRejected
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public QueryContext $context,
        public string $plan,
        public array $reasons,
    ) {}
}
