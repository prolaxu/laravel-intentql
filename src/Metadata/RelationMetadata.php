<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Metadata;

final readonly class RelationMetadata
{
    public function __construct(
        public string $name,
        public string $type,
        public string $relatedModel,
        public string $relatedTable,
        public bool $returnsMany,
        /** The column on *this* table that carries the relation, for belongsTo. */
        public ?string $localKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: (string) $data['name'],
            type: (string) $data['type'],
            relatedModel: (string) $data['related_model'],
            relatedTable: (string) $data['related_table'],
            returnsMany: (bool) ($data['returns_many'] ?? false),
            localKey: isset($data['local_key']) ? (string) $data['local_key'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'related_model' => $this->relatedModel,
            'related_table' => $this->relatedTable,
            'returns_many' => $this->returnsMany,
            'local_key' => $this->localKey,
        ];
    }
}
