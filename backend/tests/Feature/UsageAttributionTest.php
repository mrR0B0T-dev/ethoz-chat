<?php

namespace Tests\Feature;

use App\Models\ChatbotTenant;
use App\Models\ChatbotTenantAlias;
use App\Services\Usage\PeriodCloser;
use App\Services\Usage\UsageFilter;
use App\Services\Usage\UsagePurpose;
use App\Services\Usage\UsageReport;
use App\Services\Usage\UsageRollup;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsUsageLedger;
use Tests\TestCase;

/**
 * Atribusi dibekukan SAAT panggilan: pegawai yang pindah unit dan unit yang
 * pindah induk tidak menyeret riwayatnya. Satu-satunya pengecualian adalah
 * backfill "Belum Terpetakan".
 */
class UsageAttributionTest extends TestCase
{
    use BuildsUsageLedger;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-20 03:00:00');
        $this->priceModel();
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

    /** @return array<string, array<string, mixed>> baris pohon menurut kode */
    protected function tree(array $query = []): array
    {
        return collect($this->report($query)['tree']['rows'])->keyBy('kode')->all();
    }

    // ── Hierarki ─────────────────────────────────────────────────

    public function test_jalur_dibuat_dan_dihitung_ulang_saat_department_pindah_group(): void
    {
        $fin = $this->tenant('FIN');
        $ops = $this->tenant('OPS');
        $fa = $this->tenant('FA', $fin);

        $this->assertSame([ChatbotTenant::GROUP, ChatbotTenant::DEPARTMENT], [$fin->tipe, $fa->tipe]);
        $this->assertSame("/{$fin->id}/{$fa->id}/", $fa->path);

        $fa->update(['parent_id' => $ops->id]);

        $this->assertSame("/{$ops->id}/{$fa->id}/", $fa->fresh()->path);
        $this->assertSame("/{$fin->id}/", $fin->fresh()->path);
    }

    public function test_struktur_hanya_dua_tingkat_group_lalu_department(): void
    {
        $fin = $this->tenant('FIN');
        $ops = $this->tenant('OPS');
        $fa = $this->tenant('FA', $fin);

        $rejected = [
            'Department tanpa Group' => fn () => ChatbotTenant::create(['kode' => 'X1', 'nama' => 'X1', 'tipe' => 'department']),
            'Department di bawah Department' => fn () => ChatbotTenant::create(['kode' => 'X2', 'nama' => 'X2', 'tipe' => 'department', 'parent_id' => $fa->id]),
            'Group di bawah Group' => fn () => ChatbotTenant::create(['kode' => 'X3', 'nama' => 'X3', 'tipe' => 'group', 'parent_id' => $fin->id]),
            'tipe lama' => fn () => ChatbotTenant::create(['kode' => 'X4', 'nama' => 'X4', 'tipe' => 'cabang', 'parent_id' => $fin->id]),
            'Group yang masih punya Department' => fn () => $fin->fresh()->update(['tipe' => 'department', 'parent_id' => $ops->id]),
            'Group dipindah ke bawah Department-nya' => fn () => $fin->fresh()->update(['parent_id' => $fa->id]),
        ];

        foreach ($rejected as $case => $attempt) {
            try {
                $attempt();
                $this->fail("Seharusnya ditolak: {$case}.");
            } catch (DomainException) {
                // Ditolak, seperti seharusnya.
            }
        }

        $this->assertSame(0, ChatbotTenant::whereIn('kode', ['X1', 'X2', 'X3', 'X4'])->count());
        $this->assertSame([ChatbotTenant::GROUP, null], [$fin->fresh()->tipe, $fin->fresh()->parent_id]);
    }

    public function test_urutan_tampilan_group_menurut_nama_lalu_department_nya(): void
    {
        $z = ChatbotTenant::create(['kode' => 'Z', 'nama' => 'Zeta Group', 'tipe' => 'group']);
        $a = ChatbotTenant::create(['kode' => 'A', 'nama' => 'Alpha Group', 'tipe' => 'group']);
        ChatbotTenant::create(['kode' => 'A2', 'nama' => 'Payroll', 'tipe' => 'department', 'parent_id' => $a->id]);
        ChatbotTenant::create(['kode' => 'Z1', 'nama' => 'Legal', 'tipe' => 'department', 'parent_id' => $z->id]);
        ChatbotTenant::create(['kode' => 'A1', 'nama' => 'HC Business Partner', 'tipe' => 'department', 'parent_id' => $a->id]);

        $this->assertSame(
            ['A', 'A1', 'A2', 'Z', 'Z1', ChatbotTenant::PLATFORM, ChatbotTenant::UNMAPPED],
            ChatbotTenant::inTreeOrder(ChatbotTenant::all())->pluck('kode')->all(),
        );
    }

    // ── Atribusi saat panggilan ──────────────────────────────────

