<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

use Prolaxu\IntentQL\AI\DTO\AiError;
use Prolaxu\IntentQL\Query\QueryResult;

/**
 * The outcome of one routed task. A batch can mix successes and failures so one
 * unanswerable question does not discard the rest.
 */
final readonly class RoutedReport
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public string $prompt,
        public ?EntityCandidate $entity = null,
        public ?QueryResult $result = null,
        public ?AiError $error = null,
        public array $reasons = [],
    ) {}

    public function succeeded(): bool
    {
        return $this->result !== null;
    }
}
