<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Metadata;

use Prolaxu\IntentQL\Support\FieldType;

final readonly class FieldMetadata
{
    /**
     * @param  list<string>  $allowedValues  The member labels a planner may use.
     * @param  array<string, string|int>  $valueMap  Label to stored value, for a model cast to a
     *                                               backed enum where the two differ. Empty means identity.
     */
    public function __construct(
        public string $name,
        public string $databaseType,
        public FieldType $logicalType,
        public bool $nullable = false,
        public ?string $cast = null,
        public bool $fillable = false,
        public bool $hidden = false,
        public bool $primary = false,
        public bool $indexed = false,
        public ?string $comment = null,
        public array $allowedValues = [],
        public array $valueMap = [],
    ) {}

    /**
     * The same field as seen from another entity, such as country becoming customer.country.
     */
    public function through(string $relationPath): self
    {
        return self::fromArray([...$this->toArray(), 'name' => $relationPath.'.'.$this->name]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: (string) $data['name'],
            databaseType: (string) ($data['database_type'] ?? 'string'),
            logicalType: FieldType::from((string) ($data['logical_type'] ?? FieldType::STRING->value)),
            nullable: (bool) ($data['nullable'] ?? false),
            cast: isset($data['cast']) ? (string) $data['cast'] : null,
            fillable: (bool) ($data['fillable'] ?? false),
            hidden: (bool) ($data['hidden'] ?? false),
            primary: (bool) ($data['primary'] ?? false),
            indexed: (bool) ($data['indexed'] ?? false),
            comment: isset($data['comment']) ? (string) $data['comment'] : null,
            allowedValues: array_values(array_map(strval(...), $data['allowed_values'] ?? [])),
            valueMap: self::normalizeValueMap($data['value_map'] ?? []),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'database_type' => $this->databaseType,
            'logical_type' => $this->logicalType->value,
            'nullable' => $this->nullable,
            'cast' => $this->cast,
            'fillable' => $this->fillable,
            'hidden' => $this->hidden,
            'primary' => $this->primary,
            'indexed' => $this->indexed,
            'comment' => $this->comment,
            'allowed_values' => $this->allowedValues,
            'value_map' => $this->valueMap,
        ];
    }

    /**
     * The stored value a planner-supplied label maps to. Falls back to the label itself,
     * which is what a database-level enum wants.
     */
    public function storedValueFor(string $label): string|int
    {
        return $this->valueMap[$label] ?? $label;
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return array<string, string|int>
     */
    private static function normalizeValueMap(array $map): array
    {
        $normalized = [];

        foreach ($map as $label => $value) {
            if (is_int($value) || is_string($value)) {
                $normalized[(string) $label] = $value;
            }
        }

        return $normalized;
    }
}
