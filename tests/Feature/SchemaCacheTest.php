<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Support\Facades\Cache;
use Prolaxu\IntentQL\Exceptions\EntityNotInspectableException;
use Prolaxu\IntentQL\Facades\IntentQL;
use Prolaxu\IntentQL\Metadata\EntityMetadata;
use Prolaxu\IntentQL\Schema\ColumnDefinition;
use Prolaxu\IntentQL\Schema\Contracts\SchemaInspector;
use Prolaxu\IntentQL\Schema\EntityInspector;
use Prolaxu\IntentQL\Schema\ModelInspector;
use Prolaxu\IntentQL\Schema\RelationInspector;
use Prolaxu\IntentQL\Schema\SchemaRegistry;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;

final class CountingSchemaInspector implements SchemaInspector
{
    public int $calls = 0;

    public function __construct(private readonly SchemaInspector $inner) {}

    public function columns(string $table, ?string $connection = null): array
    {
        $this->calls++;

        return $this->inner->columns($table, $connection);
    }

    public function indexes(string $table, ?string $connection = null): array
    {
        return $this->inner->indexes($table, $connection);
    }

    public function foreignKeys(string $table, ?string $connection = null): array
    {
        return $this->inner->foreignKeys($table, $connection);
    }
}

function countingRegistry(bool $cacheEnabled): array
{
    $counter = new CountingSchemaInspector(app(SchemaInspector::class));

    $registry = new SchemaRegistry(
        new EntityInspector(
            app(ModelInspector::class),
            app(RelationInspector::class),
            $counter,
        ),
        app(Factory::class),
        $cacheEnabled,
        3600,
        'intentql_test_schema:',
    );

    return [$registry, $counter];
}

it('inspects the schema once and reuses it', function (): void {
    [$registry, $counter] = countingRegistry(true);

    $registry->get(Order::class);
    $registry->get(Order::class);

    expect($counter->calls)->toBe(1);
});

it('survives a fresh registry through the cache store', function (): void {
    [$first] = countingRegistry(true);
    $first->get(Order::class);

    [$second, $counter] = countingRegistry(true);
    $metadata = $second->get(Order::class);

    expect($counter->calls)->toBe(0)
        ->and($metadata)->toBeInstanceOf(EntityMetadata::class)
        ->and($metadata->table)->toBe('orders');
});

it('stores plain arrays rather than serialized objects', function (): void {
    [$registry] = countingRegistry(true);
    $registry->get(Order::class);

    $cached = Cache::get('intentql_test_schema:v2:'.str_replace('\\', '.', Order::class));

    expect($cached)->toBeArray()
        ->and($cached['table'])->toBe('orders');
});

it('re-inspects after the cache is cleared for a model', function (): void {
    [$registry, $counter] = countingRegistry(true);

    $registry->get(Order::class);
    $registry->forget(Order::class);
    $registry->get(Order::class);

    expect($counter->calls)->toBe(2);
});

it('skips the cache entirely when disabled', function (): void {
    [$registry, $counter] = countingRegistry(false);

    $registry->get(Order::class);
    $registry->forget(Order::class);
    $registry->get(Order::class);

    expect($counter->calls)->toBe(2)
        ->and(Cache::has('intentql_test_schema:v2:'.str_replace('\\', '.', Order::class)))->toBeFalse();
});

it('clears the schema cache through the facade', function (): void {
    IntentQL::inspect(Order::class);
    IntentQL::clearSchemaCache(Order::class);
    IntentQL::clearSchemaCache();

    expect(IntentQL::inspect(Order::class)->table)->toBe('orders');
});

it('clears entries cached by another process', function (): void {
    [$first] = countingRegistry(true);
    $first->get(Order::class);

    [$deploy] = countingRegistry(true);
    $deploy->flush();

    [$second, $counter] = countingRegistry(true);
    $second->get(Order::class);

    expect($counter->calls)->toBe(1);
});

it('clears the schema cache from the console', function (): void {
    config()->set('intentql.cache.enabled', true);
    IntentQL::inspect(Order::class);

    $this->artisan('intentql:clear')->assertSuccessful();

    expect(Cache::get('intentql_schema:generation'))->toBeString()->not->toBeEmpty();
});

it('normalizes database enum columns into allowed values', function (): void {
    $column = new ColumnDefinition(
        name: 'status',
        type: "enum('pending','completed','cancelled')",
        typeName: 'enum',
        nullable: false,
    );

    expect($column->allowedValues)->toBe([]);

    $inspector = app(SchemaInspector::class);
    $reflection = new ReflectionMethod($inspector, 'parseAllowedValues');

    expect($reflection->invoke($inspector, "enum('pending','completed')"))->toBe(['pending', 'completed'])
        ->and($reflection->invoke($inspector, 'varchar(255)'))->toBe([]);
});

it('rejects and evicts a cached entry that holds no fields', function (): void {
    [$registry] = countingRegistry(true);
    $key = 'intentql_test_schema:v2:'.str_replace('\\', '.', Order::class);

    Cache::forever($key, ['model' => Order::class, 'table' => 'orders', 'fields' => []]);

    try {
        $registry->get(Order::class);
        $this->fail('Expected an EntityNotInspectableException.');
    } catch (EntityNotInspectableException $exception) {
        expect($exception->getMessage())->toContain('Table [orders] reported no columns')
            ->and(Cache::has($key))->toBeFalse();
    }
});
