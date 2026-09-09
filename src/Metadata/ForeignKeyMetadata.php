<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Metadata;

final readonly class ForeignKeyMetadata
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $foreignColumns
     */
    public function __construct(
        public ?string $name,
        public array $columns,
        public string $foreignTable,
        public array $foreignColumns,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: isset($data['name']) ? (string) $data['name'] : null,
            columns: array_values(array_map(strval(...), $data['columns'] ?? [])),
            foreignTable: (string) ($data['foreign_table'] ?? ''),
            foreignColumns: array_values(array_map(strval(...), $data['foreign_columns'] ?? [])),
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
            'foreign_table' => $this->foreignTable,
            'foreign_columns' => $this->foreignColumns,
        ];
    }
}
