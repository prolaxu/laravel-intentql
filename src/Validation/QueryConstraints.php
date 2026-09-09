<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

/**
 * The per-query allow/deny surface. Applied twice: once to narrow the schema shown to
 * the planner, and again when validating whatever it returns.
 */
final readonly class QueryConstraints
{
    /**
     * @param  list<string>|null  $allowFields  Null means "every field not denied".
     * @param  list<string>  $denyFields
     * @param  list<string>|null  $allowRelations  Null means "every discoverable relation".
     * @param  list<string>  $denyRelations
     */
    public function __construct(
        public ?array $allowFields = null,
        public array $denyFields = [],
        public ?array $allowRelations = null,
        public array $denyRelations = [],
        public ?int $maxResults = null,
    ) {}

    /**
     * @param  list<string>  $fields
     */
    public function allowingFields(array $fields): self
    {
        return new self(
            array_values(array_unique([...$this->allowFields ?? [], ...$fields])),
            $this->denyFields,
            $this->allowRelations,
            $this->denyRelations,
            $this->maxResults,
        );
    }

    /**
     * @param  list<string>  $fields
     */
    public function denyingFields(array $fields): self
    {
        return new self(
            $this->allowFields,
            array_values(array_unique([...$this->denyFields, ...$fields])),
            $this->allowRelations,
            $this->denyRelations,
            $this->maxResults,
        );
    }

    /**
     * @param  list<string>  $relations
     */
    public function allowingRelations(array $relations): self
    {
        return new self(
            $this->allowFields,
            $this->denyFields,
            array_values(array_unique([...$this->allowRelations ?? [], ...$relations])),
            $this->denyRelations,
            $this->maxResults,
        );
    }

    /**
     * @param  list<string>  $relations
     */
    public function denyingRelations(array $relations): self
    {
        return new self(
            $this->allowFields,
            $this->denyFields,
            $this->allowRelations,
            array_values(array_unique([...$this->denyRelations, ...$relations])),
            $this->maxResults,
        );
    }

    public function withMaxResults(?int $maxResults): self
    {
        return new self(
            $this->allowFields,
            $this->denyFields,
            $this->allowRelations,
            $this->denyRelations,
            $maxResults,
        );
    }

    public function fieldAllowed(string $field): bool
    {
        if (in_array($field, $this->denyFields, true)) {
            return false;
        }

        return $this->allowFields === null || in_array($field, $this->allowFields, true);
    }

    /**
     * Relation paths must be allowed by exact match, while a denied path also blocks
     * everything beneath it.
     */
    public function relationAllowed(string $path): bool
    {
        foreach ($this->denyRelations as $denied) {
            if ($path === $denied || str_starts_with($path, $denied.'.')) {
                return false;
            }
        }

        return $this->allowRelations === null || in_array($path, $this->allowRelations, true);
    }

    /**
     * The top-level relation names reachable under these constraints, used to keep the
     * planner's view of the schema in step with what validation will accept.
     *
     * @return list<string>|null
     */
    public function rootRelations(): ?array
    {
        if ($this->allowRelations === null) {
            return null;
        }

        return array_values(array_unique(array_map(
            static fn (string $path): string => explode('.', $path)[0],
            $this->allowRelations,
        )));
    }
}
