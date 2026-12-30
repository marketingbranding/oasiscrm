<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION_SLUG = 'sales_attendance.view_recap';

    private const ROLE_SLUGS = ['sales_coordinator', 'supervisor', 'branch_manager', 'pusat', 'admin'];

    private const CHANGELOG_TITLE = 'Rekap absensi Sales OJT untuk atasan';

    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => self::PERMISSION_SLUG],
            [
                'name' => 'Melihat rekap absensi Sales OJT',
                'description' => 'Melihat rekap absensi Sales OJT dan foto absen sesuai lingkup tim atau cabang.',
                'group_name' => 'Absensi Sales',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION_SLUG)->value('id');
        $roleIds = DB::table('roles')->whereIn('slug', self::ROLE_SLUGS)->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('role_permission')->updateOrInsert(
                ['permission_id' => $permissionId, 'role_id' => $roleId],
                ['created_at' => now(), 'updated_at' => now()],
            );
        }

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::CHANGELOG_TITLE],
            [
                'category' => 'added',
                'description' => 'Koordinator, Supervisor, Branch Manager, Admin Cabang, role pusat, dan superadmin dapat melihat rekap absensi Sales OJT berdasarkan tanggal, cabang, dan nama, lengkap dengan jam masuk dan pulang, status, titik lokasi, jarak, akurasi, dan foto absen sesuai lingkup tim atau cabangnya. Riwayat dan foto mengikuti cabang saat absen masuk. Daftar Belum absen mengikuti cabang saat ini dan tidak mencakup tanggal sebelum akun dibuat. Sales tetap hanya melihat absennya sendiri.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();

        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION_SLUG)->value('id');
        if ($permissionId) {
            DB::table('role_permission')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }
};
