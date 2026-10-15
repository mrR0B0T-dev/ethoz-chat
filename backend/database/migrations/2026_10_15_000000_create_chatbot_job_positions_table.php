<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lapisan terstruktur di atas entri job description.
 *
 * Job description sebenarnya DATA TABEL yang tersimpan sebagai teks bebas.
 * Pertanyaan yang menuntut penjumlahan atau hubungan antarjabatan — "siapa
 * saja pejabat di unit Finance?", "ada berapa posisi Group Head?", "siapa
 * atasan Group Head Finance And Accounting?" — tidak mungkin dijawab dengan
 * mengambil lima entri teratas hasil pencarian FULLTEXT, karena jawabannya
 * tersebar di puluhan entri sekaligus.
 *
 * Tabel ini menyimpan baris-baris berlabel di kepala tiap blok (Nama jabatan,
 * Pemilik jabatan, Unit kerja, Atasan langsung) sebagai kolom, sehingga
 * pertanyaan semacam itu dijawab dengan SQL biasa.
 *
 * Sifatnya MURNI TURUNAN: isi `chatbot_knowledge` tetap sumber kebenaran dan
 * tidak diubah sama sekali. Tabel ini bisa dihapus dan dibangun ulang kapan
 * saja lewat `php artisan chatbot:parse-positions --fresh`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_job_positions', function (Blueprint $t) {
            $t->id();

            /*
             | Satu entri pengetahuan memuat PALING BANYAK satu jabatan —
             | berkas jobdesc dipecah per jabatan saat diunggah (lihat
             | KnowledgeSplitter). Keunikannya ditegakkan di sini supaya
             | pengisian ulang tidak mungkin menghasilkan baris ganda.
             */
            $t->foreignId('knowledge_id')
                ->unique()
                ->constrained('chatbot_knowledge')
                ->cascadeOnDelete();

            // Kode dokumen bila tertulis, mis. "Form/BDP/011-00" atau "B1v2-001".
            $t->string('kode')->nullable();

            $t->string('nama_jabatan')->index();
            $t->string('pemilik')->nullable();
            $t->string('unit_kerja')->nullable()->index();
            $t->string('atasan_langsung')->nullable()->index();

            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_job_positions');
    }
};
