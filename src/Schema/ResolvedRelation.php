<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Metadata\RelationMetadata;

final readonly class ResolvedRelation
{
    /**
     * @param  list<RelationMetadata>  $segments
     */
    public function __construct(
        public string $path,
        public array $segments,
        public EntityMetadata $entity,
    ) {}

    public function depth(): int
    {
        return count($this->segments);
    }

    public function returnsMany(): bool
    {
        foreach ($this->segments as $segment) {
            if ($segment->returnsMany) {
                return true;
            }
        }

        return false;
    }

    public function type(): string
    {
        return implode('>', array_map(
            static fn (RelationMetadata $segment): string => $segment->type,
            $this->segments,
        ));
    }
}
