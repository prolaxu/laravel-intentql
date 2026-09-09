<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Query\Filter;
use Prolaxu\IntentQL\Query\FilterGroup;
use Prolaxu\IntentQL\Query\FilterNode;
use Prolaxu\IntentQL\Support\Limits;

final readonly class FilterValidator
{
    public function __construct(
        private FieldValidator $fields,
        private OperatorValidator $operators,
        private ValueValidator $values,
        private Limits $limits,
    ) {}

    /**
     * @return list<string>
     */
    public function validate(EntityMetadata $entity, FilterGroup $group, string $context): array
    {
        $errors = [];

        if ($group->depth() > $this->limits->maxFilterDepth) {
            $errors[] = sprintf(
                'The filter tree for %s is %d levels deep, exceeding the maximum of %d.',
                $context,
                $group->depth(),
                $this->limits->maxFilterDepth,
            );
        }

        if ($group->count() > $this->limits->maxFilters) {
            $errors[] = sprintf(
                'The filter tree for %s holds %d conditions, exceeding the maximum of %d.',
                $context,
                $group->count(),
                $this->limits->maxFilters,
            );
        }

        return [...$errors, ...$this->walk($entity, $group, $context)];
    }

    /**
     * @return list<string>
     */
    private function walk(EntityMetadata $entity, FilterNode $node, string $context): array
    {
        if ($node instanceof FilterGroup) {
            $errors = [];

            foreach ($node->conditions as $condition) {
                $errors = [...$errors, ...$this->walk($entity, $condition, $context)];
            }

            return $errors;
        }

        if (! $node instanceof Filter) {
            return [sprintf('Unsupported filter node of type [%s] in %s.', get_debug_type($node), $context)];
        }

        [$field, $errors] = $this->fields->resolve($entity, $node->field, $context);

        if ($field === null) {
            return $errors;
        }

        $errors = $this->operators->validate($field, $node->operator);

        if ($errors !== []) {
            return $errors;
        }

        return $this->values->validate($field, $node->operator, $node->value);
    }
}
