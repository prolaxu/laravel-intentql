<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Validation;

use Prolaxu\IntentQL\Metadata\FieldMetadata;
use Prolaxu\IntentQL\Support\Duration;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Support\Limits;
use Prolaxu\IntentQL\Support\Operator;
use Prolaxu\IntentQL\Support\WrittenDate;

/**
 * Checks that a bound value is plausible for the column it targets. Values are never
 * a SQL-injection vector here (they are always bound), but a mistyped value produces
 * a silently wrong answer, which is its own kind of failure.
 */
final readonly class ValueValidator
{
    public function __construct(private Limits $limits) {}

    /**
     * @return list<string>
     */
    public function validate(FieldMetadata $field, Operator $operator, mixed $value): array
    {
        if (! $operator->requiresValue()) {
            return [];
        }

        if ($operator->expectsList()) {
            return $this->validateList($field, $operator, $value);
        }

        if (is_array($value)) {
            return [sprintf('Operator [%s] on [%s] expects a single value, an array was given.', $operator->value, $field->name)];
        }

        if ($value === null) {
            return [sprintf('Operator [%s] on [%s] requires a value. Use is_null to test for absence.', $operator->value, $field->name)];
        }

        if ($operator->expectsDuration()) {
            return Duration::tryParse($value) !== null ? [] : [sprintf(
                'Operator [%s] on [%s] expects a length of time such as "90 days".',
                $operator->value,
                $field->name,
            )];
        }

        if ($operator->expectsText()) {
            return $this->validateText($field, $value);
        }

        return $this->validateScalar($field, $value);
    }

    /**
     * @return list<string>
     */
    private function validateList(FieldMetadata $field, Operator $operator, mixed $value): array
    {
        if (! is_array($value)) {
            return [sprintf('Operator [%s] on [%s] expects an array of values.', $operator->value, $field->name)];
        }

        if ($operator === Operator::BETWEEN && count($value) !== 2) {
            return [sprintf('Operator [between] on [%s] expects exactly two values.', $field->name)];
        }

        if ($value === []) {
            return [sprintf('Operator [%s] on [%s] was given an empty list.', $operator->value, $field->name)];
        }

        if (count($value) > $this->limits->maxInValues) {
            return [sprintf(
                'Operator [%s] on [%s] was given %d values, more than the configured maximum of %d.',
                $operator->value,
                $field->name,
                count($value),
                $this->limits->maxInValues,
            )];
        }

        $errors = [];

        foreach ($value as $item) {
            $errors = [...$errors, ...$this->validateScalar($field, $item)];
        }

        return array_values(array_unique($errors));
    }

    /**
     * @return list<string>
     */
    private function validateText(FieldMetadata $field, mixed $value): array
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return [sprintf('Text operators on [%s] require a string value.', $field->name)];
        }

        return $this->validateLength($field, (string) $value);
    }

    /**
     * @return list<string>
     */
    private function validateScalar(FieldMetadata $field, mixed $value): array
    {
        if ($value === null) {
            return $field->nullable ? [] : [sprintf('Field [%s] is not nullable, so null is not a valid value.', $field->name)];
        }

        if (! is_scalar($value)) {
            return [sprintf('Field [%s] was given a non-scalar value of type [%s].', $field->name, get_debug_type($value))];
        }

        return match ($field->logicalType) {
            FieldType::INTEGER => $this->expect(
                is_int($value) || (is_numeric($value) && (float) $value === floor((float) $value)),
                $field,
                'an integer',
                $value,
            ),
            FieldType::NUMBER => $this->expect(is_numeric($value) && is_finite((float) $value), $field, 'a number', $value),
            FieldType::BOOLEAN => $this->expect(
                is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true),
                $field,
                'a boolean',
                $value,
            ),
            FieldType::DATE, FieldType::DATETIME => $this->expect(WrittenDate::tryParse($value) !== null, $field, 'a date such as "2026-03-15"', $value),
            FieldType::ENUM => $this->validateEnum($field, $value),
            FieldType::JSON => [sprintf('Field [%s] holds JSON and cannot be compared by value.', $field->name)],
            default => $this->validateLength($field, (string) $value),
        };
    }

    /**
     * @return list<string>
     */
    private function validateEnum(FieldMetadata $field, mixed $value): array
    {
        if ($field->allowedValues === []) {
            return $this->validateLength($field, (string) $value);
        }

        foreach ($field->allowedValues as $allowed) {
            if (strcasecmp($allowed, (string) $value) === 0) {
                return [];
            }
        }

        // The stored value is accepted too, so a plan that already resolved the member
        // is not rejected for being correct.
        foreach ($field->valueMap as $stored) {
            if (strcasecmp((string) $stored, (string) $value) === 0) {
                return [];
            }
        }

        return [sprintf(
            'Field [%s] only accepts one of: %s.',
            $field->name,
            implode(', ', $field->allowedValues),
        )];
    }

    /**
     * @return list<string>
     */
    private function validateLength(FieldMetadata $field, string $value): array
    {
        if (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8')) {
            return [sprintf('The value for [%s] contains characters that cannot be searched for.', $field->name)];
        }

        if (mb_strlen($value) > $this->limits->maxValueLength) {
            return [sprintf(
                'The value for [%s] exceeds the maximum length of %d characters.',
                $field->name,
                $this->limits->maxValueLength,
            )];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function expect(bool $passes, FieldMetadata $field, string $expectation, mixed $value): array
    {
        if ($passes) {
            return [];
        }

        return [sprintf(
            'Field [%s] expects %s, got [%s].',
            $field->name,
            $expectation,
            is_scalar($value) ? mb_substr((string) $value, 0, 40) : get_debug_type($value),
        )];
    }
}
