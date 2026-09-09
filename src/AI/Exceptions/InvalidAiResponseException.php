<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\Exceptions;

use Prolaxu\IntentQL\Exceptions\IntentQLException;

class InvalidAiResponseException extends IntentQLException
{
    public function __construct(string $message, public readonly ?string $rawResponse = null)
    {
        parent::__construct($message);
    }

    public static function notJson(string $provider, ?string $raw = null): self
    {
        return new self("The [{$provider}] provider did not return parsable JSON.", $raw);
    }

    public static function emptyCompletion(string $provider, ?string $reason = null): self
    {
        $suffix = $reason === null ? '' : " Reason: {$reason}.";

        return new self("The [{$provider}] provider returned an empty completion.{$suffix}");
    }

    public static function malformedPayload(string $detail, ?string $raw = null): self
    {
        return new self("The planner response is malformed: {$detail}", $raw);
    }
}
