<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductCategory extends Model
{
    protected $fillable = [
        'place_id',
        'name',
        'sort_order',
        'status',
        'show_on_register',
        'allows_half_and_half',
        'kitchen_station_id',
    ];

    protected $with = ['kitchenStation'];

    protected $casts = [
        'sort_order' => 'integer',
        'show_on_register' => 'boolean',
        'allows_half_and_half' => 'boolean',
    ];

    protected $attributes = [
        'show_on_register' => true,
        'allows_half_and_half' => false,
    ];

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function kitchenStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'kitchen_station_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
