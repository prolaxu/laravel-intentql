<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $table = 'customers';

    protected $fillable = ['name', 'email', 'country', 'city'];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Explicit opt-in: discovery is skipped for this model.
     *
     * @return list<string>
     */
    public function intentqlRelations(): array
    {
        return ['orders'];
    }
}
