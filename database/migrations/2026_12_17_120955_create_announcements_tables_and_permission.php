<?php

use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Pengumuman pop-up untuk peran tertentu';

    public function up(): void
    {
        if (! Schema::hasTable('announcements')) {
            Schema::create('announcements', function (Blueprint $table): void {
                $table->id();
                $table->string('title', 120);
                $table->text('body');
                $table->json('target_roles');
                $table->string('status', 20)->default('draft');
                $table->timestamp('sent_at')->nullable();
                $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedInteger('display_version')->default(1);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();
                $table->index(['status', 'sent_at']);
            });
        }

        if (! Schema::hasTable('announcement_reads')) {
            Schema::create('announcement_reads', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('display_version');
                $table->timestamp('read_at');
                $table->timestamps();
                $table->unique(['announcement_id', 'user_id', 'display_version'], 'announcement_reads_version_unique');
            });
        }

        $permission = collect(PermissionCatalog::permissions())->firstWhere('slug', 'announcements.manage');
        if ($permission !== null) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $permission['slug']],
                [...$permission, 'created_at' => now(), 'updated_at' => now()],
            );
            $permissionId = DB::table('permissions')->where('slug', $permission['slug'])->value('id');
            $superadminId = DB::table('roles')->where('slug', 'superadmin')->value('id');
            if ($permissionId !== null && $superadminId !== null) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $superadminId,
                    'permission_id' => $permissionId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('changelogs')) {
            DB::table('changelogs')->updateOrInsert(
                ['version' => null, 'title' => self::CHANGELOG_TITLE],
                [
                    'category' => 'added',
                    'description' => 'Superadmin dapat menulis pengumuman pop-up untuk peran tertentu, melihat daftar sudah/belum membaca, dan menampilkannya ulang setelah perubahan. Penerima melihat pengumuman sekali saat membuka OASIS dan dapat membukanya kembali dari lonceng notifikasi.',
                    'created_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_reads');
        Schema::dropIfExists('announcements');

        $permissionId = DB::table('permissions')->where('slug', 'announcements.manage')->value('id');
        if ($permissionId !== null) {
            DB::table('role_permission')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->whereKey($permissionId)->delete();
        }

        DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
    }
};
