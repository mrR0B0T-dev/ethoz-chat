<?php

namespace Tests\Feature;

use App\Services\Usage\Money;
use App\Services\Usage\PriceBook;
use App\Services\Usage\TokenUsage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsUsageLedger;
use Tests\TestCase;

/**
 * Tarif berversi: biaya dihitung SEKALI dengan tarif yang berlaku saat
 * panggilan, dengan bcmath, dan tidak pernah dihitung ulang.
 */
class UsagePricingTest extends TestCase
{
    use BuildsUsageLedger;
    use RefreshDatabase;

    public function test_kriteria_4_perubahan_tarif_tidak_mengubah_biaya_sebelum_tanggal_berlakunya(): void
    {
        $this->priceModel(from: '2026-01-01');
        $user = $this->employee(null);

        $before = $this->record($user, input: 1_000_000, at: CarbonImmutable::parse('2026-10-14 23:59:59', 'UTC'));

        // Harga naik dua kali lipat sejak 15 Oktober.
        $this->priceModel(from: '2026-10-15', rates: ['input_per_mtok' => '2.000000']);
        $after = $this->record($user, input: 1_000_000, at: CarbonImmutable::parse('2026-10-15 00:00:00', 'UTC'));

        $rows = DB::table('chatbot_usage_ledger')->whereIn('id', [$before, $after])->orderBy('id')->get();

        $this->assertMoney('1', $rows[0]->cost_usd);
        $this->assertMoney('2', $rows[1]->cost_usd);
        $this->assertNotSame($rows[0]->price_id, $rows[1]->price_id);
    }

    public function test_haiku_5_5_berjenjang_menurut_panjang_prompt_termasuk_cache(): void
    {
        $book = app(PriceBook::class);
        $price = $book->find('claude-haiku-5-5', CarbonImmutable::parse('2026-10-30'));

        // Tepat 100.000 token prompt: tarif dasar.
        $at = $book->cost($price, new TokenUsage(input: 100_000, output: 1_000));
        $this->assertMoney('0.0105', $at['cost']);           // 100k×0,10 + 1k×0,50
        $this->assertFalse($at['tier']);

        // 60k input + 50k baca cache = 110k > 100k: SEMUA kategori tarif jenjang.
        $over = $book->cost($price, new TokenUsage(input: 60_000, output: 1_000, cacheRead: 50_000));
        $this->assertTrue($over['tier']);
        $this->assertMoney('0.0350', $over['cost']);         // 60k×0,50 + 1k×2,50 + 50k×0,05
    }

    public function test_tulis_cache_5_menit_dan_1_jam_dihargai_berbeda(): void
    {
        $this->priceModel();
        $book = app(PriceBook::class);
        $price = $book->find(self::MODEL, CarbonImmutable::now());

        $usage = TokenUsage::fromApi([
            'input_tokens' => 0,
            'cache_creation_input_tokens' => 1_000_000,
            'cache_creation' => ['ephemeral_5m_input_tokens' => 600_000, 'ephemeral_1h_input_tokens' => 400_000],
            'cache_read_input_tokens' => 2_000_000,
        ]);

        $cost = $book->cost($price, $usage);

        // 600k×1,25 + 400k×2 + 2jt×0,10 = 0,75 + 0,80 + 0,20.
        $this->assertMoney('1.75', $cost['cost']);
        // Seharga input penuh 3jt×1 = 3,00 − 1,75 = 1,25 dihemat.
        $this->assertMoney('1.25', $cost['savings']);
    }

    public function test_tanpa_rincian_ttl_tulis_cache_dianggap_5_menit(): void
    {
        $usage = TokenUsage::fromApi(['cache_creation_input_tokens' => 1234]);

        $this->assertSame(1234, $usage->cacheWrite5m);
        $this->assertSame(0, $usage->cacheWrite1h);
    }

    public function test_uang_dihitung_tepat_tanpa_float(): void
    {
        $this->priceModel(rates: ['input_per_mtok' => '3.000000']);
        $user = $this->employee(null);

        // 0,1 + 0,2 dengan float = 0,30000000000000004; di sini harus tepat.
        foreach ([33_333, 33_333, 33_334] as $tokens) {
            $this->record($user, input: $tokens);
        }

        $this->assertSame(
            ['0.0999990000', '0.0999990000', '0.1000020000'],
            DB::table('chatbot_usage_ledger')->orderBy('id')->pluck('cost_usd')->map(fn ($c) => Money::of($c))->all(),
        );
        $this->assertMoney('0.3000000000', DB::table('chatbot_usage_turns')->selectRaw('SUM(cost_usd) as c')->value('c'));
        $this->assertSame('0.30', Money::round(Money::add('0.1', '0.2'), 2));
    }

    public function test_pembulatan_half_up_dan_format_indonesia(): void
    {
        $this->assertSame('0.0000000002', Money::round('0.00000000015', 10));
        $this->assertSame('-1.24', Money::round('-1.235', 2));
        $this->assertSame('1.234.567,89', Money::format('1234567.885', 2));
        $this->assertSame('16.250', Money::format('16250', 0));
    }
}
