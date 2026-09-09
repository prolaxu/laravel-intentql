<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\Exceptions;

use Prolaxu\IntentQL\AI\DTO\AiError;
use Prolaxu\IntentQL\Exceptions\IntentQLException;

/**
 * Raised when the planner reports, through the agreed error envelope, that the
 * request cannot be represented with the supplied schema.
 */
final class UnsupportedQueryException extends IntentQLException
{
    public function __construct(public readonly AiError $error)
    {
        parent::__construct($error->message);
    }
}
