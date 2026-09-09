<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Support\AggregateFunction;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Support\Identifier;
use Prolaxu\IntentQL\Support\Operator;

it('normalizes database types into logical types', function (string $databaseType, FieldType $expected): void {
    expect(FieldType::fromDatabaseType($databaseType))->toBe($expected);
})->with([
    ['varchar(255)', FieldType::STRING],
    ['bigint', FieldType::INTEGER],
    ['tinyint(1)', FieldType::BOOLEAN],
    ['tinyint(1) unsigned', FieldType::BOOLEAN],
    ['tinyint(4)', FieldType::INTEGER],
    ['tinyint', FieldType::INTEGER],
    ['decimal(12,2)', FieldType::NUMBER],
    ['numeric', FieldType::NUMBER],
    ['double precision', FieldType::NUMBER],
    ['boolean', FieldType::BOOLEAN],
    ['date', FieldType::DATE],
    ['timestamp', FieldType::DATETIME],
    ['datetime', FieldType::DATETIME],
    ['jsonb', FieldType::JSON],
    ['uuid', FieldType::UUID],
    ["enum('a','b')", FieldType::ENUM],
    ['some_unknown_type', FieldType::STRING],
]);

it('derives logical types from eloquent casts', function (): void {
    expect(FieldType::fromCast('decimal:2'))->toBe(FieldType::NUMBER)
        ->and(FieldType::fromCast('boolean'))->toBe(FieldType::BOOLEAN)
        ->and(FieldType::fromCast('datetime'))->toBe(FieldType::DATETIME)
        ->and(FieldType::fromCast('collection'))->toBe(FieldType::JSON)
        ->and(FieldType::fromCast('App\\Enums\\Status'))->toBeNull();
});

it('accepts the operator aliases language models emit', function (): void {
    expect(Operator::tryFromLoose('EQ'))->toBe(Operator::EQ)
        ->and(Operator::tryFromLoose('<>'))->toBe(Operator::NEQ)
        ->and(Operator::tryFromLoose('LIKE'))->toBe(Operator::CONTAINS)
        ->and(Operator::tryFromLoose('greater_than'))->toBe(Operator::GT)
        ->and(Operator::tryFromLoose('this_month'))->toBe(Operator::THIS_MONTH);
});

it('rejects operators that are not in the closed set', function (): void {
    expect(Operator::tryFromLoose('regexp'))->toBeNull()
        ->and(Operator::tryFromLoose('; drop table users'))->toBeNull()
        ->and(Operator::tryFromLoose(['=']))->toBeNull()
        ->and(Operator::tryFromLoose(null))->toBeNull();
});

it('maps operators to the field types they may be used with', function (): void {
    expect(Operator::CONTAINS->supports(FieldType::STRING))->toBeTrue()
        ->and(Operator::CONTAINS->supports(FieldType::NUMBER))->toBeFalse()
        ->and(Operator::BETWEEN->supports(FieldType::NUMBER))->toBeTrue()
        ->and(Operator::BETWEEN->supports(FieldType::STRING))->toBeFalse()
        ->and(Operator::THIS_MONTH->supports(FieldType::DATETIME))->toBeTrue()
        ->and(Operator::THIS_MONTH->supports(FieldType::STRING))->toBeFalse()
        ->and(Operator::GT->supports(FieldType::BOOLEAN))->toBeFalse()
        ->and(Operator::IS_NULL->supports(FieldType::JSON))->toBeTrue()
        ->and(Operator::EQ->supports(FieldType::JSON))->toBeFalse();
});

it('knows which operators carry a value', function (): void {
    expect(Operator::IS_NULL->requiresValue())->toBeFalse()
        ->and(Operator::THIS_WEEK->requiresValue())->toBeFalse()
        ->and(Operator::BETWEEN->expectsList())->toBeTrue()
        ->and(Operator::IN->expectsList())->toBeTrue()
        ->and(Operator::EQ->expectsList())->toBeFalse();
});

it('validates aggregate compatibility with field types', function (): void {
    expect(AggregateFunction::SUM->supports(FieldType::NUMBER))->toBeTrue()
        ->and(AggregateFunction::SUM->supports(FieldType::STRING))->toBeFalse()
        ->and(AggregateFunction::AVG->supports(FieldType::DATETIME))->toBeFalse()
        ->and(AggregateFunction::COUNT->supports(FieldType::STRING))->toBeTrue()
        ->and(AggregateFunction::MAX->supports(FieldType::DATETIME))->toBeTrue();
});

it('derives the result type of an aggregate', function (): void {
    expect(AggregateFunction::COUNT->resultType(FieldType::STRING))->toBe(FieldType::INTEGER)
        ->and(AggregateFunction::AVG->resultType(FieldType::INTEGER))->toBe(FieldType::NUMBER)
        ->and(AggregateFunction::MAX->resultType(FieldType::DATETIME))->toBe(FieldType::DATETIME);
});

it('only accepts plain identifiers', function (): void {
    expect(Identifier::isColumn('agent_id'))->toBeTrue()
        ->and(Identifier::isColumn('1=1; DROP TABLE users'))->toBeFalse()
        ->and(Identifier::isColumn('orders.total'))->toBeFalse()
        ->and(Identifier::isColumn('total)'))->toBeFalse()
        ->and(Identifier::isColumn('COUNT(*)'))->toBeFalse()
        ->and(Identifier::isColumn(''))->toBeFalse()
        ->and(Identifier::isColumn(123))->toBeFalse();
});

it('validates relation paths against a depth budget', function (): void {
    expect(Identifier::isRelationPath('customer', 2))->toBeTrue()
        ->and(Identifier::isRelationPath('items.product', 2))->toBeTrue()
        ->and(Identifier::isRelationPath('items.product.category', 2))->toBeFalse()
        ->and(Identifier::isRelationPath('items..product', 2))->toBeFalse()
        ->and(Identifier::isRelationPath('items;drop', 2))->toBeFalse();
});
