<?php

namespace Tests\Feature;

use App\Models\ChatbotConversation;
use App\Models\ChatbotMessage;
use App\Models\ChatbotTenant;
use App\Services\Usage\CallContext;
use App\Services\Usage\CostBuckets;
use App\Services\Usage\Money;
use App\Services\Usage\UsageFilter;
use App\Services\Usage\UsagePurpose;
use App\Services\Usage\UsageReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsUsageLedger;
use Tests\TestCase;

/**
 * Angka dasbor: subtree, alokasi biaya bersama, kurs, dan ringkasan harian.
 */
class UsageReportTest extends TestCase
{
    use BuildsUsageLedger;
    use RefreshDatabase;

    protected ChatbotTenant $fin;

    protected ChatbotTenant $fa;

    protected ChatbotTenant $tax;

    protected ChatbotTenant $ops;

    protected function setUp(): void
    {
        parent::setUp();

        // 20 Oktober 2026, 10.00 WIB.
        Carbon::setTestNow('2026-10-20 03:00:00');
        $this->priceModel();

        // Dua Group; FIN punya dua Department.
        $this->fin = $this->tenant('FIN');
        $this->fa = $this->tenant('FA', $this->fin);
        $this->tax = $this->tenant('TAX', $this->fin);
        $this->ops = $this->tenant('OPS');

        $this->alias('Finance Group', $this->fin);
        $this->alias('Finance & Accounting', $this->fa);
        $this->alias('Tax', $this->tax);
        $this->alias('Operations', $this->ops);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function report(array $query = []): array
    {
        return app(UsageReport::class)->build(UsageFilter::fromRequest(request()->duplicate($query)));
    }

    /** @return array<string, array<string, mixed>> */
    protected function rows(array $query = []): array
    {
        return collect($this->report($query)['tree']['rows'])->keyBy('kode')->all();
    }

    protected function seedOrg(): void
    {
        $this->record($this->employee('Finance Group'), input: 100_000);           // FIN langsung  $0,10
        $this->record($this->employee('Finance & Accounting'), input: 200_000);    // FA            $0,20
        $this->record($this->employee('Tax'), input: 300_000);                     // TAX           $0,30
        $this->record($this->employee('Operations'), input: 400_000);              // OPS           $0,40
    }

    public function test_kriteria_7_subtree_group_sama_dengan_langsung_ditambah_semua_keturunan(): void
    {
        $this->seedOrg();
        $rows = $this->rows();

        $this->assertMoney('0.1', $rows['FIN']['direct']);
        $this->assertMoney('0.6', $rows['FIN']['subtree']);
        $this->assertSame(
            Money::of($rows['FIN']['subtree']),
            Money::sum([$rows['FIN']['direct'], $rows['FA']['subtree'], $rows['TAX']['subtree']]),
        );
        $this->assertMoney('0.4', $rows['OPS']['subtree']);
        $this->assertMoney('1.0', $this->report()['tree']['total']);

        // Urutan depth-first: Group tepat sebelum Department-nya.
        $order = array_column($this->report()['tree']['rows'], 'kode');
        $this->assertLessThan(array_search('FA', $order), array_search('FIN', $order));
        $this->assertLessThan(array_search('TAX', $order), array_search('FIN', $order));
    }

    public function test_subtree_tenant_sebagai_penyaring(): void
    {
        $this->seedOrg();
        $report = $this->report(['tenant' => $this->fin->id]);

        $this->assertMoney('0.6', $report['headline']['cost']);
        // Anak diurutkan menurut biaya subtree, terbesar dulu.
        $this->assertSame(['FIN', 'TAX', 'FA'], array_column($report['tree']['rows'], 'kode'));
    }

    public function test_kriteria_8_clustering_di_platform_lalu_dialokasikan_sebanding_tanpa_mengubah_total(): void
    {
        $this->seedOrg();
        // Clustering terjadwal tanpa pegawai: $0,05.
        $this->record(null, input: 50_000, purpose: UsagePurpose::Clustering);

        $terpisah = $this->report();
        $rows = collect($terpisah['tree']['rows'])->keyBy('kode');

        $this->assertMoney('0.05', $rows[ChatbotTenant::PLATFORM]['direct']);
        $this->assertMoney('1.05', $terpisah['headline']['cost']);

        $dialokasikan = $this->report(['biaya_bersama' => 'dialokasikan']);
        $alloc = collect($dialokasikan['tree']['rows'])->keyBy('kode');

        // Total keseluruhan tidak berubah, persis.
        $this->assertSame(Money::of($terpisah['headline']['cost']), Money::of($dialokasikan['headline']['cost']));
        $this->assertSame(Money::of($terpisah['tree']['total']), Money::of($dialokasikan['tree']['total']));

        // Platform habis dibagi; tiap tenant mendapat 5% dari biaya langsungnya ($0,05 / $1,00).
        $this->assertMoney('0', $alloc[ChatbotTenant::PLATFORM]['direct']);
        $this->assertMoney('0.105', $alloc['FIN']['direct']);
        $this->assertMoney('0.21', $alloc['FA']['direct']);
        $this->assertMoney('0.315', $alloc['TAX']['direct']);
        $this->assertMoney('0.42', $alloc['OPS']['direct']);
        $this->assertMoney('1.05', Money::sum([$alloc['FIN']['subtree'], $alloc['OPS']['subtree']]));
    }

    public function test_alokasi_tetap_tepat_untuk_pembagian_tak_habis(): void
    {
        foreach (['Finance Group', 'Tax', 'Operations'] as $unit) {
            $this->record($this->employee($unit), input: 100_000);   // tiga tenant sama besar
        }

        $this->record(null, input: 100_000, purpose: UsagePurpose::Clustering);   // $0,10 / 3

        $rows = collect($this->report(['biaya_bersama' => 'dialokasikan'])['tree']['rows'])->keyBy('kode');
        $shares = [$rows['FIN']['direct'], $rows['TAX']['direct'], $rows['OPS']['direct']];

        // 0,1333333333 + 0,1333333333 + 0,1333333334 = 0,4 — tidak ada satuan yang hilang.
        $this->assertSame('0.4000000000', Money::sum($shares));
        $this->assertMoney('0.4', Money::sum([$rows['FIN']['subtree'], $rows['OPS']['subtree']]));
    }

    public function test_rupiah_memakai_kurs_bulan_masing_masing_dan_menandai_yang_sementara(): void
    {
        $user = $this->employee('Tax');
        $this->record($user, input: 1_000_000, at: CarbonImmutable::parse('2026-09-15 03:00:00', 'UTC'));
        $this->record($user, input: 1_000_000);
        DB::table('chatbot_fx_rates')->insert(['periode' => '2026-09', 'usd_to_idr' => '16000.0000', 'created_at' => now(), 'updated_at' => now()]);

        $report = $this->report(['dari' => '2026-09-01', 'sampai' => '2026-10-31', 'mata_uang' => 'IDR']);

        // September dengan kursnya sendiri; Oktober belum punya kurs → kurs terbaru (September), sementara.
        $this->assertSame('IDR', $report['currency']);
        $this->assertMoney('32000', $report['headline']['cost']);
        $this->assertSame(['2026-10' => '2026-09'], $report['fx']['provisional']);

        DB::table('chatbot_fx_rates')->insert(['periode' => '2026-10', 'usd_to_idr' => '16500.0000', 'created_at' => now(), 'updated_at' => now()]);
        $report = $this->report(['dari' => '2026-09-01', 'sampai' => '2026-10-31', 'mata_uang' => 'IDR']);

        $this->assertMoney('32500', $report['headline']['cost']);
        $this->assertSame([], $report['fx']['provisional']);
    }

    public function test_tanpa_kurs_sama_sekali_rupiah_jatuh_ke_usd(): void
    {
        $this->record($this->employee('Tax'));

        $report = $this->report(['mata_uang' => 'IDR']);

        $this->assertSame('USD', $report['currency']);
        $this->assertTrue($report['currencyFallback']);
    }

    public function test_ringkasan_harian_aman_diulang_dan_dasbor_membaca_buku_besar_hanya_untuk_hari_ini(): void
    {
        $user = $this->employee('Tax');
        $this->record($user, input: 300_000, at: CarbonImmutable::parse('2026-10-18 03:00:00', 'UTC'));
        $this->record($user, input: 200_000, at: CarbonImmutable::parse('2026-10-19 03:00:00', 'UTC'));
        $this->record($user, input: 100_000);   // hari ini

        // Belum diringkas: hari lampau dibaca dari buku besar dan ditandai.
        $this->assertSame(['2026-10-01', '2026-10-02'], array_slice($this->report()['quality']['stale_days'], 0, 2));
        $this->assertMoney('0.6', $this->report()['headline']['cost']);

        $this->artisan('chatbot:usage-rollup', ['--from' => '2026-10-01'])->assertSuccessful();
        $this->artisan('chatbot:usage-rollup', ['--from' => '2026-10-01'])->assertSuccessful();   // diulang

        $this->assertSame(2, DB::table('chatbot_usage_daily')->count());
        $this->assertSame(19, DB::table('chatbot_usage_rollup_days')->count());   // 1–19 Okt, termasuk hari kosong

        $ledgerQueries = [];
        DB::listen(function ($query) use (&$ledgerQueries) {
            if (str_contains($query->sql, 'from "chatbot_usage_ledger"') && str_contains($query->sql, 'created_at')) {
                $ledgerQueries[] = $query->bindings;
            }
        });

        $report = $this->report();
        $this->assertMoney('0.6', $report['headline']['cost']);
        $this->assertSame([], $report['quality']['stale_days']);

        // Setiap kueri buku besar dibatasi hari ini (mulai 00.00 WIB = 17.00 UTC kemarin).
        $this->assertNotEmpty($ledgerQueries);
        foreach ($ledgerQueries as $bindings) {
            $this->assertSame('2026-10-19 17:00:00', $bindings[0]);
        }
    }

    public function test_kriteria_5_pembersihan_log_percakapan_tidak_menyentuh_buku_besar_dan_ringkasan(): void
    {
        $user = $this->employee('Tax');
        $conversation = ChatbotConversation::create(['user_id' => $user->id, 'title' => 'Cuti']);
        $question = $conversation->messages()->create(['role' => 'user', 'content' => 'Berapa hak cuti?']);
        $turn = CallContext::turn($user, $conversation->id, $question->id);

        $this->record($user, input: 300_000, turn: $turn, at: CarbonImmutable::parse('2026-10-18 03:00:00', 'UTC'));
        $this->artisan('chatbot:usage-rollup', ['--from' => '2026-10-18'])->assertSuccessful();

        // Yang dilakukan pembersihan log: menghapus percakapan lama beserta pesannya.
        ChatbotMessage::query()->delete();
        ChatbotConversation::query()->delete();

        $row = DB::table('chatbot_usage_ledger')->sole();
        $this->assertNull($row->message_id);
        $this->assertNull($row->conversation_id);
        $this->assertMoney('0.3', $row->cost_usd);
        $this->assertSame(1, DB::table('chatbot_usage_daily')->count());
        $this->assertSame(1, DB::table('chatbot_usage_turns')->count());
        $this->assertMoney('0.3', $this->report()['headline']['cost']);
    }

    public function test_p95_dan_pertanyaan_termahal(): void
    {
        $user = $this->employee('Tax');

        foreach (range(1, 20) as $n) {
            $this->record($user, input: $n * 10_000);   // $0,01 … $0,20
        }

        // Satu pertanyaan dengan lima putaran alat.
        $loop = CallContext::turn($user);
        foreach (range(1, 5) as $i) {
            $this->record($user, input: 200_000, purpose: UsagePurpose::ToolRound, turn: $loop);
        }

        $report = $this->report();

        $this->assertSame(21, $report['headline']['questions']);
        // Nearest-rank: indeks floor(0,95×20) = 19 dari 21 nilai terurut → $0,20.
        $this->assertMoney('0.2', $report['headline']['p95']);
        $this->assertSame($loop->turnId, $report['topTurns'][0]['turn_id']);
        $this->assertMoney('1.0', $report['topTurns'][0]['cost']);
        $this->assertSame(['Pemanggilan alat' => 5], $report['topTurns'][0]['mix']);
    }

    public function test_p95_dan_termahal_tepat_dari_sebaran_ringkasan_ditambah_hari_ini(): void
    {
        $user = $this->employee('Tax');
        $tokens = [];

        // 40 pertanyaan di hari-hari lampau (akan diringkas) + 7 hari ini.
        foreach (range(1, 40) as $i) {
            $n = ($i * 7919) % 900_000 + 1_000;
            $tokens[] = $n;
            $this->record($user, input: $n, at: CarbonImmutable::parse('2026-10-1'.($i % 9).' 03:00:00', 'UTC'));
        }

        foreach (range(1, 7) as $i) {
            $tokens[] = $i * 50_000;
            $this->record($user, input: $i * 50_000);
        }

        $this->artisan('chatbot:usage-rollup', ['--from' => '2026-10-01'])->assertSuccessful();
        $this->assertSame(40, (int) DB::table('chatbot_usage_daily_questions')->sum('questions'));

        // Jawaban pembanding: urutkan semuanya. Tarif uji $1 per juta token input.
        sort($tokens);
        $p95 = $tokens[(int) floor(0.95 * (count($tokens) - 1))];

        $report = $this->report();

        $this->assertSame(47, $report['headline']['questions']);
        $this->assertMoney(bcdiv((string) $p95, '1000000', 10), $report['headline']['p95']);
        $this->assertMoney(bcdiv((string) end($tokens), '1000000', 10), $report['topTurns'][0]['cost']);
        $this->assertCount(10, $report['topTurns']);
        $this->assertSame(
            array_map(fn ($n) => bcdiv((string) $n, '1000000', 10), array_slice(array_reverse($tokens), 0, 10)),
            array_map(fn ($t) => Money::of($t['cost']), $report['topTurns']),
        );
    }

    public function test_batas_ember_biaya_konsisten_dengan_pengelompokannya(): void
    {
        $bounds = CostBuckets::bounds();

        $this->assertSame('0.0000000000', $bounds[0]);
        $this->assertSame('0.0000001000', $bounds[1]);

        foreach (array_keys(array_slice($bounds, 0, -1)) as $b) {
            $this->assertSame($b, CostBuckets::of($bounds[$b]));
            // Satu satuan di bawah batas atas masih di ember yang sama.
            $this->assertSame($b, CostBuckets::of(Money::sub($bounds[$b + 1], '0.0000000001')));
        }

        $this->assertSame(count($bounds) - 1, CostBuckets::of('99999999.0000000000'));
    }

    public function test_rincian_per_tujuan_memperlihatkan_porsi_putaran_alat_dan_rerank(): void
    {
        $user = $this->employee('Tax');
        $turn = CallContext::turn($user);
        $this->record($user, input: 600_000, purpose: UsagePurpose::ToolRound, turn: $turn);
        $this->record($user, input: 300_000, purpose: UsagePurpose::Jawaban, turn: $turn);
        $this->record($user, input: 100_000, purpose: UsagePurpose::Rerank, turn: $turn);

        $purposes = collect($this->report()['purposes'])->keyBy('key');

        $this->assertSame('60.0', $purposes['tool_round']['share']);
        $this->assertSame('10.0', $purposes['rerank']['share']);
        $this->assertSame('Pemanggilan alat', $purposes['tool_round']['label']);
    }
}
