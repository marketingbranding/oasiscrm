<?php

use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const GRANTS = [
        'sales_attendance.request_leave' => ['sales'],
        'sales_attendance.approve_leave' => ['sales_coordinator', 'supervisor', 'branch_manager'],
    ];

    private const CHANGELOG_TITLE = 'Pengajuan izin dan sakit Sales OJT';

    public function up(): void
    {
        $permissions = collect(PermissionCatalog::permissions())->keyBy('slug');
        $timestamps = ['created_at' => now(), 'updated_at' => now()];

        foreach (self::GRANTS as $slug => $roles) {
            DB::table('permissions')->updateOrInsert(['slug' => $slug], [...$permissions[$slug], ...$timestamps]);
            $permissionId = DB::table('permissions')->where('slug', $slug)->value('id');
            foreach (DB::table('roles')->whereIn('slug', $roles)->pluck('id') as $roleId) {
                DB::table('role_permission')->updateOrInsert(
                    ['permission_id' => $permissionId, 'role_id' => $roleId],
                    $timestamps,
                );
            }
        }

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::CHANGELOG_TITLE],
            [
                'category' => 'added',
                'description' => 'Sales OJT dapat mengajukan izin atau sakit dari Buku Saku dan halaman absen, melihat status, serta membatalkan pengajuan yang masih menunggu. Penyetuju yang berwenang dapat memeriksa bukti dan memberi keputusan. Rekap menampilkan status tanpa alasan atau foto pengajuan. Batas mundur dan durasi dapat diubah di Pengaturan.',
                'created_by' => null,
                ...$timestamps,
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();

        foreach (array_keys(self::GRANTS) as $slug) {
            $permissionId = DB::table('permissions')->where('slug', $slug)->value('id');
            if ($permissionId) {
                DB::table('role_permission')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        }
    }
};
