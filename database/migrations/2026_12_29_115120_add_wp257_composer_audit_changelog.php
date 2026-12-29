<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Pembaruan dependensi keamanan Composer';

    public function up(): void
    {
        DB::table('changelogs')->updateOrInsert(
            ['version' => null, 'title' => self::TITLE],
            [
                'category' => 'fixed',
                'description' => 'Dependensi egulias/email-validator, league/commonmark, dan nette/utils diperbarui ke versi yang menutup temuan keamanan composer audit (injeksi perintah SMTP dan penggunaan CPU kuadratik pada validator email, denial of service pada ekstensi Embed CommonMark, dan denial of service kuadratik pada nette/utils). Batasan versi di composer.json tidak berubah dan alur CRM tidak berubah.',
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('changelogs')->whereNull('version')->where('title', self::TITLE)->delete();
    }
};
