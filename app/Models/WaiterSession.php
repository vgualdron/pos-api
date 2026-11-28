<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaiterSession extends Model
{
    protected $fillable = [
        'place_id',
        'waiter_id',
        'token_hash',
        'device_label',
        'paired_at',
        'expires_at',
        'revoked_at',
    ];

    protected $casts = [
        'paired_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $hidden = [
        'token_hash',
    ];

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(Waiter::class);
    }

    public function isValid(): bool
    {
        if ($this->revoked_at) {
            return false;
        }
        if ($this->expires_at && $this->expires_at->lt(Carbon::now())) {
            return false;
        }

        return true;
    }
}