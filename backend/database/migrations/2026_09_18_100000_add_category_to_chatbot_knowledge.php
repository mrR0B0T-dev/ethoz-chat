
<?php

use App\Models\ChatbotKnowledge;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kategori dokumen: dipilih admin di konsol, dihitung di halaman pemantauan.
 *
 * Pilihannya tetap (lihat config('chatbot.categories')) supaya bisa dihitung
 * dan disaring — bukan teks bebas yang melahirkan "Memo", "memo", dan "MEMO"
 * sebagai tiga kategori berbeda.
 *
 * Entri lama diisi dengan tebakan dari judul dan nama berkasnya, memakai
 * aturan yang sama dengan unggahan baru; yang tidak tertebak menjadi
 * "lainnya" dan bisa diperbaiki admin dari konsol.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chatbot_knowledge', function (Blueprint $t) {
            $t->string('category', 40)->default(ChatbotKnowledge::CATEGORY_DEFAULT)->index();
        });

        // Isi awal per baris — hanya judul + nama berkas yang dimuat, bukan
        // isinya yang bisa jutaan karakter.
        DB::table('chatbot_knowledge')
            ->select(['id', 'title', 'file_name'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $category = ChatbotKnowledge::inferCategory($row->title, $row->file_name);

                    if ($category !== ChatbotKnowledge::CATEGORY_DEFAULT) {
                        DB::table('chatbot_knowledge')->where('id', $row->id)->update(['category' => $category]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('chatbot_knowledge', function (Blueprint $t) {
            $t->dropIndex(['category']);
            $t->dropColumn('category');
        });
    }
};
