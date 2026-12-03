<?php

namespace App\Models;

use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Income extends Model
{
    protected $table = 'income';

    protected $fillable = [
        'tenant_id',
        'amount',
        'order_id',
        'description',
        'source',
        'date',
    ];

    protected $casts = [
        'amount' => 'float',
        'date'   => 'date:Y-m-d',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope());
    }

    /** Доход, созданный автоматически из заказа — не редактируется вручную. */
    public function isAutomatic(): bool
    {
        return $this->order_id !== null;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
