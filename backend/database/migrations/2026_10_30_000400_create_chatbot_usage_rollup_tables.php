<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ringkasan turunan dari buku besar — semuanya bisa dibangun ulang darinya.
 *
 *   chatbot_usage_daily          per (tanggal WIB, tenant, jalur, model, tujuan),
 *                                dibangun perintah chatbot:usage-rollup. Dasbor
 *                                membaca ini untuk hari yang sudah lewat dan
 *                                buku besar hanya untuk hari ini.
 *   chatbot_usage_rollup_days    tanda hari mana yang sudah diringkas — hari
 *                                tanpa panggilan pun tercatat, jadi "kosong"
 *                                bisa dibedakan dari "belum diringkas".
 *   chatbot_usage_turns          satu baris per pertanyaan (turn_id), diperbarui
 *                                setiap panggilan ditulis. Sumber pertanyaan hari
 *                                ini, p95 (di dalam satu ember), dan termahal.
 *   chatbot_usage_daily_questions  per (tanggal, tenant, jalur): jumlah pertanyaan
 *                                pegawai, biayanya, dan sebaran biayanya per ember
 *                                (CostBuckets) — supaya dasbor tidak memindai
 *                                ratusan ribu pertanyaan sebulan.
 *   chatbot_usage_period_totals  total bulan berjalan per tenant (langsung dan
 *                                subtree), diperbarui setiap panggilan ditulis —
 *                                dibaca pemeriksaan anggaran, bukan buku besar.
 *
 * Tidak ada yang dipangkas, dan tidak ada kunci ke tabel percakapan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_usage_daily', function (Blueprint $t) {
            $t->id();
            $t->date('tanggal');
            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->restrictOnDelete();
            $t->string('tenant_path', 255);
            // Hanya terisi untuk tenant "Belum Terpetakan" — bahan panel mutu
            // data. Tenant lain NULL supaya barisnya tidak terpecah per ejaan.
            $t->string('unit_kerja_raw', 255)->nullable();
            $t->string('model', 100);
            $t->string('purpose', 20);

            $t->unsignedInteger('calls');
            $t->unsignedInteger('error_calls');
            $t->unsignedInteger('turns');
            $t->unsignedInteger('unpriced_calls');
            $t->unsignedBigInteger('input_tokens');
            $t->unsignedBigInteger('output_tokens');
            $t->unsignedBigInteger('cache_write_tokens');
            $t->unsignedBigInteger('cache_write_5m_tokens');
            $t->unsignedBigInteger('cache_write_1h_tokens');
            $t->unsignedBigInteger('cache_read_tokens');
            $t->decimal('cost_usd', 20, 10);
            $t->decimal('cache_savings_usd', 20, 10);
            $t->timestamp('built_at');

            $t->index(['tanggal', 'tenant_id']);
            $t->index(['tenant_id', 'tanggal']);
        });

        Schema::create('chatbot_usage_rollup_days', function (Blueprint $t) {
            $t->date('tanggal')->primary();
            $t->unsignedInteger('rows');
            $t->unsignedInteger('calls');
            $t->decimal('cost_usd', 20, 10);
            $t->timestamp('built_at');
        });

        Schema::create('chatbot_usage_turns', function (Blueprint $t) {
            $t->id();
            $t->uuid('turn_id')->unique();
            $t->date('tanggal');   // tanggal WIB panggilan pertamanya
            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->restrictOnDelete();
            $t->string('tenant_path', 255);
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedInteger('calls')->default(0);
            $t->unsignedInteger('error_calls')->default(0);
            $t->unsignedBigInteger('input_tokens')->default(0);
            $t->unsignedBigInteger('output_tokens')->default(0);
            $t->unsignedBigInteger('cache_write_tokens')->default(0);
            $t->unsignedBigInteger('cache_read_tokens')->default(0);
            $t->decimal('cost_usd', 20, 10)->default(0);
            $t->timestamp('started_at');
            $t->timestamp('last_call_at');

            // Pertanyaan hari ini per tenant (dibaca langsung, belum diringkas).
            $t->index(['tanggal', 'tenant_id', 'tenant_path', 'cost_usd'], 'chatbot_usage_turns_cover');
            // p95 dan termahal: rentang BIAYA yang sempit (satu ember), lalu
            // disaring tanggal dan jalur — seluruhnya dari indeks.
            $t->index(['cost_usd', 'tanggal', 'tenant_id', 'tenant_path'], 'chatbot_usage_turns_cost');
            $t->index(['user_id', 'tanggal']);
        });

        Schema::create('chatbot_usage_daily_questions', function (Blueprint $t) {
            $t->id();
            $t->date('tanggal');
            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->restrictOnDelete();
            $t->string('tenant_path', 255);
            $t->unsignedInteger('questions');
            $t->decimal('cost_usd', 20, 10);
            // {nomor ember: jumlah pertanyaan} — lihat App\Services\Usage\CostBuckets.
            $t->json('histogram');

            $t->index(['tanggal', 'tenant_id']);
        });

        Schema::create('chatbot_usage_period_totals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->cascadeOnDelete();
            $t->char('periode', 7);   // YYYY-MM (WIB)
            $t->decimal('direct_cost_usd', 20, 10)->default(0);
            $t->decimal('subtree_cost_usd', 20, 10)->default(0);
            $t->unsignedInteger('direct_calls')->default(0);
            $t->timestamp('updated_at')->nullable();

            $t->unique(['tenant_id', 'periode']);
            $t->index('periode');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_usage_daily_questions');
        Schema::dropIfExists('chatbot_usage_period_totals');
        Schema::dropIfExists('chatbot_usage_turns');
        Schema::dropIfExists('chatbot_usage_rollup_days');
        Schema::dropIfExists('chatbot_usage_daily');
    }
};
