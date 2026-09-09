<?php

declare(strict_types=1);

use Prolaxu\IntentQL\Exceptions\EntityNotInspectableException;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Schema\Contracts\SchemaInspector;
use Prolaxu\IntentQL\Schema\EntityInspector;
use Prolaxu\IntentQL\Schema\ModelInspector;
use Prolaxu\IntentQL\Schema\RelationInspector;
use Prolaxu\IntentQL\Support\FieldType;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\Models\User;

function inspectOrder(): EntityMetadata
{
    return app(EntityInspector::class)->inspect(Order::class);
}

it('normalizes model and database knowledge into entity metadata', function (): void {
    $metadata = inspectOrder();

    expect($metadata->model)->toBe(Order::class)
        ->and($metadata->table)->toBe('orders')
        ->and($metadata->primaryKey)->toBe('id')
        ->and($metadata->softDeletes)->toBeTrue()
        ->and($metadata->fieldNames())->toContain('status', 'total', 'agent_id', 'created_at');
});

it('lets a model cast override the storage type', function (): void {
    $metadata = inspectOrder();

    expect($metadata->field('total')?->logicalType)->toBe(FieldType::NUMBER)
        ->and($metadata->field('priority')?->logicalType)->toBe(FieldType::BOOLEAN)
        ->and($metadata->field('placed_at')?->logicalType)->toBe(FieldType::DATETIME)
        ->and($metadata->field('status')?->logicalType)->toBe(FieldType::STRING)
        ->and($metadata->field('id')?->logicalType)->toBe(FieldType::INTEGER);
});

it('records nullability, casts, fillability and the primary key', function (): void {
    $metadata = inspectOrder();

    expect($metadata->field('placed_at')?->nullable)->toBeTrue()
        ->and($metadata->field('status')?->nullable)->toBeFalse()
        ->and($metadata->field('total')?->cast)->toBe('decimal:2')
        ->and($metadata->field('total')?->fillable)->toBeTrue()
        ->and($metadata->field('id')?->fillable)->toBeFalse()
        ->and($metadata->field('id')?->primary)->toBeTrue();
});

it('detects indexes and foreign keys', function (): void {
    $metadata = inspectOrder();

    expect($metadata->indexes)->not->toBeEmpty()
        ->and($metadata->field('status')?->indexed)->toBeTrue();

    $foreignTables = array_map(fn ($key) => $key->foreignTable, $metadata->foreignKeys);

    expect($foreignTables)->toContain('customers', 'users');
});

it('marks model-hidden attributes so they can be stripped', function (): void {
    $metadata = app(EntityInspector::class)->inspect(User::class);

    expect($metadata->field('password')?->hidden)->toBeTrue()
        ->and($metadata->field('remember_token')?->hidden)->toBeTrue()
        ->and($metadata->field('email')?->hidden)->toBeFalse();
});

it('discovers relations from declared return types without invoking other methods', function (): void {
    $metadata = inspectOrder();

    expect($metadata->relationNames())->toContain('customer', 'agent', 'items')
        ->and($metadata->relationNames())->not->toContain('explode')
        ->and($metadata->relation('customer')?->type)->toBe('belongsTo')
        ->and($metadata->relation('customer')?->relatedTable)->toBe('customers')
        ->and($metadata->relation('customer')?->returnsMany)->toBeFalse()
        ->and($metadata->relation('items')?->type)->toBe('hasMany')
        ->and($metadata->relation('items')?->returnsMany)->toBeTrue();
});

it('honours an explicit intentqlRelations declaration on the model', function (): void {
    $metadata = app(EntityInspector::class)->inspect(Customer::class);

    expect($metadata->relationNames())->toBe(['orders']);
});

it('round-trips metadata through arrays for caching', function (): void {
    $metadata = inspectOrder();
    $restored = EntityMetadata::fromArray($metadata->toArray());

    expect($restored->toArray())->toBe($metadata->toArray())
        ->and($restored->field('total')?->logicalType)->toBe(FieldType::NUMBER)
        ->and($restored->relation('items')?->relatedTable)->toBe('order_items');
});

it('narrows the exposed surface with allow and deny lists', function (): void {
    $metadata = inspectOrder()->restrict(
        allowFields: ['id', 'status', 'total', 'internal_cost'],
        denyFields: ['internal_cost'],
        allowRelations: ['customer'],
    );

    expect($metadata->fieldNames())->toBe(['id', 'status', 'total'])
        ->and($metadata->relationNames())->toBe(['customer']);
});

it('drops hidden fields when asked', function (): void {
    $metadata = app(EntityInspector::class)->inspect(User::class)->restrict(excludeHidden: true);

    expect($metadata->fieldNames())->not->toContain('password')
        ->and($metadata->fieldNames())->not->toContain('remember_token')
        ->and($metadata->fieldNames())->toContain('email');
});

it('fails loudly when the table reports no columns', function (): void {
    $inspector = new EntityInspector(
        app(ModelInspector::class),
        app(RelationInspector::class),
        new class implements SchemaInspector
        {
            public function columns(string $table, ?string $connection = null): array
            {
                return [];
            }

            public function indexes(string $table, ?string $connection = null): array
            {
                return [];
            }

            public function foreignKeys(string $table, ?string $connection = null): array
            {
                return [];
            }
        },
    );

    $inspector->inspect(Order::class);
})->throws(
    EntityNotInspectableException::class,
    'Table [orders] reported no columns',
);
