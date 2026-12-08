<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tarif model berversi dan kurs USD→IDR per bulan.
 *
 * Tarif tidak pernah ditimpa: perubahan harga adalah baris BARU dengan
 * `effective_from` baru. Setiap baris buku besar menyimpan price_id tarif
 * yang dipakai saat panggilan terjadi, jadi biaya lama tidak ikut berubah.
 *
 * Semua angka uang DECIMAL — dihitung dengan bcmath, tidak pernah float.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_model_prices', function (Blueprint $t) {
            $t->id();
            $t->string('model', 100);
            $t->timestamp('effective_from');   // UTC

            // USD per 1 juta token.
            $t->decimal('input_per_mtok', 12, 6);
            $t->decimal('output_per_mtok', 12, 6);
            $t->decimal('cache_write_5m_per_mtok', 12, 6);
            $t->decimal('cache_write_1h_per_mtok', 12, 6);
            $t->decimal('cache_read_per_mtok', 12, 6);

            // Harga berjenjang menurut panjang prompt (mis. Haiku 5.5 di atas
            // 100.000 token). Panjang prompt = seluruh token masukan, termasuk
            // tulis dan baca cache; di atas ambang, SEMUA kategori memakai
            // tarif jenjang.
            $t->unsignedInteger('tier_threshold_tokens')->nullable();
            $t->decimal('tier_input_per_mtok', 12, 6)->nullable();
            $t->decimal('tier_output_per_mtok', 12, 6)->nullable();
            $t->decimal('tier_cache_write_5m_per_mtok', 12, 6)->nullable();
            $t->decimal('tier_cache_write_1h_per_mtok', 12, 6)->nullable();
            $t->decimal('tier_cache_read_per_mtok', 12, 6)->nullable();

            $t->string('source', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['model', 'effective_from']);
        });

        Schema::create('chatbot_fx_rates', function (Blueprint $t) {
            $t->id();
            $t->char('periode', 7)->unique();   // YYYY-MM
            $t->decimal('usd_to_idr', 14, 4);
            $t->string('source', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // Tarif resmi model yang dipakai saat ini, dari
        // https://platform.claude.com/docs/en/about-claude/pricing (dibaca
        // 2026-10-30). ID bertanggal (claude-haiku-4-5-20251001) memakai baris
        // tanpa tanggalnya — lihat App\Services\Usage\PriceBook.
        $source = 'platform.claude.com/docs/en/about-claude/pricing (dibaca 2026-10-30)';
        $now = now();
        $base = ['effective_from' => '2026-01-01 00:00:00', 'source' => $source, 'created_at' => $now, 'updated_at' => $now];
        $noTier = [
            'tier_threshold_tokens' => null, 'tier_input_per_mtok' => null, 'tier_output_per_mtok' => null,
            'tier_cache_write_5m_per_mtok' => null, 'tier_cache_write_1h_per_mtok' => null, 'tier_cache_read_per_mtok' => null,
        ];

        DB::table('chatbot_model_prices')->insert([
            // Model penjawab (ANTHROPIC_MODEL).
            $base + $noTier + [
                'model' => 'claude-sonnet-5',
                'input_per_mtok' => '2.000000', 'output_per_mtok' => '10.000000',
                'cache_write_5m_per_mtok' => '2.500000', 'cache_write_1h_per_mtok' => '4.000000',
                'cache_read_per_mtok' => '0.200000',
            ],
            // Model penulis ulang (ANTHROPIC_REWRITE_MODEL) dan model cadangan
            // anggaran. Satu-satunya yang berjenjang: prompt > 100.000 token.
            $base + [
                'model' => 'claude-haiku-5-5',
                'input_per_mtok' => '0.100000', 'output_per_mtok' => '0.500000',
                'cache_write_5m_per_mtok' => '0.125000', 'cache_write_1h_per_mtok' => '0.200000',
                'cache_read_per_mtok' => '0.010000',
                'tier_threshold_tokens' => 100000,
                'tier_input_per_mtok' => '0.500000', 'tier_output_per_mtok' => '2.500000',
                'tier_cache_write_5m_per_mtok' => '0.625000', 'tier_cache_write_1h_per_mtok' => '1.000000',
                'tier_cache_read_per_mtok' => '0.050000',
            ],
            // Bawaan ANTHROPIC_MODEL di config (claude-haiku-4-5-20251001).
            $base + $noTier + [
                'model' => 'claude-haiku-4-5',
                'input_per_mtok' => '1.000000', 'output_per_mtok' => '5.000000',
                'cache_write_5m_per_mtok' => '1.250000', 'cache_write_1h_per_mtok' => '2.000000',
                'cache_read_per_mtok' => '0.100000',
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_fx_rates');
        Schema::dropIfExists('chatbot_model_prices');
    }
};
