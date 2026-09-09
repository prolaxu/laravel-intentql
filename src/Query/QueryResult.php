<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use JsonSerializable;
use Prolaxu\IntentQL\AI\DTO\AiResponse;
use Prolaxu\IntentQL\Compiler\CompiledQuery;

final readonly class QueryResult implements Arrayable, JsonSerializable
{
    /**
     * @param  Collection<int, mixed>  $data
     */
    public function __construct(
        public QueryDefinition $definition,
        public Collection $data,
        public ?CompiledQuery $compiled = null,
        public ?AiResponse $response = null,
        public ?string $model = null,
    ) {}

    /**
     * @return Collection<int, mixed>
     */
    public function data(): Collection
    {
        return $this->data;
    }

    public function definition(): QueryDefinition
    {
        return $this->definition;
    }

    /**
     * The model the query ran against. Set when the entity was chosen by routing rather
     * than named by the caller.
     */
    public function model(): ?string
    {
        return $this->model;
    }

    public function compiled(): ?CompiledQuery
    {
        return $this->compiled;
    }

    public function sql(): ?string
    {
        return $this->compiled?->toSql();
    }

    /**
     * @return list<mixed>|null
     */
    public function bindings(): ?array
    {
        return $this->compiled?->bindings();
    }

    public function count(): int
    {
        return $this->data->count();
    }

    public function isEmpty(): bool
    {
        return $this->data->isEmpty();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'data' => $this->data->toArray(),
            'definition' => $this->definition->toArray(),
            'sql' => $this->sql(),
            'bindings' => $this->bindings(),
        ];
    }

    public function withModel(?string $model): self
    {
        return new self($this->definition, $this->data, $this->compiled, $this->response, $model);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
