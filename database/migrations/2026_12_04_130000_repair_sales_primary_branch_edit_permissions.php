<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    private const CHANGELOG_TITLE = 'Pulihkan hak edit cabang utama Sales';

    public function up(): void
    {
        $membershipIds = DB::table('branch_user')
            ->join('users', 'users.id', '=', 'branch_user.user_id')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->where('branch_user.is_current', true)
            ->where('branch_user.can_edit', false)
            ->whereColumn('branch_user.branch_id', 'users.branch_id')
            ->where('roles.slug', 'sales')
            ->pluck('branch_user.id');

        $updatedRows = 0;
        if ($membershipIds->isNotEmpty()) {
            $updatedRows = DB::table('branch_user')
                ->whereIn('id', $membershipIds)
                ->where('can_edit', false)
                ->update([
                    'can_edit' => true,
                    'updated_at' => now(),
                ]);
        }

        Log::info('Perbaikan hak edit cabang utama Sales selesai.', [
            'updated_rows' => $updatedRows,
        ]);

        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::CHANGELOG_TITLE],
            [
                'category' => 'fixed',
                'description' => 'Hak edit pada keanggotaan cabang utama Sales dipulihkan tanpa mengubah keanggotaan historis atau role lain.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        // Data correction is intentionally not reversed: reverting would remove legitimate access changes made after deployment.
        DB::table('changelogs')->whereNull('version')->where('title', self::CHANGELOG_TITLE)->delete();
    }
};
