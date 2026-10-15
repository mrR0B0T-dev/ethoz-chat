<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Masa berlaku dokumen.
 *
 * Kebijakan HC berubah berkala. Tanpa catatan versi dan masa berlaku, pedoman
 * 2024 dan penggantinya tahun 2026 sama-sama ada di basis pengetahuan — dan bot
 * bisa mengutip yang sudah tidak berlaku, dengan sumber yang rapi pula. Aturan
 * usang yang dikutip dengan yakin lebih berbahaya daripada penolakan: pegawai
 * tidak punya alasan untuk meragukannya.
 *
 * Satu baris di sini = satu berkas unggahan. Berkas jobdesc dipecah menjadi
 * ±142 entri pengetahuan; semuanya menunjuk ke satu dokumen ini sehingga
 * berlaku dan kedaluwarsa bersama-sama.
 *
 * `document_id` pada entri sengaja nullable: entri lama dan entri manual
 * tidak punya dokumen induk dan TETAP dipakai seperti sebelumnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_documents', function (Blueprint $t) {
            $t->id();
            $t->string('nama');

            // mis. "No. 02/PP/HCS-HCM/I/2024"
            $t->string('nomor_dokumen')->nullable();
            $t->string('versi')->nullable();

            // Tanggal menurut kalender WIB — dibandingkan dengan "hari ini"
            // dalam zona chatbot.timezone, bukan UTC.
            $t->date('berlaku_sejak')->nullable();
            $t->date('berlaku_sampai')->nullable();

            $t->enum('status', ['aktif', 'kedaluwarsa', 'draf'])->default('aktif')->index();

            $t->foreignId('digantikan_oleh')->nullable()
                ->constrained('chatbot_documents')->nullOnDelete();

            $t->string('file_name')->nullable();
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::table('chatbot_knowledge', function (Blueprint $t) {
            $t->foreignId('document_id')->nullable()->after('id')
                ->constrained('chatbot_documents')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chatbot_knowledge', function (Blueprint $t) {
            $t->dropConstrainedForeignId('document_id');
        });

        Schema::dropIfExists('chatbot_documents');
    }
};
