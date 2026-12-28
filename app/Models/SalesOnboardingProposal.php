<?php

namespace App\Models;

use App\Enums\SalesCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SalesOnboardingProposal extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'name', 'email', 'phone', 'role_id', 'branch_id', 'project_id', 'project_ids', 'sales_category', 'coordinator_user_id',
        'submitted_by', 'submitted_scope', 'submitted_at', 'status', 'decided_by', 'decided_at',
        'decision_reason', 'decision_token',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected $hidden = [
        'pending_email',
    ];

    protected static function booted(): void
    {
        static::creating(function (SalesOnboardingProposal $proposal): void {
            $proposal->decision_token ??= Str::uuid()->toString();
            $proposal->pending_email = $proposal->status === self::STATUS_PENDING
                ? self::normalizeEmail($proposal->email)
                : null;
        });

        static::updating(function (SalesOnboardingProposal $proposal): void {
            if ($proposal->isDirty(['email', 'status'])) {
                $proposal->pending_email = $proposal->status === self::STATUS_PENDING
                    ? self::normalizeEmail($proposal->email)
                    : null;
            }
        });
    }

    private static function normalizeEmail(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    protected function casts(): array
    {
        return [
            'submitted_scope' => 'array',
            'project_ids' => 'array',
            'sales_category' => SalesCategory::class,
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(LeadMaster::class, 'project_id');
    }

    public function coordinator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinator_user_id');
    }

    /** @return list<int> */
    public function allProjectIds(): array
    {
        $ids = collect($this->project_ids ?? [])->map(fn ($id): int => (int) $id)->filter()->all();

        return collect([(int) $this->project_id, ...$ids])
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function proposalProjects(): Collection
    {
        $ids = $this->allProjectIds();
        if ($ids === []) {
            return new Collection;
        }

        return LeadMaster::query()
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (LeadMaster $project): int => array_search((int) $project->id, $ids, true))
            ->values();
    }
}
