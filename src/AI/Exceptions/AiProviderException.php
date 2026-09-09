<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\Exceptions;

use Prolaxu\IntentQL\Exceptions\IntentQLException;
use Throwable;

class AiProviderException extends IntentQLException
{
    public function __construct(
        string $message,
        public readonly string $provider,
        public readonly ?int $status = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function requestFailed(string $provider, int $status, string $detail): self
    {
        return new self("The [{$provider}] provider returned HTTP {$status}: {$detail}", $provider, $status);
    }

    public static function rateLimited(string $provider, ?string $retryAfter = null): self
    {
        $suffix = $retryAfter === null ? '' : " Retry after {$retryAfter}s.";

        return new self("The [{$provider}] provider rate limited the request (HTTP 429).{$suffix}", $provider, 429);
    }

    public static function unreachable(string $provider, Throwable $previous): self
    {
        return new self("Could not reach the [{$provider}] provider: {$previous->getMessage()}", $provider, null, $previous);
    }

    public static function notConfigured(string $provider, string $key): self
    {
        return new self("The [{$provider}] provider is missing required configuration [{$key}].", $provider);
    }
}
