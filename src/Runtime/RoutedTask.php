<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

/**
 * One independent question, already mapped to a data source. Planning still happens
 * against that source's schema; this object never carries SQL.
 */
final readonly class RoutedTask
{
    public function __construct(
        public string $prompt,
        public EntityCandidate $entity,
    ) {}
}
