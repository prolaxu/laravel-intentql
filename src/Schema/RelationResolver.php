<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Metadata\FieldMetadata;
use Prolaxu\IntentQL\Metadata\RelationMetadata;
use Prolaxu\IntentQL\Support\Identifier;
use Prolaxu\IntentQL\Validation\QueryConstraints;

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

    /**
     * Paths made only of belongsTo steps. Each row has at most one match at the far end, so
     * those columns can be joined without multiplying rows and inflating totals.
     *
     * @return list<string>
     */
    public function joinablePaths(EntityMetadata $root, QueryConstraints $constraints): array
    {
        $paths = [];
        $pending = array_map(static fn (RelationMetadata $relation): array => ['', $relation], array_values($root->relations));

        while ($pending !== []) {
            [$prefix, $relation] = array_shift($pending);
            $path = $prefix.$relation->name;

            if ($relation->type !== 'belongsTo' || substr_count($path, '.') >= $this->maxDepth) {
                continue;
            }

            $related = $this->registry->get($relation->relatedModel);

            if ($related->connection !== $root->connection) {
                continue;
            }

            if ($constraints->relationAllowed($path)) {
                $paths[] = $path;
            }

            foreach ($related->relations as $next) {
                $pending[] = [$path.'.', $next];
            }
        }

        return $paths;
    }

    /**
     * @return array<string, FieldMetadata>
     */
    public function relatedFields(EntityMetadata $root, QueryConstraints $constraints): array
    {
        $fields = [];

        foreach ($this->joinablePaths($root, $constraints) as $path) {
            foreach ($this->resolve($root, $path)?->entity->fields ?? [] as $field) {
                $fields[$path.'.'.$field->name] = $field->through($path);
            }
        }

        return $fields;
    }

    public function maxDepth(): int
    {
        return $this->maxDepth;
    }
}
