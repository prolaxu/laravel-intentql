<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

enum AggregateFunction: string
{
    case COUNT = 'count';
    case SUM = 'sum';
    case AVG = 'avg';
    case MIN = 'min';
    case MAX = 'max';
    case PERCENT = 'percent';

    public static function tryFromLoose(mixed $value): ?self
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));

        return self::tryFrom($normalized) ?? match ($normalized) {
            'average', 'mean' => self::AVG,
            'total' => self::SUM,
            'minimum' => self::MIN,
            'maximum' => self::MAX,
            'percentage', 'pct', 'rate' => self::PERCENT,
            'count_distinct' => self::COUNT,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function allowsMissingField(): bool
    {
        return $this === self::COUNT || $this === self::PERCENT;
    }

    public function supports(FieldType $type): bool
    {
        return match ($this) {
            self::COUNT, self::PERCENT => true,
            self::SUM, self::AVG => $type->isNumeric(),
            self::MIN, self::MAX => $type->isNumeric() || $type->isTemporal() || $type->isTextual(),
        };
    }

    public function sql(): string
    {
        return strtoupper($this->value);
    }

    /**
     * The logical type of the value this aggregate produces.
     */
    public function resultType(FieldType $operand): FieldType
    {
        return match ($this) {
            self::COUNT => FieldType::INTEGER,
            self::AVG, self::PERCENT => FieldType::NUMBER,
            self::SUM => $operand === FieldType::INTEGER ? FieldType::INTEGER : FieldType::NUMBER,
            self::MIN, self::MAX => $operand,
        };
    }
}
