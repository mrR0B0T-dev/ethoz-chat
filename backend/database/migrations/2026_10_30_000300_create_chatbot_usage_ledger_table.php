<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buku besar pemakaian: SATU baris untuk SETIAP panggilan Messages API.
 *
 * Ditulis oleh App\Services\AnthropicClient begitu panggilan kembali —
 * berhasil maupun gagal. Atribusinya dibekukan saat panggilan terjadi:
 * tenant_id, tenant_path, dan unit_kerja_raw adalah keadaan SAAT ITU, jadi
 * pegawai yang pindah unit atau unit yang dipindah induknya tidak menyeret
 * riwayat biayanya. Satu-satunya pengecualian: baris "Belum Terpetakan" boleh
 * dipindah sekali setelah unit kerjanya mendapat alias (chatbot:usage-backfill,
 * ditandai `backfilled_at`).
 *
 * Tidak ada teks pertanyaan maupun jawaban di sini. Kunci ke pesan dan
 * percakapan NULL ON DELETE: pembersihan log percakapan tidak boleh menghapus
 * catatan biaya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_usage_ledger', function (Blueprint $t) {
            $t->id();

            // Semua panggilan untuk satu pertanyaan pegawai berbagi turn_id.
            $t->uuid('turn_id');
            $t->string('purpose', 20);   // App\Services\Usage\UsagePurpose
            $t->string('model', 100);    // model yang BENAR-BENAR dipakai
            $t->boolean('is_downgraded')->default(false);

            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('conversation_id')->nullable()->constrained('chatbot_conversations')->nullOnDelete();
            $t->foreignId('message_id')->nullable()->constrained('chatbot_messages')->nullOnDelete();

            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->restrictOnDelete();
            $t->string('tenant_path', 255);
            $t->string('unit_kerja_raw', 255)->nullable();

            // input_tokens adalah sisa yang TIDAK di-cache; total prompt =
            // input + cache_write + cache_read.
            $t->unsignedInteger('input_tokens')->default(0);
            $t->unsignedInteger('output_tokens')->default(0);
            $t->unsignedInteger('cache_write_tokens')->default(0);
            $t->unsignedInteger('cache_write_5m_tokens')->default(0);
            $t->unsignedInteger('cache_write_1h_tokens')->default(0);
            $t->unsignedInteger('cache_read_tokens')->default(0);

            // Dihitung saat ditulis dengan tarif yang berlaku saat panggilan;
            // tidak pernah dihitung ulang. price_id NULL = model tanpa tarif
            // (biaya 0, tampil di panel mutu data).
            $t->decimal('cost_usd', 20, 10)->default(0);
            $t->decimal('cache_savings_usd', 20, 10)->default(0);
            $t->foreignId('price_id')->nullable()->constrained('chatbot_model_prices')->restrictOnDelete();

            $t->unsignedInteger('latency_ms')->nullable();
            $t->boolean('is_error')->default(false);
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->string('error_type', 60)->nullable();
            $t->string('request_id', 100)->nullable();

            // Waktu panggilan DIMULAI (UTC). Tidak ada updated_at: baris ini
            // tidak diubah, kecuali satu kali oleh backfill.
            $t->timestamp('created_at');
            $t->timestamp('backfilled_at')->nullable();

            $t->index('created_at');
            $t->index(['tenant_id', 'created_at']);
            $t->index('turn_id');
            $t->index('purpose');
            $t->index('model');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_usage_ledger');
    }
};
