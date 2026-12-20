<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

use Prolaxu\IntentQL\Support\BooleanOperator;

final readonly class FilterGroup implements FilterNode
{
    /**
     * @param  list<FilterNode>  $conditions
     */
    public function __construct(
        public BooleanOperator $boolean,
        public array $conditions,
    ) {}

    /**
     * @param  list<FilterNode>  $conditions
     */
    public static function and(array $conditions): self
    {
        return new self(BooleanOperator::AND, $conditions);
    }

    /**
     * @param  list<FilterNode>  $conditions
     */
    public static function or(array $conditions): self
    {
        return new self(BooleanOperator::OR, $conditions);
    }

    public function isEmpty(): bool
    {
        return $this->conditions === [];
    }

    /**
     * The deepest nesting level below this node, where a group of plain filters is 1.
     */
    public function depth(): int
    {
        $depth = 1;

        foreach ($this->conditions as $condition) {
            if ($condition instanceof self) {
                $depth = max($depth, 1 + $condition->depth());
            }
        }

        return $depth;
    }

    public function count(): int
    {
        $count = 0;

        foreach ($this->conditions as $condition) {
            $count += $condition instanceof self ? $condition->count() : 1;
        }

        return $count;
    }

    /**
     * Every field named in the tree, as often as it is named.
     *
     * @return list<string>
     */
    public function fields(): array
    {
        $fields = [];

        foreach ($this->conditions as $condition) {
            if ($condition instanceof self) {
                $fields = [...$fields, ...$condition->fields()];
            } elseif ($condition instanceof Filter) {
                $fields[] = $condition->field;
            }
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'boolean' => $this->boolean->value,
            'conditions' => array_map(static fn (FilterNode $node): array => $node->toArray(), $this->conditions),
        ];
    }
}
