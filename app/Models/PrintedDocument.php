<?php

namespace App\Models;

use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * Журнал печати ТН-2 / ТТН-1.
 */
class PrintedDocument extends Model
{
    public const TYPE_TN  = 'tn';
    public const TYPE_TTN = 'ttn';

    public $timestamps = false;

    protected $fillable = [
        'tenant_id', 'order_id', 'user_id', 'doc_type', 'copies',
        'appendix_sheets', 'batch_id', 'snapshot', 'printed_at',
    ];

    protected $casts = [
        'snapshot'   => 'array',
        'printed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope());
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function typeLabel(string $type): string
    {
        return $type === self::TYPE_TTN ? 'ТТН' : 'ТН';
    }
}
