<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembatasan akses per peran dihapus: seluruh basis pengetahuan berlaku untuk
 * SEMUA pegawai.
 *
 * Kolom `scope` (all | hr | manager | hr_manager) dulu menentukan dokumen mana
 * yang boleh dilihat peran tertentu. Keputusan produknya berubah — bot adalah
 * asisten dokumen untuk seluruh pegawai, dan dokumen yang memang rahasia tidak
 * diunggah sama sekali, bukan diunggah lalu disaring. Kolomnya dibuang supaya
 * tidak ada jalur diam-diam yang masih menyembunyikan entri dari sebagian
 * pegawai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chatbot_knowledge', function (Blueprint $t) {
            $t->dropColumn('scope');
        });
    }

    public function down(): void
    {
        Schema::table('chatbot_knowledge', function (Blueprint $t) {
            // Nilai lamanya tidak bisa dipulihkan — semua entri kembali sebagai
            // "all", yang memang keadaan sebenarnya sejak migrasi ini dijalankan.
            $t->string('scope')->default('all');
        });
    }
};
