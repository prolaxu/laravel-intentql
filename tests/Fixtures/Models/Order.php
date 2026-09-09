<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use SoftDeletes;

    protected $table = 'orders';

    protected $fillable = [
        'customer_id',
        'agent_id',
        'status',
        'total',
        'internal_cost',
        'priority',
        'placed_at',
        'stage',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'internal_cost' => 'decimal:2',
            'priority' => 'boolean',
            'stage' => OrderStage::class,
            'placed_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Not a relation: parameterless and public, but its return type is not a Relation,
     * so discovery must skip it without invoking it.
     */
    public function explode(): string
    {
        throw new \RuntimeException('Relation discovery must never call this.');
    }
}
