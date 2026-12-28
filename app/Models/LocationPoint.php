<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class LocationPoint extends Model
{
    protected $fillable = [
        'name',
        'latitude',
        'longitude',
        'radius_meter',
        'is_active',
        'maps_url',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'radius_meter' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_location_point');
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(LeadMaster::class, 'lead_master_location_point', 'location_point_id', 'lead_master_id');
    }
}
