<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Events;

use Prolaxu\IntentQL\AI\DTO\AiResponse;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Validation\QueryContext;

final readonly class QueryPlanned
{
    public function __construct(
        public QueryContext $context,
        public QueryDefinition $definition,
        public AiResponse $response,
    ) {}
}
