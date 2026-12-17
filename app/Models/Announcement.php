<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Announcement extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    protected $fillable = [
        'title',
        'body',
        'target_roles',
        'status',
        'sent_at',
        'sent_by',
        'display_version',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'target_roles' => 'array',
            'sent_at' => 'datetime',
            'display_version' => 'integer',
        ];
    }

    public function reads(): HasMany
    {
        return $this->hasMany(AnnouncementRead::class);
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeSent(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SENT)->whereNotNull('sent_at');
    }

    public function isSent(): bool
    {
        return $this->status === self::STATUS_SENT && $this->sent_at !== null;
    }
}
