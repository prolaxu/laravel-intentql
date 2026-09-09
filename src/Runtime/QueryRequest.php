<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Prolaxu\IntentQL\AI\Contracts\LanguageModel;
use Prolaxu\IntentQL\Validation\QueryConstraints;

final readonly class QueryRequest
{
    /**
     * @param  class-string<Model>  $model
     * @param  Closure(Builder):void|null  $scope
     */
    public function __construct(
        public string $model,
        public string $prompt,
        public QueryConstraints $constraints,
        public LanguageModel $planner,
        public ?Authenticatable $user = null,
        public ?Closure $scope = null,
    ) {}
}
