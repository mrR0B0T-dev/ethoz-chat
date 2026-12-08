<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tutup periode, rekonsiliasi dengan Anthropic, dan jejak audit.
 *
 * Bulan yang ditutup menampilkan snapshot di chatbot_usage_period_lines —
 * angka per tenant, struktur organisasinya, dan kursnya saat ditutup — supaya
 * angka yang sudah dilaporkan tidak bergeser lagi. Membuka kembali menghapus
 * snapshot dan tercatat di chatbot_usage_audit_log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_usage_periods', function (Blueprint $t) {
            $t->id();
            $t->char('periode', 7)->unique();
            $t->string('status', 10);   // closed | open
            $t->decimal('usd_to_idr', 14, 4)->nullable();
            $t->decimal('total_cost_usd', 20, 10)->default(0);
            $t->decimal('platform_cost_usd', 20, 10)->default(0);
            $t->timestamp('closed_at')->nullable();
            $t->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reopened_at')->nullable();
            $t->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('chatbot_usage_period_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('period_id')->constrained('chatbot_usage_periods')->cascadeOnDelete();
            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->restrictOnDelete();

            // Keadaan tenant saat ditutup — struktur yang ditampilkan.
            $t->string('kode', 50);
            $t->string('nama', 150);
            $t->string('tipe', 20);
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('path', 255);

            $t->decimal('direct_cost_usd', 20, 10);
            $t->decimal('subtree_cost_usd', 20, 10);
            $t->decimal('allocated_usd', 20, 10);           // bagian biaya platform, langsung
            $t->decimal('allocated_subtree_usd', 20, 10);   // bagian biaya platform, subtree
            $t->decimal('cache_savings_usd', 20, 10);
            $t->unsignedInteger('calls');
            $t->unsignedInteger('subtree_calls');
            $t->unsignedInteger('questions');
            $t->unsignedInteger('subtree_questions');
            $t->unsignedBigInteger('input_tokens');
            $t->unsignedBigInteger('output_tokens');
            $t->unsignedBigInteger('cache_write_tokens');
            $t->unsignedBigInteger('cache_read_tokens');

            $t->unique(['period_id', 'tenant_id']);
        });

        Schema::create('chatbot_usage_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->char('periode', 7);
            $t->string('source', 20);   // admin_api | manual
            $t->decimal('anthropic_total_usd', 20, 10);
            $t->decimal('ledger_total_usd', 20, 10);
            // Jendela pembanding dalam UTC — laporan Anthropic berbasis hari UTC.
            $t->timestamp('window_start');
            $t->timestamp('window_end');
            $t->json('details')->nullable();
            $t->string('note', 255)->nullable();
            $t->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('fetched_at');
            $t->timestamps();

            $t->unique(['periode', 'source']);
        });

        Schema::create('chatbot_usage_audit_log', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('action', 60);
            $t->string('subject', 120)->nullable();
            $t->json('details')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at');

            $t->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_usage_audit_log');
        Schema::dropIfExists('chatbot_usage_reconciliations');
        Schema::dropIfExists('chatbot_usage_period_lines');
        Schema::dropIfExists('chatbot_usage_periods');
    }
};
