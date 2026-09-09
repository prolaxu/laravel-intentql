<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

final readonly class ModelDefinition
{
    /**
     * @param  array<string, string>  $casts
     * @param  list<string>  $fillable
     * @param  list<string>  $guarded
     * @param  list<string>  $hidden
     * @param  list<string>|null  $declaredRelations  Relation paths the model opted into, when it declares any.
     */
    public function __construct(
        public string $model,
        public string $table,
        public ?string $connection,
        public ?string $primaryKey,
        public array $casts,
        public array $fillable,
        public array $guarded,
        public array $hidden,
        public bool $softDeletes,
        public ?array $declaredRelations,
    ) {}

    public function isFillable(string $column): bool
    {
        if (in_array($column, $this->fillable, true)) {
            return true;
        }

        return $this->fillable === [] && ! in_array($column, $this->guarded, true) && $this->guarded !== ['*'];
    }

    public function isHidden(string $column): bool
    {
        return in_array($column, $this->hidden, true);
    }

    public function cast(string $column): ?string
    {
        return $this->casts[$column] ?? null;
    }
}
