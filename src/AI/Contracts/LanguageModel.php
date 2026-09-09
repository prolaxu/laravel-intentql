<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\Contracts;

use Prolaxu\IntentQL\AI\DTO\AiResponse;
use Prolaxu\IntentQL\AI\Exceptions\AiProviderException;
use Prolaxu\IntentQL\AI\Exceptions\InvalidAiResponseException;
use Prolaxu\IntentQL\Prompt\QueryPrompt;

interface LanguageModel
{
    /**
     * Turn a prompt into a structured query payload.
     *
     * @throws AiProviderException on transport failure
     * @throws InvalidAiResponseException when the completion is unusable
     */
    public function generate(QueryPrompt $prompt): AiResponse;

    public function name(): string;
}
