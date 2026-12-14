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
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_checked_at' => 'datetime',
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
