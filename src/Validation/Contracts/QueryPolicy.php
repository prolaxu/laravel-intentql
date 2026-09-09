<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation\Contracts;

use Prolaxu\IntentQL\Exceptions\UnauthorizedQueryException;
use Prolaxu\IntentQL\Query\QueryDefinition;
use Prolaxu\IntentQL\Validation\QueryContext;

interface QueryPolicy
{
    /**
     * @throws UnauthorizedQueryException
     */
    public function authorize(QueryContext $context, QueryDefinition $query): void;
}
