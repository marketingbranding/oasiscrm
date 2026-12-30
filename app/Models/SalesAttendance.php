<?php

namespace App\Models;

use App\Enums\SalesAttendanceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesAttendance extends Model
{
    protected $fillable = [
        'user_id',
        'branch_id',
        'attendance_date',
        'check_in_at',
        'check_in_latitude',
        'check_in_longitude',
        'check_in_accuracy_meter',
        'check_in_distance_meter',
        'check_in_status',
        'check_in_photo_path',
        'check_in_location_name',
        'check_in_radius_meter',
        'check_out_at',
        'check_out_latitude',
        'check_out_longitude',
        'check_out_accuracy_meter',
        'check_out_distance_meter',
        'check_out_status',
        'check_out_photo_path',
        'check_out_location_name',
        'check_out_radius_meter',
    ];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'check_in_at' => 'datetime',
            'check_in_latitude' => 'decimal:7',
            'check_in_longitude' => 'decimal:7',
            'check_in_accuracy_meter' => 'decimal:2',
            'check_in_distance_meter' => 'decimal:2',
            'check_in_status' => SalesAttendanceStatus::class,
            'check_in_radius_meter' => 'integer',
            'check_out_at' => 'datetime',
            'check_out_latitude' => 'decimal:7',
            'check_out_longitude' => 'decimal:7',
            'check_out_accuracy_meter' => 'decimal:2',
            'check_out_distance_meter' => 'decimal:2',
            'check_out_status' => SalesAttendanceStatus::class,
            'check_out_radius_meter' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
