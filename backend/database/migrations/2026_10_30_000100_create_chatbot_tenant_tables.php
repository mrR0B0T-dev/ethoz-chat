<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hierarki unit organisasi (Group → Department) untuk atribusi biaya.
 *
 * `path` adalah jalur termaterialisasi berisi id leluhur hingga dirinya
 * sendiri ("/1/4/9/"), supaya pertanyaan "seluruh subtree group 4" cukup satu
 * LIKE '%/4/%' tanpa rekursi. Jalur dihitung ulang oleh model ChatbotTenant
 * setiap kali induknya berubah.
 *
 * `unit_kerja` di data HR adalah teks bebas: "Finance & Accounting" dan
 * "Finance and Accounting" adalah unit yang sama. chatbot_tenant_aliases
 * memetakan setiap ejaan ke satu tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_tenants', function (Blueprint $t) {
            $t->id();
            $t->string('kode', 50)->unique();
            $t->string('nama', 150);
            $t->string('tipe', 20);   // group | department | sistem (lihat 2026_10_31_000000)
            $t->foreignId('parent_id')->nullable()->constrained('chatbot_tenants')->restrictOnDelete();
            $t->string('path', 255)->default('')->index();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('chatbot_tenant_aliases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained('chatbot_tenants')->cascadeOnDelete();
            $t->string('unit_kerja_value')->unique();
            $t->timestamps();
        });

        // Dua tenant sistem — harus ada sebelum panggilan pertama dicatat:
        //   PLATFORM          panggilan latar yang tidak dipicu pegawai
        //   BELUM-TERPETAKAN  pegawai yang unit kerjanya belum punya alias
        // Kodenya dibaca ChatbotTenant::PLATFORM dan ChatbotTenant::UNMAPPED.
        $now = now();

        foreach ([['PLATFORM', 'Platform / Sistem'], ['BELUM-TERPETAKAN', 'Belum Terpetakan']] as [$kode, $nama]) {
            $id = DB::table('chatbot_tenants')->insertGetId([
                'kode' => $kode,
                'nama' => $nama,
                'tipe' => 'sistem',
                'path' => '',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('chatbot_tenants')->where('id', $id)->update(['path' => "/{$id}/"]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_tenant_aliases');
        Schema::dropIfExists('chatbot_tenants');
    }
};
