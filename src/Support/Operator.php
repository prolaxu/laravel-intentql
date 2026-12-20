<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

enum Operator: string
{
    case EQ = '=';
    case NEQ = '!=';
    case GT = '>';
    case GTE = '>=';
    case LT = '<';
    case LTE = '<=';
    case IN = 'in';
    case NOT_IN = 'not_in';
    case BETWEEN = 'between';
    case CONTAINS = 'contains';
    case STARTS_WITH = 'starts_with';
    case ENDS_WITH = 'ends_with';
    case IS_NULL = 'is_null';
    case IS_NOT_NULL = 'is_not_null';

    case TODAY = 'today';
    case YESTERDAY = 'yesterday';
    case THIS_WEEK = 'this_week';
    case LAST_WEEK = 'last_week';
    case THIS_MONTH = 'this_month';
    case LAST_MONTH = 'last_month';
    case THIS_YEAR = 'this_year';
    case LAST_YEAR = 'last_year';

    case WITHIN_LAST = 'within_last';
    case WITHIN_NEXT = 'within_next';
    case OLDER_THAN = 'older_than';

    /**
     * Accepts the canonical value plus the aliases language models commonly emit.
     */
    public static function tryFromLoose(mixed $value): ?self
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));

        return self::tryFrom($normalized) ?? match ($normalized) {
            'eq', '==', 'equals', 'equal', 'is' => self::EQ,
            'ne', 'neq', '<>', 'not_equals', 'not_equal', 'is_not' => self::NEQ,
            'gt', 'greater_than' => self::GT,
            'gte', '=>', 'greater_than_or_equal' => self::GTE,
            'lt', 'less_than' => self::LT,
            'lte', '=<', 'less_than_or_equal' => self::LTE,
            'not in', 'nin', 'notin' => self::NOT_IN,
            'like', 'ilike', 'includes' => self::CONTAINS,
            'startswith', 'begins_with', 'prefix' => self::STARTS_WITH,
            'endswith', 'suffix' => self::ENDS_WITH,
            'null', 'isnull' => self::IS_NULL,
            'not_null', 'notnull', 'isnotnull' => self::IS_NOT_NULL,
            'in_last', 'last', 'in_the_last', 'within_the_last', 'newer_than' => self::WITHIN_LAST,
            'in_next', 'next', 'in_the_next', 'within_the_next' => self::WITHIN_NEXT,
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

    public function isRelativeDate(): bool
    {
        return in_array($this, self::relativeDateOperators(), true);
    }

    /**
     * @return list<self>
     */
    public static function relativeDateOperators(): array
    {
        return [
            self::TODAY,
            self::YESTERDAY,
            self::THIS_WEEK,
            self::LAST_WEEK,
            self::THIS_MONTH,
            self::LAST_MONTH,
            self::THIS_YEAR,
            self::LAST_YEAR,
        ];
    }

    /**
     * Takes a length of time such as "90 days" as its value.
     */
    public function expectsDuration(): bool
    {
        return in_array($this, [self::WITHIN_LAST, self::WITHIN_NEXT, self::OLDER_THAN], true);
    }

    public function isComparison(): bool
    {
        return in_array($this, [self::EQ, self::NEQ, self::GT, self::GTE, self::LT, self::LTE], true);
    }

    /**
     * "Not more than 5" is "5 or fewer".
     */
    public function opposite(): self
    {
        return match ($this) {
            self::EQ => self::NEQ,
            self::NEQ => self::EQ,
            self::GT => self::LTE,
            self::GTE => self::LT,
            self::LT => self::GTE,
            self::LTE => self::GT,
            default => throw new \LogicException("Operator [{$this->value}] has no opposite."),
        };
    }

    /**
     * Describes what a value is not, which reads differently for one related record than for
     * all of them.
     */
    public function isNegative(): bool
    {
        return in_array($this, [self::NEQ, self::NOT_IN, self::IS_NULL], true);
    }

    public function requiresValue(): bool
    {
        return ! $this->isRelativeDate() && $this !== self::IS_NULL && $this !== self::IS_NOT_NULL;
    }

    public function expectsList(): bool
    {
        return in_array($this, [self::IN, self::NOT_IN, self::BETWEEN], true);
    }

    public function expectsText(): bool
    {
        return in_array($this, [self::CONTAINS, self::STARTS_WITH, self::ENDS_WITH], true);
    }

    /**
     * The SQL comparison symbol for operators that map directly onto one.
     */
    public function symbol(): string
    {
        return match ($this) {
            self::EQ => '=',
            self::NEQ => '!=',
            self::GT => '>',
            self::GTE => '>=',
            self::LT => '<',
            self::LTE => '<=',
            default => throw new \LogicException("Operator [{$this->value}] has no direct SQL symbol."),
        };
    }

    public function supports(FieldType $type): bool
    {
        return in_array($this, self::allowedFor($type), true);
    }

    /**
     * @return list<self>
     */
    public static function allowedFor(FieldType $type): array
    {
        $nullChecks = [self::IS_NULL, self::IS_NOT_NULL];

        return match ($type) {
            FieldType::STRING, FieldType::UUID, FieldType::ENUM => [
                self::EQ, self::NEQ, self::CONTAINS, self::STARTS_WITH, self::ENDS_WITH,
                self::IN, self::NOT_IN, ...$nullChecks,
            ],
            FieldType::INTEGER, FieldType::NUMBER => [
                self::EQ, self::NEQ, self::GT, self::GTE, self::LT, self::LTE,
                self::BETWEEN, self::IN, self::NOT_IN, ...$nullChecks,
            ],
            FieldType::BOOLEAN => [self::EQ, self::NEQ, ...$nullChecks],
            FieldType::DATE, FieldType::DATETIME => [
                self::EQ, self::NEQ, self::GT, self::GTE, self::LT, self::LTE,
                self::BETWEEN, ...$nullChecks, ...self::relativeDateOperators(),
                self::WITHIN_LAST, self::WITHIN_NEXT, self::OLDER_THAN,
            ],
            FieldType::JSON => $nullChecks,
        };
    }
}
