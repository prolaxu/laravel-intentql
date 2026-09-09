<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Compiler\Contracts;

use Prolaxu\IntentQL\Compiler\CompiledQuery;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\QueryDefinition;

interface QueryCompiler
{
    /**
     * Turn a validated definition into an executable builder. Implementations receive
     * only definitions that have already passed validation and policy checks.
     */
    public function compile(QueryDefinition $definition, EntityMetadata $entity): CompiledQuery;
}
