<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Illuminate\Contracts\Auth\Authenticatable;
use Prolaxu\IntentQL\Metadata\EntityMetadata;

final readonly class QueryContext
{
    public function __construct(
        public string $model,
        public EntityMetadata $entity,
        public QueryConstraints $constraints,
        public string $prompt,
        public ?Authenticatable $user = null,
    ) {}
}
