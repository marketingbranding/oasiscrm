<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION_SLUG = 'sales_attendance.manage_own';

    private const CHANGELOG_TITLE = 'Absensi masuk dan pulang Sales OJT melalui kamera dan GPS';

    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => self::PERMISSION_SLUG],
            [
                'name' => 'Mengelola absen masuk dan pulang sendiri',
                'description' => 'Mencatat absen masuk dan pulang sendiri melalui kamera dan GPS.',
                'group_name' => 'Absensi Sales',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION_SLUG)->value('id');
        $salesRoleId = DB::table('roles')->where('slug', 'sales')->value('id');

        if ($permissionId && $salesRoleId) {
            DB::table('role_permission')->updateOrInsert(
                ['permission_id' => $permissionId, 'role_id' => $salesRoleId],
                ['created_at' => now(), 'updated_at' => now()],
            );
        }

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::CHANGELOG_TITLE],
            [
                'category' => 'added',
                'description' => 'Sales OJT dapat mengganti kamera, meninjau atau mengulang foto, dan memeriksa ulang GPS tanpa memotret lagi. Status masuk dan pulang tampil terpisah. Pengingat absensi terpisah dari Lead dan Agenda, dengan pengingat pulang mulai jam pulang sesuai Pengaturan. Kartu “Absensi hari ini” selalu tampil di atas Buku Saku Sales untuk yang lolos syarat, terpisah dari pengingat, lengkap dengan tautan kembali dari halaman absen.',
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
