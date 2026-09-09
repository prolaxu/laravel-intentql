<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\DTO;

final readonly class AiError
{
    public function __construct(
        public string $code,
        public string $message,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $code = $data['code'] ?? 'UNSUPPORTED_QUERY';
        $message = $data['message'] ?? $data['reason'] ?? 'The request could not be represented with the available schema.';

        return new self(
            code: is_scalar($code) ? (string) $code : 'UNSUPPORTED_QUERY',
            message: is_scalar($message) ? (string) $message : 'The request could not be represented with the available schema.',
        );
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'message' => $this->message];
    }
}
