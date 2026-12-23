<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectPromo extends Model
{
    protected $fillable = [
        'lead_master_id',
        'code',
        'name',
        'name_normalized',
        'start_date',
        'end_date',
        'description',
        'row_number',
        'removed_at',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'removed_at' => 'datetime',
            'row_number' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(LeadMaster::class, 'lead_master_id');
    }

    public function scopePresent(Builder $query): Builder
    {
        return $query->whereNull('removed_at');
    }

    /** @return 'upcoming'|'active'|'expired' */
    public function statusOn(?string $date = null): string
    {
        $today = $date ?? today()->toDateString();
        if ($this->start_date !== null && $this->start_date->toDateString() > $today) {
            return 'upcoming';
        }
        if ($this->end_date !== null && $this->end_date->toDateString() < $today) {
            return 'expired';
        }

        return 'active';
    }

    public function statusLabel(?string $date = null): string
    {
        return match ($this->statusOn($date)) {
            'upcoming' => 'Akan datang',
            'expired' => 'Berakhir',
            default => 'Berlaku',
        };
    }
}
