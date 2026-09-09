<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\AI\DTO\AiError;
use Prolaxu\IntentQL\AI\Exceptions\UnsupportedQueryException;
use Prolaxu\IntentQL\Prompt\EntityCatalogPromptBuilder;

/**
 * Chooses which data source a free-text request is about. The planner returns a name,
 * never a model class, and a name that is not in the catalogue is rejected outright.
 */
final readonly class EntityRouter
{
    public function __construct(private EntityCatalogPromptBuilder $prompts) {}

    /**
     * @param  list<EntityCandidate>  $candidates
     */
    public function route(string $question, array $candidates, LanguageModel $planner): EntityCandidate
    {
        if ($candidates === []) {
            throw new UnsupportedQueryException(new AiError(
                'NO_MATCHING_ENTITY',
                'No data sources are available to answer this request.',
            ));
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $response = $planner->generate($this->prompts->build($candidates, $question));

        if ($response->failed()) {
            throw new UnsupportedQueryException($response->error);
        }

        $chosen = $response->payload['entity'] ?? null;

        if (! is_string($chosen) || $chosen === '') {
            throw new UnsupportedQueryException(new AiError(
                'NO_MATCHING_ENTITY',
                'The router did not name a data source for this request.',
            ));
        }

        foreach ($candidates as $candidate) {
            if ($candidate->matches($chosen)) {
                return $candidate;
            }
        }

        throw new UnsupportedQueryException(new AiError(
            'NO_MATCHING_ENTITY',
            sprintf('No data source named [%s] is available for this request.', mb_substr($chosen, 0, 60)),
        ));
    }
}