    public function test_panggilan_latar_masuk_platform_dan_unit_tanpa_alias_masuk_belum_terpetakan(): void
    {
        $fin = $this->tenant('FIN', tipe: 'group');
        $this->alias('Finance & Accounting', $fin);

        $this->record(null, purpose: UsagePurpose::Clustering);
        $this->record($this->employee('Unit Baru Sekali'));
        $this->record($this->employee(null));
        $this->record($this->employee('  FINANCE   &  accounting ')); // ejaan berbeda, alias sama

        $byTenant = DB::table('chatbot_usage_ledger')->join('chatbot_tenants as t', 't.id', '=', 'chatbot_usage_ledger.tenant_id')
            ->pluck('t.kode', 'chatbot_usage_ledger.id')->values()->all();

        $this->assertSame([ChatbotTenant::PLATFORM, ChatbotTenant::UNMAPPED, ChatbotTenant::UNMAPPED, 'FIN'], $byTenant);
        $this->assertSame(
            [null, 'Unit Baru Sekali', null, 'FINANCE   &  accounting'],
            DB::table('chatbot_usage_ledger')->orderBy('id')->pluck('unit_kerja_raw')->all(),
        );
    }

    public function test_kriteria_3_pegawai_pindah_unit_biaya_lamanya_tetap_di_unit_lama(): void
    {
        $a = $this->tenant('UNIT-A');
        $b = $this->tenant('UNIT-B');
        $this->alias('Unit A', $a);
        $this->alias('Unit B', $b);
        $user = $this->employee('Unit A');

        $this->record($user, input: 300_000);           // $0,30 di A
        $user->update(['unit_kerja' => 'Unit B']);
        $this->record($user, input: 100_000);           // $0,10 di B

        $this->assertMoney('0.3', $this->ledgerCost($a));
        $this->assertMoney('0.1', $this->ledgerCost($b));

        $tree = $this->tree();
        $this->assertMoney('0.3', $tree['UNIT-A']['subtree']);
        $this->assertMoney('0.1', $tree['UNIT-B']['subtree']);
    }

    public function test_pindah_induk_tidak_menulis_ulang_riwayat(): void
    {
        $fin = $this->tenant('FIN', tipe: 'group');
        $ops = $this->tenant('OPS', tipe: 'group');
        $fa = $this->tenant('FA', $fin);
        $this->alias('Finance & Accounting', $fa);
        $user = $this->employee('Finance & Accounting');

        $this->record($user, input: 200_000);
        $before = DB::table('chatbot_usage_ledger')->value('tenant_path');

        $fa->update(['parent_id' => $ops->id]);
        $this->record($user, input: 500_000);

        // Baris lama tidak berubah; baris baru ikut struktur baru.
        $this->assertSame([$before, "/{$ops->id}/{$fa->id}/"], DB::table('chatbot_usage_ledger')->orderBy('id')->pluck('tenant_path')->all());

        // Biaya sebelum pindah tetap terhitung di subtree group lama.
        $tree = $this->tree();
        $this->assertMoney('0.2', $tree['FIN']['subtree']);
        $this->assertMoney('0.5', $tree['OPS']['subtree']);
        $this->assertMoney('0.7', $tree['FA']['direct']);
    }

    // ── Kriteria 6: Belum Terpetakan → alias → backfill ──────────

    public function test_kriteria_6_backfill_hanya_memindah_baris_belum_terpetakan_yang_kini_dipetakan(): void
    {
        $fin = $this->tenant('FIN', tipe: 'group');
        $legal = $this->tenant('LEGAL');
        $this->alias('Legal', $legal);

        $petakan = $this->employee('Treasury');
        $tetap = $this->employee('Unit Misterius');
        $terpetakan = $this->employee('Legal');

        // Kemarin (sudah diringkas) dan hari ini.
        $this->record($petakan, input: 400_000, at: CarbonImmutable::parse('2026-10-19 02:00:00', 'UTC'));
        $this->record($petakan, input: 100_000);
        $this->record($tetap, input: 250_000);
        $this->record($terpetakan, input: 50_000);
        $this->artisan('chatbot:usage-rollup')->assertSuccessful();

        $unmapped = ChatbotTenant::query()->where('kode', ChatbotTenant::UNMAPPED)->value('id');
        $this->assertMoney('0.75', $this->ledgerCost($unmapped));

        $this->alias('Treasury', $fin);
        $this->artisan('chatbot:usage-backfill')->assertSuccessful();

        // Hanya baris Treasury yang pindah; Unit Misterius tetap; Legal tidak disentuh.
        $this->assertMoney('0.5', $this->ledgerCost($fin));
        $this->assertMoney('0.25', $this->ledgerCost($unmapped));
        $this->assertMoney('0.05', $this->ledgerCost($legal));
        $this->assertSame(2, DB::table('chatbot_usage_ledger')->whereNotNull('backfilled_at')->count());

        // Ringkasan harian kemarin, ringkasan per pertanyaan, dan total periode ikut pindah.
        $this->assertMoney('0.4', DB::table('chatbot_usage_daily')->where('tenant_id', $fin->id)->selectRaw('SUM(cost_usd) as c')->value('c'));
        $this->assertSame(2, DB::table('chatbot_usage_turns')->where('tenant_id', $fin->id)->count());
        $this->assertMoney('0.5', DB::table('chatbot_usage_period_totals')->where(['tenant_id' => $fin->id, 'periode' => '2026-10'])->value('subtree_cost_usd'));
        $this->assertMoney('0.25', DB::table('chatbot_usage_period_totals')->where(['tenant_id' => $unmapped, 'periode' => '2026-10'])->value('direct_cost_usd'));
        $this->assertSame([], app(UsageRollup::class)->verifyTotals('2026-10'));

        // Diulang: tidak ada lagi yang pindah.
        $this->artisan('chatbot:usage-backfill')->expectsOutputToContain('Dipindahkan: 0 panggilan AI')->assertSuccessful();
    }

