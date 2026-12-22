<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\DanaTalangan;
use App\Models\LeadMaster;
use App\Models\User;
use App\Support\FeatureFlag;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class DanaTalanganService
{
    public function __construct(
        private readonly DanaTalanganBridgeModeService $modes,
        private readonly ProjectIdentityResolver $projects,
    ) {}

    public function resolveProject(string $projectName, int $branchId): ?LeadMaster
    {
        return $this->resolveProjectWithIssue($projectName, $branchId)[0];
    }

    /** @return array{0: ?LeadMaster, 1: ?string} */
    public function resolveProjectWithIssue(string $projectName, int $branchId): array
    {
        return $this->projects->resolveExactWithIssue($branchId, $projectName);
    }

    public function create(array $data, User $actor): DanaTalangan
    {
        $record = DB::transaction(function () use ($data, $actor): DanaTalangan {
            if (blank($data['id_transaksi'] ?? null)) {
                $data['id_transaksi'] = $this->generateIdTransaksi($data);
            }
            $record = DanaTalangan::query()->create($data + [
                'created_by' => $actor->id,
                'sync_status' => $this->modes->isPushEnabled() ? 'pending_create' : 'local',
            ]);
            $this->afterCommitPush($record->id, $actor->id);

            return $record;
        });

        return $record->fresh();
    }

    /**
     * WP-2.35: DT-{kode cabang}-{yymm}-{urut 4 digit} dari kolom tanggal.
     * Baris cabang dikunci agar nomor tidak bertabrakan antar-create serentak.
     *
     * @param  array<string, mixed>  $data
     */
    private function generateIdTransaksi(array $data): ?string
    {
        $branchId = $data['branch_id'] ?? null;
        if (blank($branchId) && filled($data['project_id'] ?? null)) {
            $branchId = LeadMaster::query()->whereKey($data['project_id'])->value('branch_id');
        }
        if (blank($branchId)) {
            return null;
        }

        $branch = Branch::query()->whereKey($branchId)->lockForUpdate()->first();
        if ($branch === null) {
            return null;
        }

        $code = strtoupper(trim((string) $branch->code)) ?: 'CAB'.$branch->id;
        $yymm = CarbonImmutable::parse($data['tanggal'] ?? now())->format('ym');
        $prefix = "DT-{$code}-{$yymm}-";

        $maxSeq = 0;
        DanaTalangan::withTrashed()
            ->where('branch_id', $branch->id)
            ->where('id_transaksi', 'like', $prefix.'%')
            ->pluck('id_transaksi')
            ->each(function (?string $existing) use (&$maxSeq): void {
                $seq = (int) substr((string) $existing, -4);
                $maxSeq = max($maxSeq, $seq);
            });

        $seq = $maxSeq + 1;
        do {
            $candidate = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            $seq++;
        } while (DanaTalangan::withTrashed()->where('id_transaksi', $candidate)->exists());

        return $candidate;
    }

    public function updated(DanaTalangan $record, User $actor): void
    {
        if (! in_array($record->sync_status, ['conflict', 'pending_delete'], true)) {
            $record->update(['sync_status' => ! $this->modes->isPushEnabled() ? 'local' : ($record->last_synced_at ? 'pending_update' : 'pending_create')]);
        }
        $this->afterCommitPush($record->id, $actor->id);
    }

    public function retry(DanaTalangan $record, User $actor): array
    {
        if ($record->sync_status === 'pending_delete') {
            $this->delete($record, $actor);

            return ['ok' => true, 'status' => 'deleted'];
        }
        if (! $this->modes->isPushEnabled()) {
            return ['ok' => false, 'status' => 'disabled'];
        }

        return app(DanaTalanganBridgeService::class)->push($record, $actor);
    }

    public function delete(DanaTalangan $record, User $actor): void
    {
        $snapshot = DB::transaction(function () use ($record, $actor): array {
            $locked = DanaTalangan::query()->lockForUpdate()->findOrFail($record->id);
            $delivered = $locked->remote_target_spreadsheet_id !== null || $locked->delivery_attempted_at !== null || $locked->last_synced_at !== null;
            $deleteLocally = ! $this->modes->isBridgeEnabled()
                || FeatureFlag::enabledForBranch('dana_talangan_primary_source', (int) $locked->branch_id);
            if (! $delivered || $deleteLocally) {
                if ($delivered && $deleteLocally) {
                    ActivityLog::query()->create([
                        'causer_id' => $actor->id,
                        'subject_type' => DanaTalangan::class,
                        'subject_id' => $locked->id,
                        'event' => 'deleted_local_without_spreadsheet',
                        'description' => 'Dana Talangan dihapus lokal; baris spreadsheet lama tidak ditandai hapus.',
                        'properties' => [
                            'branch_id' => $locked->branch_id,
                            'reason' => $this->modes->isBridgeEnabled() ? 'primary_source' : 'bridge_disabled',
                        ],
                    ]);
                }
                $locked->delete();

                return ['deleted' => true];
            }
            $locked->update(['sync_status' => 'pending_delete', 'delete_pending_at' => now()]);

            return ['deleted' => false, 'payload_hash' => $this->localPayloadHash($locked)];
        });
        if ($snapshot['deleted']) {
            return;
        }

        try {
            app(DanaTalanganBridgeService::class)->tombstone($record->fresh(), $actor);
        } catch (\DomainException $exception) {
            DanaTalangan::query()->whereKey($record->id)->update(['sync_status' => 'pending_delete', 'last_sync_error' => 'Penghapusan spreadsheet ditolak.']);
            throw new \DomainException('Data belum bisa dihapus karena data spreadsheet berubah atau tidak valid. Periksa rekonsiliasi.', 409, $exception);
        } catch (Throwable $exception) {
            DanaTalangan::query()->whereKey($record->id)->update(['sync_status' => 'pending_delete', 'last_sync_error' => 'Penghapusan spreadsheet gagal.']);
            throw new \DomainException('Data belum bisa dihapus karena spreadsheet tidak dapat dihubungi. Coba lagi nanti.', previous: $exception);
        }

        DB::transaction(function () use ($record, $snapshot): void {
            $locked = DanaTalangan::query()->lockForUpdate()->findOrFail($record->id);
            if (! hash_equals($snapshot['payload_hash'], $this->localPayloadHash($locked))) {
                $locked->update(['sync_status' => 'pending_delete', 'last_sync_error' => 'Data berubah saat penghapusan spreadsheet.']);
                throw new \DomainException('Data berubah saat penghapusan spreadsheet.', 409);
            }
            $locked->delete();
        });
    }

    private function localPayloadHash(DanaTalangan $record): string
    {
        return hash('sha256', json_encode([
            'tanggal' => $record->tanggal?->format('Y-m-d'),
            'nama_konsumen' => $record->nama_konsumen,
            'kav' => $record->kav,
            'project_name' => $record->project_name,
            'pinjam_nama' => (bool) $record->pinjam_nama,
            'pekerjaan' => $record->pekerjaan,
            'status_perkawinan' => $record->status_perkawinan,
            'umur' => $record->umur,
            'nama_marketing' => $record->nama_marketing,
            'tgl_komitmen' => $record->tgl_komitmen?->format('Y-m-d'),
            'penyelesaian' => $record->penyelesaian,
            'konfirmasi_keuangan' => (bool) $record->konfirmasi_keuangan,
            'status' => $record->status,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function afterCommitPush(int $recordId, int $actorId): void
    {
        DB::afterCommit(function () use ($recordId, $actorId): void {
            if (! $this->modes->isPushEnabled()) {
                return;
            }
            $record = DanaTalangan::query()->find($recordId);
            $actor = User::query()->find($actorId);
            if ($record !== null) {
                try {
                    app(DanaTalanganBridgeService::class)->push($record, $actor);
                } catch (Throwable $exception) {
                    report($exception);
                    DanaTalangan::query()->whereKey($record->id)->update([
                        'sync_status' => 'sync_failed',
                        'last_sync_error' => 'Sinkronisasi spreadsheet gagal.',
                        'delivery_attempted_at' => now(),
                    ]);
                }
            }
        });
    }
}
