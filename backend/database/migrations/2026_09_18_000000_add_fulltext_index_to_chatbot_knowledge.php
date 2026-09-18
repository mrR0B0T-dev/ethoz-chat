<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks FULLTEXT untuk pencarian kandidat entri di sisi MySQL.
 *
 * Sejak berkas job description dipecah menjadi ratusan entri (±3,25 juta
 * karakter seluruhnya), memuat SEMUA entri ke PHP pada setiap pertanyaan
 * terlalu mahal. Dengan indeks ini KnowledgeRetriever cukup meminta sedikit
 * entri yang cocok dengan kata-kata pertanyaan.
 *
 * Kolom `content` sudah LONGTEXT sejak migrasi 2026_07_30 — tidak diubah
 * lagi di sini.
 *
 * Catatan InnoDB: kata yang lebih pendek dari innodb_ft_min_token_size
 * (bawaan 3) tidak diindeks, dan innodb_ft_enable_stopword membuang kata
 * umum bahasa Inggris (a, the, and, …). KnowledgeRetriever::booleanQuery()
 * sudah membuang kata < 3 huruf, jadi keduanya tidak mengejutkan.
 *
 * Pengujian berjalan di SQLite (tanpa FULLTEXT); di sana migrasi ini tidak
 * berbuat apa-apa dan pencarian jatuh ke jalur pemindaian penuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->supported()) {
            return;
        }

        DB::statement('ALTER TABLE chatbot_knowledge ADD FULLTEXT INDEX ftx_knowledge (title, content)');
    }

    public function down(): void
    {
        if (! $this->supported()) {
            return;
        }

        DB::statement('ALTER TABLE chatbot_knowledge DROP INDEX ftx_knowledge');
    }

    protected function supported(): bool
    {
        return in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
