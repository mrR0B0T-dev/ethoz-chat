<?php

namespace Tests\Feature;

use App\Models\ChatbotModelPrice;
use App\Models\ChatbotTenant;
use App\Models\ChatbotTenantAlias;
use App\Models\ChatbotTenantBudget;
use App\Models\ChatbotUsagePeriod;
use App\Models\User;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\CallContext;
use App\Services\Usage\TenantResolver;
use App\Services\Usage\UsagePurpose;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsUsageLedger;
use Tests\TestCase;

/**
 * Dasbor /admin/chatbot/usage: akses, privasi per pegawai, rekonsiliasi,
 * tutup periode, ekspor, dan pengaturan.
 */
class UsageDashboardTest extends TestCase
{
    use BuildsUsageLedger;
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-20 03:00:00');
        $this->priceModel();
        $this->admin = User::factory()->create(['role' => 'hr', 'email' => 'hc@bdp.co.id']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function september(): array
    {
        return ['dari' => '2026-09-01', 'sampai' => '2026-09-30'];
    }

    // ── Akses ────────────────────────────────────────────────────

    public function test_dasbor_tampil_untuk_pengelola_dan_ditolak_untuk_pegawai_biasa(): void
    {
        $tax = $this->tenant('TAX');
        $this->alias('Tax', $tax);
        $user = $this->employee('Tax');
        $this->record($user, input: 1_200_000);
        $this->record(null, input: 10_000, purpose: UsagePurpose::Clustering);

        $this->actingAs($this->admin)->get('/admin/chatbot/usage')
            ->assertOk()
            ->assertSee('Biaya per Unit Organisasi')
            ->assertSee('Tenant TAX')
            ->assertSee('US$1,21')               // format Indonesia
            ->assertSee('Platform / Sistem');

        $this->actingAs(User::factory()->create(['role' => 'staff']))->get('/admin/chatbot/usage')->assertForbidden();
        auth()->logout();
        $this->get('/admin/chatbot/usage')->assertRedirect('/login');
    }

    public function test_tombol_bulan_ini_hanya_mengganti_rentang_tanggal(): void
    {
        $tax = $this->tenant('TAX');

        $html = $this->actingAs($this->admin)
            ->get('/admin/chatbot/usage?'.http_build_query($this->september() + ['tenant' => $tax->id, 'mata_uang' => 'IDR']))
            ->assertOk()
            ->getContent();

        // Unit dan mata uang yang dipilih tetap; hanya tanggalnya pindah ke Oktober.
        $bulanIni = route('admin.usage.index', [
            'dari' => '2026-10-01', 'sampai' => '2026-10-31', 'tenant' => $tax->id, 'mata_uang' => 'IDR', 'biaya_bersama' => 'terpisah',
        ]);
        $this->assertStringContainsString('href="'.e($bulanIni).'">Bulan ini</a>', $html);
        $this->assertStringContainsString('href="'.e(route('admin.usage.settings')).'"', $html);
    }

    public function test_halaman_tetap_tampil_dengan_semua_penyaring_dan_rupiah(): void
    {
        $tax = $this->tenant('TAX');
        $this->alias('Tax', $tax);
        $this->record($this->employee('Tax'));
        DB::table('chatbot_fx_rates')->insert(['periode' => '2026-10', 'usd_to_idr' => '16250', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->admin)->get('/admin/chatbot/usage?'.http_build_query([
            'dari' => '2026-10-01', 'sampai' => '2026-10-31', 'tenant' => $tax->id, 'model' => self::MODEL,
            'tujuan' => 'jawaban', 'mata_uang' => 'IDR', 'biaya_bersama' => 'dialokasikan',
        ]))->assertOk()->assertSee('Rp1.625');

        $this->actingAs($this->admin)->get('/admin/chatbot/usage/pengaturan')->assertOk()->assertSee('claude-sonnet-5');
    }

    // ── Kriteria 13: data per pegawai butuh view-usage-per-user ──

    public function test_kriteria_13_tampilan_per_pegawai_tertutup_tanpa_gate_khusus(): void
    {
        $user = $this->employee('Tax', ['name' => 'Siti Pegawai', 'nip' => '19870101']);
        $turn = CallContext::turn($user);
        $this->record($user, turn: $turn);

        $this->actingAs($this->admin)->get('/admin/chatbot/usage/pegawai')->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/chatbot/usage/export?per_pegawai=1')->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/chatbot/usage/turns/'.$turn->turnId)
            ->assertOk()->assertSee('Disembunyikan')->assertDontSee('Siti Pegawai');

        $this->assertSame(0, DB::table('chatbot_usage_audit_log')->where('action', 'lihat_per_pegawai')->count());
    }

    public function test_pemegang_gate_melihat_data_per_pegawai_dan_setiap_aksesnya_tercatat(): void
    {
        config(['chatbot.usage.per_user_viewers' => ['hc@bdp.co.id']]);
        $user = $this->employee('Tax', ['name' => 'Siti Pegawai', 'nip' => '19870101']);
        $turn = CallContext::turn($user);
        $this->record($user, turn: $turn);

        $this->actingAs($this->admin)->get('/admin/chatbot/usage/pegawai')->assertOk()->assertSee('Siti Pegawai')->assertSee('19870101');
        $this->actingAs($this->admin)->get('/admin/chatbot/usage/turns/'.$turn->turnId)->assertOk()->assertSee('Siti Pegawai');

        $csv = $this->actingAs($this->admin)->get('/admin/chatbot/usage/export?per_pegawai=1')->assertOk()->streamedContent();
        $this->assertStringContainsString('Siti Pegawai', $csv);

        $this->assertSame(['ekspor_per_pegawai', 'lihat_per_pegawai', 'lihat_per_pegawai'],
            DB::table('chatbot_usage_audit_log')->where('user_id', $this->admin->id)->orderBy('action')->pluck('action')->all());
    }

    public function test_ekspor_per_tenant_tanpa_identitas_pegawai(): void
    {
        $tax = $this->tenant('TAX');
        $this->alias('Tax', $tax);
        $this->record($this->employee('Tax', ['name' => 'Siti Pegawai', 'nip' => '19870101', 'email' => 'siti@bdp.co.id']), input: 500_000);
        DB::table('chatbot_fx_rates')->insert(['periode' => '2026-10', 'usd_to_idr' => '16000', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->actingAs($this->admin)->get('/admin/chatbot/usage/export')->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('periode;kode;nama;tipe;kode_induk;status_periode;biaya_langsung_usd', $csv);
        $this->assertStringContainsString('2026-10;TAX;"Tenant TAX";group;;terbuka;0,500000;0,500000', $csv);
        $this->assertStringContainsString(';8000,00;', $csv);   // 0,5 × 16.000
        foreach (['Siti', '19870101', 'siti@bdp.co.id'] as $identity) {
            $this->assertStringNotContainsString($identity, $csv);
        }
    }

    // ── Kriteria 11: rekonsiliasi dengan Admin API ───────────────

    public function test_kriteria_11_dengan_kunci_admin_dasbor_menampilkan_total_anthropic_buku_besar_dan_selisih(): void
    {
        config(['services.anthropic.admin_key' => 'sk-ant-admin01-uji', 'services.anthropic.key' => 'sk-ant-biasa']);

        $tax = $this->tenant('TAX');
        $this->alias('Tax', $tax);
        // Buku besar September: $2,00.
        $this->record($this->employee('Tax'), input: 2_000_000, at: CarbonImmutable::parse('2026-09-10 05:00:00', 'UTC'));

        Http::fake(['api.anthropic.com/v1/organizations/cost_report*' => Http::sequence()
            ->push(['data' => [
                ['starting_at' => '2026-09-01T00:00:00Z', 'ending_at' => '2026-09-02T00:00:00Z', 'results' => [
                    ['amount' => '123.45678', 'currency' => 'USD', 'model' => 'claude-uji', 'description' => 'Input'],
                ]],
            ], 'has_more' => true, 'next_page' => 'page_2'])
            ->push(['data' => [
                ['starting_at' => '2026-09-10T00:00:00Z', 'ending_at' => '2026-09-11T00:00:00Z', 'results' => [
                    ['amount' => '76.54322', 'currency' => 'USD', 'model' => 'claude-uji', 'description' => 'Output'],
                ]],
            ], 'has_more' => false, 'next_page' => null]),
        ]);

        $this->artisan('chatbot:usage-reconcile', ['--periode' => ['2026-09']])->assertSuccessful();

        // Dua halaman dibaca; amount dalam SEN dijumlah sebagai desimal: 200,00000 sen = $2.
        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $r) => str_contains(urldecode($r->url()), 'group_by[]=description')
            && $r->hasHeader('x-api-key', 'sk-ant-admin01-uji')
            && ! $r->hasHeader('x-api-key', 'sk-ant-biasa'));
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'page=page_2'));

