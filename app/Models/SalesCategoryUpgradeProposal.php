<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SalesCategoryUpgradeProposal extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'sales_user_id',
        'branch_id',
        'effective_date',
        'notes',
        'submitted_by',
        'submitted_at',
        'status',
        'decided_by',
        'decided_at',
        'decision_reason',
        'decision_token',
        'pending_sales_user_id',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected $hidden = [
        'decision_token',
        'pending_sales_user_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (SalesCategoryUpgradeProposal $proposal): void {
            $proposal->decision_token ??= Str::uuid()->toString();
            $proposal->pending_sales_user_id = $proposal->status === self::STATUS_PENDING
                ? $proposal->sales_user_id
                : null;
        });

        static::updating(function (SalesCategoryUpgradeProposal $proposal): void {
            if ($proposal->isDirty(['sales_user_id', 'status'])) {
                $proposal->pending_sales_user_id = $proposal->status === self::STATUS_PENDING
                    ? $proposal->sales_user_id
                    : null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function sales(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_user_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
