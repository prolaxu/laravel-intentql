<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

enum FieldType: string
{
    case STRING = 'string';
    case INTEGER = 'integer';
    case NUMBER = 'number';
    case BOOLEAN = 'boolean';
    case DATE = 'date';
    case DATETIME = 'datetime';
    case JSON = 'json';
    case UUID = 'uuid';
    case ENUM = 'enum';

    public static function fromDatabaseType(string $databaseType): self
    {
        $declared = strtolower(trim($databaseType));

        // MySQL and MariaDB spell BOOL as tinyint(1); a genuinely small integer is
        // declared with any other display width.
        if (str_starts_with($declared, 'tinyint(1)')) {
            return self::BOOLEAN;
        }

        $normalized = strtok($declared, '(') ?: $declared;

        return match ($normalized) {
            'bool', 'boolean', 'bit' => self::BOOLEAN,
            'tinyint', 'smallint', 'mediumint', 'int', 'int2', 'int4', 'int8', 'integer',
            'bigint', 'serial', 'bigserial', 'smallserial', 'year' => self::INTEGER,
            'decimal', 'numeric', 'float', 'double', 'real', 'money',
            'float4', 'float8', 'double precision' => self::NUMBER,
            'date' => self::DATE,
            'datetime', 'datetime2', 'timestamp', 'timestamptz', 'smalldatetime',
            'timestamp with time zone', 'timestamp without time zone' => self::DATETIME,
            'json', 'jsonb' => self::JSON,
            'uuid', 'uniqueidentifier' => self::UUID,
            'enum', 'set' => self::ENUM,
            default => self::STRING,
        };
    }

    public static function fromCast(string $cast): ?self
    {
        $normalized = strtolower(trim(strtok($cast, ':') ?: $cast));

        return match ($normalized) {
            'int', 'integer', 'timestamp' => self::INTEGER,
            'real', 'float', 'double', 'decimal' => self::NUMBER,
            'bool', 'boolean' => self::BOOLEAN,
            'string', 'encrypted' => self::STRING,
            'date', 'immutable_date' => self::DATE,
            'datetime', 'immutable_datetime', 'custom_datetime', 'immutable_custom_datetime' => self::DATETIME,
            'array', 'json', 'object', 'collection', 'encrypted:array', 'encrypted:json' => self::JSON,
            default => null,
        };
    }

    public function isNumeric(): bool
    {
        return $this === self::INTEGER || $this === self::NUMBER;
    }

    public function isTemporal(): bool
    {
        return $this === self::DATE || $this === self::DATETIME;
    }

    public function isTextual(): bool
    {
        return $this === self::STRING || $this === self::UUID || $this === self::ENUM;
    }
}
