<?php

namespace App\Models;

use App\Models\Traits\LogsActivity;
use Database\Factories\ProjectSpreadsheetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectSpreadsheet extends Model
{
    /** @use HasFactory<ProjectSpreadsheetFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = [
        'lead_master_id',
        'spreadsheet_id',
        'template_version',
        'is_active',
        'last_checked_at',
        'last_status',
        'last_error',
        'lead_push_enabled',
        'lead_push_last_at',
        'lead_push_appended_count',
        'lead_push_updated_count',
        'lead_push_skipped_count',
        'lead_push_last_error',
        'promo_synced_at',
        'promo_sync_error',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_checked_at' => 'datetime',
            'lead_push_enabled' => 'boolean',
            'lead_push_last_at' => 'datetime',
            'promo_synced_at' => 'datetime',
            'lead_push_appended_count' => 'integer',
            'lead_push_updated_count' => 'integer',
            'lead_push_skipped_count' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(LeadMaster::class, 'lead_master_id');
    }

    protected function activityLabel(): string
    {
        return 'File spreadsheet proyek '.$this->lead_master_id;
    }
}
