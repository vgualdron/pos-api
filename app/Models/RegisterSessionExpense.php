<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegisterSessionExpense extends Model
{
    protected $fillable = [
        'register_session_id',
        'place_id',
        'station_id',
        'user_id',
        'amount',
        'concept',
        'spent_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'spent_at' => 'datetime',
    ];

    public function registerSession(): BelongsTo
    {
        return $this->belongsTo(RegisterSession::class);
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
