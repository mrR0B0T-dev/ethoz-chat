<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anggaran bulanan per tenant dan peringatan ambangnya.
 *
 * Pemakaian sebuah tenant mencakup SELURUH subtree-nya. Mode:
 *   alert_only  hanya peringatan (bawaan)
 *   downgrade   setelah anggaran habis, panggilan penjawab tenant itu dialihkan
 *               ke model cadangan sampai akhir periode
 *   block       setelah anggaran habis, pegawai menerima pesan baku — hanya
 *               bila dipilih secara eksplisit
 *
 * Kunci unik chatbot_budget_alerts (tenant, periode, ambang) yang menjamin
 * peringatan terkirim SEKALI per ambang per periode, berapa pun banyaknya
 * permintaan yang melewatinya bersamaan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_tenant_budgets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->cascadeOnDelete();
            $t->char('periode', 7);   // YYYY-MM (WIB)
            $t->decimal('limit_usd', 14, 4);
            $t->json('thresholds');   // persen, mis. [80, 100]
            $t->enum('mode', ['alert_only', 'downgrade', 'block'])->default('alert_only');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['tenant_id', 'periode']);
            $t->index('periode');
        });

        Schema::create('chatbot_budget_alerts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->cascadeOnDelete();
            $t->char('periode', 7);
            $t->unsignedSmallInteger('threshold');
            $t->decimal('consumed_usd', 20, 10);
            $t->decimal('limit_usd', 14, 4);
            $t->json('recipients')->nullable();
            $t->timestamp('notified_at')->nullable();
            $t->timestamp('created_at');

            $t->unique(['tenant_id', 'periode', 'threshold']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_budget_alerts');
        Schema::dropIfExists('chatbot_tenant_budgets');
    }
};
