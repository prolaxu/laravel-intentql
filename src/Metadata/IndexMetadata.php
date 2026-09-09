<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Metadata;

final readonly class IndexMetadata
{
    /**
     * @param  list<string>  $columns
     */
    public function __construct(
        public ?string $name,
        public array $columns,
        public bool $unique = false,
        public bool $primary = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: isset($data['name']) ? (string) $data['name'] : null,
            columns: array_values(array_map(strval(...), $data['columns'] ?? [])),
            unique: (bool) ($data['unique'] ?? false),
            primary: (bool) ($data['primary'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'columns' => $this->columns,
            'unique' => $this->unique,
            'primary' => $this->primary,
        ];
    }
}