        $row = DB::table('chatbot_usage_reconciliations')->sole();
        $this->assertMoney('2', $row->anthropic_total_usd);
        $this->assertMoney('2', $row->ledger_total_usd);

        $this->actingAs($this->admin)->get('/admin/chatbot/usage?'.http_build_query($this->september()))
            ->assertOk()
            ->assertSee('Laporan biaya Anthropic')
            ->assertSee('US$2,0000')
            ->assertSee('wajar');
        // Kunci admin tidak pernah tampil.
        $this->actingAs($this->admin)->get('/admin/chatbot/usage?'.http_build_query($this->september()))->assertDontSee('sk-ant-admin01-uji');
    }

    public function test_selisih_di_atas_toleransi_ditandai(): void
    {
        config(['services.anthropic.admin_key' => 'sk-ant-admin01-uji']);
        $this->record($this->employee(null), input: 1_000_000, at: CarbonImmutable::parse('2026-09-10 05:00:00', 'UTC'));

        Http::fake(['api.anthropic.com/*' => Http::response(['data' => [['results' => [['amount' => '120', 'currency' => 'USD']]]], 'has_more' => false])]);
        $this->artisan('chatbot:usage-reconcile', ['--periode' => ['2026-09']])->assertSuccessful();

        // Anthropic $1,20 vs buku besar $1,00 → −16,67%.
        $this->actingAs($this->admin)->get('/admin/chatbot/usage?'.http_build_query($this->september()))
            ->assertOk()->assertSee('melebihi toleransi')->assertSee('-16,67%');
    }

    public function test_jumlah_bukan_string_desimal_ditolak(): void
    {
        config(['services.anthropic.admin_key' => 'sk-ant-admin01-uji']);
        // Angka JSON berpecahan menjadi float di PHP — ditolak, bukan dibulatkan diam-diam.
        Http::fake(['api.anthropic.com/*' => Http::response(['data' => [['results' => [['amount' => 123.45, 'currency' => 'USD']]]], 'has_more' => false])]);

        $this->artisan('chatbot:usage-reconcile', ['--periode' => ['2026-09']])->assertFailed();
        $this->assertSame(0, DB::table('chatbot_usage_reconciliations')->count());
    }

    public function test_tanpa_kunci_admin_tampil_belum_dikonfigurasi_dan_faktur_bisa_diisi_manual(): void
    {
        config(['services.anthropic.admin_key' => null]);
        $this->record($this->employee(null), input: 1_000_000, at: CarbonImmutable::parse('2026-09-10 05:00:00', 'UTC'));

        $this->actingAs($this->admin)->get('/admin/chatbot/usage?'.http_build_query($this->september()))
            ->assertOk()->assertSee('belum dikonfigurasi');

        $this->actingAs($this->admin)->post('/admin/chatbot/usage/reconciliation/2026-09', ['total_usd' => '1,02'])
            ->assertRedirect()->assertSessionHas('status');

        $row = DB::table('chatbot_usage_reconciliations')->sole();
        $this->assertSame('manual', $row->source);
        $this->assertMoney('1.02', $row->anthropic_total_usd);
        $this->assertMoney('1', $row->ledger_total_usd);
        $this->assertSame(1, DB::table('chatbot_usage_audit_log')->where('action', 'faktur_manual')->count());

        Http::fake();
        $this->artisan('chatbot:usage-reconcile')->assertSuccessful();
        Http::assertNothingSent();
    }

    // ── Tutup periode ────────────────────────────────────────────

    public function test_tutup_periode_membekukan_angka_dan_buka_kembali_tercatat(): void
    {
        $tax = $this->tenant('TAX');
        $this->alias('Tax', $tax);
        $this->record($this->employee('Tax'), input: 1_000_000, at: CarbonImmutable::parse('2026-09-10 05:00:00', 'UTC'));

        // Tanpa kurs: ditolak.
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/periods/2026-09/close')->assertSessionHasErrors('periode');

        DB::table('chatbot_fx_rates')->insert(['periode' => '2026-09', 'usd_to_idr' => '16000', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/periods/2026-09/close')->assertSessionHasNoErrors();

        $period = ChatbotUsagePeriod::where('periode', '2026-09')->sole();
        $this->assertTrue($period->isClosed());
        $this->assertMoney('1', $period->total_cost_usd);
        $this->assertGreaterThan(0, $period->lines()->count());

        // Kurs diubah sesudah ditutup: ditolak; angka rupiah tetap dari snapshot.
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/fx', ['periode' => '2026-09', 'usd_to_idr' => '17000'])->assertSessionHasErrors('periode');
        DB::table('chatbot_fx_rates')->where('periode', '2026-09')->update(['usd_to_idr' => '17000']);

        $this->actingAs($this->admin)->get('/admin/chatbot/usage?'.http_build_query($this->september() + ['mata_uang' => 'IDR']))
            ->assertOk()->assertSee('sudah ditutup')->assertSee('Rp16.000');

        // Bulan berjalan tidak bisa ditutup.
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/periods/2026-10/close')->assertSessionHasErrors('periode');

        // Buka kembali butuh alasan, dan tercatat.
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/periods/2026-09/reopen')->assertSessionHasErrors('alasan');
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/periods/2026-09/reopen', ['alasan' => 'Koreksi pemetaan unit'])->assertSessionHasNoErrors();

        $this->assertSame(ChatbotUsagePeriod::OPEN, $period->fresh()->status);
        $this->assertSame(0, $period->lines()->count());
        $log = DB::table('chatbot_usage_audit_log')->where('action', 'buka_periode')->sole();
        $this->assertSame($this->admin->id, (int) $log->user_id);
        $this->assertStringContainsString('Koreksi pemetaan unit', $log->details);
    }

    // ── Pengaturan ───────────────────────────────────────────────

    public function test_tarif_baru_berlaku_sejak_tanggalnya_dan_tarif_terpakai_tidak_bisa_dihapus(): void
    {
        $used = ChatbotModelPrice::where('model', self::MODEL)->sole();
        $this->record($this->employee(null));

        $this->actingAs($this->admin)->post('/admin/chatbot/usage/prices', [
            'model' => self::MODEL, 'effective_from' => '2026-11-01',
            'input_per_mtok' => '1,5', 'output_per_mtok' => '3', 'cache_write_5m_per_mtok' => '1.875',
            'cache_write_1h_per_mtok' => '3', 'cache_read_per_mtok' => '0.15',
        ])->assertSessionHasNoErrors();

        $new = ChatbotModelPrice::where('model', self::MODEL)->latest('effective_from')->first();
        $this->assertSame('1.500000', $new->input_per_mtok);
        $this->assertSame('2026-11-01 00:00:00', $new->effective_from->format('Y-m-d H:i:s'));

        $this->actingAs($this->admin)->delete('/admin/chatbot/usage/prices/'.$used->id)->assertSessionHasErrors('price');
        $this->actingAs($this->admin)->delete('/admin/chatbot/usage/prices/'.$new->id)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('chatbot_model_prices', ['id' => $used->id]);
    }

    public function test_pemetaan_dari_panel_mutu_data_dan_alias_kembar_beda_huruf_ditolak(): void
    {
        $fin = $this->tenant('FIN', tipe: 'group');

        $this->actingAs($this->admin)->post('/admin/chatbot/usage/aliases', ['unit_kerja_value' => 'Finance & Accounting', 'tenant_id' => $fin->id])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/aliases', ['unit_kerja_value' => 'FINANCE & ACCOUNTING', 'tenant_id' => $fin->id])
            ->assertSessionHasErrors('unit_kerja_value');

        $platform = ChatbotTenant::where('kode', ChatbotTenant::PLATFORM)->value('id');
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/aliases', ['unit_kerja_value' => 'Legal', 'tenant_id' => $platform])
            ->assertSessionHasErrors('tenant_id');

        $this->assertSame(1, ChatbotTenantAlias::count());
        $this->assertSame(1, DB::table('chatbot_usage_audit_log')->where('action', 'petakan_unit')->count());
    }

    public function test_formulir_hanya_menerima_group_di_atas_dan_department_di_bawahnya(): void
    {
        $fin = $this->tenant('FIN');
        $ops = $this->tenant('OPS');

        $this->actingAs($this->admin)->post('/admin/chatbot/usage/tenants', ['kode' => 'hcs', 'nama' => 'Human Capital & Corporate Secretary', 'tipe' => 'group'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Group Human Capital & Corporate Secretary ditambahkan.');
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/tenants', ['kode' => 'FA', 'nama' => 'Finance & Accounting', 'tipe' => 'department', 'parent_id' => $fin->id])
            ->assertSessionHasNoErrors();

        $hcs = ChatbotTenant::where('kode', 'HCS')->sole();
        $fa = ChatbotTenant::where('kode', 'FA')->sole();
        $this->assertSame([ChatbotTenant::GROUP, null], [$hcs->tipe, $hcs->parent_id]);
        $this->assertSame("/{$fin->id}/{$fa->id}/", $fa->path);

        // Department tanpa Group, Department di bawah Department, dan Group di bawah Group ditolak.
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/tenants', ['kode' => 'X1', 'nama' => 'X1', 'tipe' => 'department'])
            ->assertSessionHasErrors(['parent_id' => 'Pilih Group untuk Department ini.']);
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/tenants', ['kode' => 'X2', 'nama' => 'X2', 'tipe' => 'department', 'parent_id' => $fa->id])
            ->assertSessionHasErrors(['parent_id' => 'Group tidak ditemukan.']);
        $this->actingAs($this->admin)->post('/admin/chatbot/usage/tenants', ['kode' => 'X3', 'nama' => 'X3', 'tipe' => 'group', 'parent_id' => $fin->id])
            ->assertSessionHasErrors(['parent_id' => 'Group selalu di tingkat teratas. Pilih tipe Department bila unit ini bagian dari sebuah Group.']);
        $this->assertSame(0, ChatbotTenant::whereIn('kode', ['X1', 'X2', 'X3'])->count());

        // Department pindah Group lewat formulir ubah.
        $this->actingAs($this->admin)->put('/admin/chatbot/usage/tenants/'.$fa->id, ['nama' => 'Finance & Accounting', 'tipe' => 'department', 'parent_id' => $ops->id, 'is_active' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame("/{$ops->id}/{$fa->id}/", $fa->fresh()->path);

        // Group yang masih punya Department tidak bisa dijadikan Department.
        $this->actingAs($this->admin)->put('/admin/chatbot/usage/tenants/'.$ops->id, ['nama' => 'Operations', 'tipe' => 'department', 'parent_id' => $fin->id])
            ->assertSessionHasErrors(['parent_id' => 'Operations masih punya Department di bawahnya, jadi tidak bisa dijadikan Department.']);
        $this->assertSame([ChatbotTenant::GROUP, null], [$ops->fresh()->tipe, $ops->fresh()->parent_id]);
    }

    public function test_unit_tanpa_riwayat_bisa_dihapus_beserta_pemetaan_dan_anggarannya(): void
    {
        $legal = $this->tenant('LEGAL');
        $this->alias('Legal', $legal);
        ChatbotTenantBudget::create(['tenant_id' => $legal->id, 'periode' => '2026-10', 'limit_usd' => '50', 'thresholds' => [80, 100], 'mode' => 'alert_only']);
        $this->assertArrayHasKey($legal->id, BudgetGuard::budgetsFor('2026-10'));   // cache anggaran terisi

        $this->actingAs($this->admin)->get('/admin/chatbot/usage/pengaturan')
            ->assertOk()
            ->assertSee('action="'.route('admin.usage.tenants.destroy', $legal).'"', false);

        $this->actingAs($this->admin)->delete('/admin/chatbot/usage/tenants/'.$legal->id)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Group Tenant LEGAL dihapus, beserta 1 pemetaan unit kerja dan 1 anggaran. '
                .'Pegawai dengan unit kerja itu kini tercatat di Belum Terpetakan sampai dipetakan ulang.');

        $this->assertDatabaseMissing('chatbot_tenants', ['id' => $legal->id]);
        $this->assertSame(0, ChatbotTenantAlias::count());
        $this->assertSame(0, ChatbotTenantBudget::count());
        // Cache pemetaan dan anggaran ikut dibersihkan.
        $this->assertNull(app(TenantResolver::class)->tenantFor('Legal'));
        $this->assertArrayNotHasKey($legal->id, BudgetGuard::budgetsFor('2026-10'));
        $this->assertStringContainsString('"aksi":"hapus"', DB::table('chatbot_usage_audit_log')->where('action', 'ubah_tenant')->latest('id')->value('details'));
    }

    public function test_unit_dengan_riwayat_atau_unit_di_bawahnya_tidak_bisa_dihapus(): void
    {
        $fin = $this->tenant('FIN', tipe: 'group');
        $this->tenant('FA', $fin);
        $tax = $this->tenant('TAX');
        $this->alias('Tax', $tax);
        $this->record($this->employee('Tax'));

        $this->actingAs($this->admin)->get('/admin/chatbot/usage/pengaturan')
            ->assertOk()
            ->assertSee('Ada Department di bawahnya')
            ->assertSee('Ada riwayat biaya')
            ->assertDontSee('action="'.route('admin.usage.tenants.destroy', $tax).'"', false);

        $this->actingAs($this->admin)->delete('/admin/chatbot/usage/tenants/'.$fin->id)
            ->assertSessionHasErrors(['tenant' => 'Tenant FIN masih punya Department di bawahnya. Pindahkan ke Group lain atau hapus Department itu dulu.']);
        $this->actingAs($this->admin)->delete('/admin/chatbot/usage/tenants/'.$tax->id)
            ->assertSessionHasErrors('tenant');

        $platform = ChatbotTenant::where('kode', ChatbotTenant::PLATFORM)->sole();
        $this->actingAs($this->admin)->delete('/admin/chatbot/usage/tenants/'.$platform->id)
            ->assertSessionHasErrors(['tenant' => 'Platform / Sistem dan Belum Terpetakan tidak bisa dihapus.']);

        $this->assertSame(5, ChatbotTenant::count());   // dua unit sistem + FIN, FA, TAX
        $this->assertSame(1, ChatbotTenantAlias::count());
    }

    public function test_bekas_induk_yang_unitnya_sudah_pindah_tetap_tidak_bisa_dihapus(): void
    {
        $lama = $this->tenant('LAMA', tipe: 'group');
        $baru = $this->tenant('BARU', tipe: 'group');
        $fa = $this->tenant('FA', $lama);
        $this->alias('Finance & Accounting', $fa);
        $this->record($this->employee('Finance & Accounting'), at: CarbonImmutable::parse('2026-10-15 03:00:00', 'UTC'));
        $this->artisan('chatbot:usage-rollup', ['--from' => '2026-10-15'])->assertSuccessful();

        // Riwayat FA tetap di jalur /LAMA/FA/, jadi LAMA masih dirujuk walau kini kosong.
        $fa->update(['parent_id' => $baru->id]);
        $this->assertSame(0, $lama->children()->count());

        // Walau total periode berjalan hilang (mis. gagal diperbarui), jalur di
        // ringkasan harian tetap menahannya.
        DB::table('chatbot_usage_period_totals')->delete();

        $this->actingAs($this->admin)->delete('/admin/chatbot/usage/tenants/'.$lama->id)
            ->assertSessionHasErrors(['tenant' => 'Tenant LAMA sudah punya riwayat biaya, jadi tidak bisa dihapus agar laporan lama tetap utuh. '
                .'Nonaktifkan saja bila unit ini tidak dipakai lagi.']);
        $this->assertDatabaseHas('chatbot_tenants', ['id' => $lama->id]);
    }

    public function test_anggaran_disimpan_dan_disalin_ke_bulan_berikutnya(): void
    {
        $fin = $this->tenant('FIN', tipe: 'group');

        $this->actingAs($this->admin)->post('/admin/chatbot/usage/budgets', [
            'tenant_id' => $fin->id, 'periode' => '2026-10', 'limit_usd' => '250', 'thresholds' => '80, 100, 50', 'mode' => 'downgrade',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post('/admin/chatbot/usage/budgets/copy', ['periode' => '2026-11'])->assertSessionHasNoErrors();

        $budgets = DB::table('chatbot_tenant_budgets')->orderBy('periode')->get();
        $this->assertSame(['2026-10', '2026-11'], $budgets->pluck('periode')->all());
        $this->assertSame([50, 80, 100], json_decode($budgets[1]->thresholds, true));
        $this->assertSame('downgrade', $budgets[1]->mode);
    }

    public function test_halaman_biaya_punya_mode_gelap_dan_batang_terbatas_24px(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression('/@media \(prefers-color-scheme: dark\)\s*\{\s*body\.page-usage/', $css);
        $this->assertStringContainsString('.page-usage .u-plot .bar i { max-width: 24px;', $css);
    }
}
