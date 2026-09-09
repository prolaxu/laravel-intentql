<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

/**
 * Identifier shape gate. Nothing reaching the compiler as a column, alias or relation
 * name may deviate from these patterns, whatever the language model returned.
 */
final class Identifier
{
    private const COLUMN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    private const RELATION_SEGMENT = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    public static function isColumn(mixed $value): bool
    {
        return is_string($value) && preg_match(self::COLUMN, $value) === 1;
    }

    public static function isAlias(mixed $value): bool
    {
        return self::isColumn($value);
    }

    public static function isRelationPath(mixed $value, int $maxDepth): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }

        $segments = explode('.', $value);

        if (count($segments) > $maxDepth) {
            return false;
        }

        foreach ($segments as $segment) {
            if (preg_match(self::RELATION_SEGMENT, $segment) !== 1) {
                return false;
            }
        }

        return true;
    }
}
