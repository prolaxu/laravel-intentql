<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Runtime;

use Illuminate\Database\Eloquent\Model;
use Prolaxu\IntentQL\Validation\QueryConstraints;

/**
 * One data source a prompt may be routed to, together with the restrictions that apply
 * once it is chosen.
 */
final readonly class EntityCandidate
{
    /**
     * @param  class-string<Model>  $model
     * @param  string  $name  The identifier the planner returns. Must be unique in a catalogue.
     */
    public function __construct(
        public string $model,
        public string $name,
        public ?string $label = null,
        public ?string $description = null,
        public QueryConstraints $constraints = new QueryConstraints,
    ) {}

    public function matches(string $name): bool
    {
        return strcasecmp($this->name, trim($name)) === 0;
    }

    public function displayLabel(): string
    {
        return $this->label ?? $this->name;
    }
}
