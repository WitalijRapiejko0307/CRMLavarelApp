<?php

namespace App\Models;

use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * Journal of items WE created on Belpost. Only items from this journal may be auto-deleted.
 */
class BelpostItemLog extends Model
{
    public const PENDING       = 'pending';        // POST sent, outcome unknown until a response is recorded
    public const LINKED        = 'linked';         // item belongs to a CRM order (track_number saved)
    public const DELETED       = 'deleted';        // removed from Belpost
    public const DELETE_FAILED = 'delete_failed';  // must be removed, Belpost refused — retried on reconcile
    public const FAILED        = 'failed';         // Belpost rejected the POST, nothing was created

    protected $fillable = [
        'tenant_id', 'mail_batch_id', 'order_id', 'belpost_item_id', 's10code',
        'status', 'phone', 'last_name', 'weight', 'error',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope());
    }
}
