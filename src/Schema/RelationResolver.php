<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Support\Identifier;

/**
 * Walks a dotted relation path such as "items.product" into the concrete chain of
 * relations and the metadata of the entity it lands on.
 */
final readonly class RelationResolver
{
    /**
     * @param  list<string>  $globallyDeniedFields
     */
    public function __construct(
        private SchemaRegistry $registry,
        private int $maxDepth = 2,
        private array $globallyDeniedFields = [],
        private bool $excludeHidden = true,
    ) {}

    public function resolve(EntityMetadata $root, string $path): ?ResolvedRelation
    {
        if (! Identifier::isRelationPath($path, $this->maxDepth)) {
            return null;
        }

        $current = $root;
        $segments = [];

        foreach (explode('.', $path) as $name) {
            $relation = $current->relation($name);

            if ($relation === null) {
                return null;
            }

            $segments[] = $relation;
            $current = $this->registry->get($relation->relatedModel);
        }

        return new ResolvedRelation(
            path: $path,
            segments: $segments,
            entity: $current->restrict(
                // A path such as customer.orders leads back to the root table, where the
                // caller's own field rules still hold.
                allowFields: $current->table === $root->table ? $root->fieldNames() : null,
                denyFields: $this->globallyDeniedFields,
                excludeHidden: $this->excludeHidden,
            ),
        );
    }

    public function maxDepth(): int
    {
        return $this->maxDepth;
    }
}