    public function test_backfill_melewati_bulan_yang_sudah_ditutup(): void
    {
        $fin = $this->tenant('FIN', tipe: 'group');
        $user = $this->employee('Treasury');

        $this->record($user, input: 300_000, at: CarbonImmutable::parse('2026-09-10 02:00:00', 'UTC'));
        $this->record($user, input: 100_000);
        DB::table('chatbot_fx_rates')->insert(['periode' => '2026-09', 'usd_to_idr' => '16000', 'created_at' => now(), 'updated_at' => now()]);
        app(PeriodCloser::class)->close('2026-09', null);

        $this->alias('Treasury', $fin);
        $this->artisan('chatbot:usage-backfill')->expectsOutputToContain('1 panggilan AI di bulan yang sudah ditutup tidak ikut dipindahkan')->assertSuccessful();

        $this->assertMoney('0.1', $this->ledgerCost($fin));
    }

    // ── Perintah artisan ─────────────────────────────────────────

    public function test_perintah_usage_unmapped_mendaftar_unit_kerja_tanpa_alias(): void
    {
        $fin = $this->tenant('FIN', tipe: 'group');
        $this->alias('Finance & Accounting', $fin);
        $this->employee('Finance & Accounting');
        $this->employee('Finance and Accounting');
        $this->employee('Finance and Accounting');
        $this->employee('Legal');

        $this->artisan('chatbot:usage-unmapped')
            ->expectsTable(['Unit kerja', 'Pegawai', 'Panggilan tercatat', 'Biaya tercatat (USD)'], [
                ['Finance and Accounting', 2, 0, '0,0000'],
                ['Legal', 1, 0, '0,0000'],
            ])
            ->assertSuccessful();
    }

    public function test_impor_membuat_group_dan_department_beserta_pemetaannya_lalu_memindah_group(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'tenant');
        file_put_contents($csv, "\xEF\xBB\xBFkode;nama;tipe;kode_induk;unit_kerja\n"
            ."FA;Finance & Accounting;department;FIN;Finance & Accounting|Finance and Accounting\n"
            ."FIN;Finance Group;group;;\n");

        $this->artisan('chatbot:import-tenants', ['file' => $csv])->assertSuccessful();

        $fin = ChatbotTenant::where('kode', 'FIN')->firstOrFail();
        $fa = ChatbotTenant::where('kode', 'FA')->firstOrFail();
        $this->assertSame([ChatbotTenant::GROUP, ChatbotTenant::DEPARTMENT], [$fin->tipe, $fa->tipe]);
        $this->assertSame("/{$fin->id}/{$fa->id}/", $fa->path);
        $this->assertSame(2, ChatbotTenantAlias::where('tenant_id', $fa->id)->count());

        // Diimpor ulang dengan Group baru: pindah, pemetaan tidak berlipat.
        file_put_contents($csv, "kode;nama;tipe;kode_induk;unit_kerja\nOPS;Operations;group;;\nFA;Finance & Accounting;department;OPS;finance AND accounting\n");
        $this->artisan('chatbot:import-tenants', ['file' => $csv])->assertSuccessful();

        $ops = ChatbotTenant::where('kode', 'OPS')->firstOrFail();
        $this->assertSame("/{$ops->id}/{$fa->id}/", $fa->fresh()->path);
        $this->assertSame(2, ChatbotTenantAlias::where('tenant_id', $fa->id)->count());

        unlink($csv);
    }

    public function test_impor_menolak_susunan_selain_group_lalu_department_tanpa_menyimpan_apa_pun(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'tenant');
        file_put_contents($csv, "kode;nama;tipe;kode_induk\n"
            ."FIN;Finance Group;group;\n"
            ."SUB;Sub Group;group;FIN\n"
            ."FA;Finance & Accounting;department;\n"
            ."TAX;Tax;department;FA\n"
            ."CAB;Cabang Jakarta;cabang;FIN\n");

        $this->artisan('chatbot:import-tenants', ['file' => $csv])
            ->expectsOutputToContain('baris 3: SUB adalah Group, jadi kode_induk harus kosong.')
            ->expectsOutputToContain('baris 4: Department wajib punya kode_induk (kode Group-nya).')
            ->expectsOutputToContain('baris 5: kode_induk FA bukan Group.')
            ->expectsOutputToContain('baris 6: tipe harus group atau department, tertulis "cabang".')
            ->assertFailed();

        $this->assertSame(0, ChatbotTenant::whereIn('kode', ['FIN', 'SUB', 'FA', 'TAX', 'CAB'])->count());

        unlink($csv);
    }
}
