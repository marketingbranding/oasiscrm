<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectLeadPush extends Model
{
    protected $fillable = [
        'project_spreadsheet_id',
        'sales_lead_id',
        'sync_id',
        'pushed_hash',
        'pushed_at',
        'sheet_row_number',
    ];

    protected function casts(): array
    {
        return [
            'pushed_at' => 'datetime',
            'sheet_row_number' => 'integer',
        ];
    }

    public function projectSpreadsheet(): BelongsTo
    {
        return $this->belongsTo(ProjectSpreadsheet::class);
    }

    public function salesLead(): BelongsTo
    {
        return $this->belongsTo(SalesLead::class);
    }
}
