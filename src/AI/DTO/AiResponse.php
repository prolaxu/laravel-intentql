<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\DTO;

final readonly class AiResponse
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $usage
     */
    public function __construct(
        public string $provider,
        public array $payload,
        public ?AiError $error = null,
        public ?string $raw = null,
        public array $usage = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $usage
     */
    public static function fromPayload(string $provider, array $payload, ?string $raw = null, array $usage = []): self
    {
        $error = null;

        if (isset($payload['error']) && is_array($payload['error'])) {
            $error = AiError::fromArray($payload['error']);
        }

        return new self($provider, $payload, $error, $raw, $usage);
    }

    public function failed(): bool
    {
        return $this->error !== null;
    }
}
