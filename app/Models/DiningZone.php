<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiningZone extends Model
{
    public const STATUS_ACTIVE = 'activo';

    public const STATUS_INACTIVE = 'inactivo';

    protected $fillable = [
        'place_id',
        'name',
        'sort_order',
        'prebill_printer_ip',
        'invoice_printer_ip',
        'prebill_include_tip',
        'invoice_include_tip',
        'status',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'prebill_include_tip' => 'boolean',
        'invoice_include_tip' => 'boolean',
    ];

    protected $attributes = [
        'sort_order' => 0,
        'status' => self::STATUS_ACTIVE,
        'prebill_include_tip' => true,
        'invoice_include_tip' => true,
    ];

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function diningTables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }
}
