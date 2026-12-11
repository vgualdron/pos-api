<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrintJob extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PRINTING = 'printing';

    public const STATUS_PRINTED = 'printed';

    public const STATUS_FAILED = 'failed';

    public const TYPE_PREBILL = 'prebill';

    public const TYPE_INVOICE = 'invoice';

    public const TYPE_KITCHEN = 'kitchen';

    public const TYPE_REGISTER_CLOSE = 'register_close';

    protected $fillable = [
        'place_id',
        'type',
        'printer_ip',
        'printer_port',
        'payload',
        'status',
        'attempts',
        'last_error',
        'printed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'printer_port' => 'integer',
        'attempts' => 'integer',
        'printed_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'printer_port' => 9100,
        'attempts' => 0,
    ];

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}
