<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Models\ChatbotMessage;
use App\Models\ChatbotSetting;
use App\Models\ChatbotTenant;
use App\Models\ChatbotTenantBudget;
use App\Notifications\BudgetThresholdReached;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\UsagePurpose;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\BuildsUsageLedger;
use Tests\TestCase;

/**
 * Anggaran per tenant (seluruh subtree): peringatan sekali per ambang,
 * pengalihan model, dan penghentian dengan pesan baku.
 */
class UsageBudgetTest extends TestCase
{
    use BuildsUsageLedger;
    use RefreshDatabase;

    protected ChatbotTenant $fin;

    protected ChatbotTenant $fa;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-20 03:00:00');
        config([
            'services.anthropic.key' => 'sk-ant-test',
            'services.anthropic.model' => self::MODEL,
            'chatbot.usage.alert_recipients' => ['hc@bdp.co.id', 'keuangan@bdp.co.id'],
            'chatbot.usage.fallback_model' => 'claude-haiku-5-5',
        ]);
        $this->priceModel();

        $this->fin = $this->tenant('FIN', tipe: 'group');
        $this->fa = $this->tenant('FA', $this->fin);
        $this->alias('Finance & Accounting', $this->fa);

        ChatbotKnowledge::create(['title' => 'Panduan Cuti', 'content' => 'Cuti tahunan diberikan sebanyak 12 hari kerja dalam satu tahun.']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function budget(ChatbotTenant $tenant, string $limit, string $mode = 'alert_only', array $thresholds = [80, 100]): ChatbotTenantBudget
    {
        return ChatbotTenantBudget::create([
            'tenant_id' => $tenant->id, 'periode' => '2026-10', 'limit_usd' => $limit, 'thresholds' => $thresholds, 'mode' => $mode,
        ]);
    }

    protected function ask($user)
    {
        return $this->actingAs($user)->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => 'Berapa hak cuti tahunan?']]]);
    }

    public function test_kriteria_9_melewati_80_persen_mengirim_tepat_satu_peringatan(): void
    {
        Notification::fake();
        // Anggaran di GROUP; pemakaian datang dari unit di bawahnya.
        $this->budget($this->fin, '1.0000');
        $user = $this->employee('Finance & Accounting');

        $this->record($user, input: 500_000);   // 50%
        Notification::assertNothingSent();

        $this->record($user, input: 350_000);   // 85% → ambang 80
        $this->record($user, input: 50_000);    // 90% — tidak ada peringatan baru
        $this->record($user, input: 10_000);    // 91%

        Notification::assertSentOnDemandTimes(BudgetThresholdReached::class, 1);
        Notification::assertSentOnDemand(BudgetThresholdReached::class, fn ($n, $channels, $notifiable) => $n->threshold === 80
            && $n->tenantKode === 'FIN'
            && $notifiable->routes['mail'] === ['hc@bdp.co.id', 'keuangan@bdp.co.id']);

        $this->record($user, input: 100_000);   // 101% → ambang 100, sekali
        $this->record($user, input: 100_000);

        Notification::assertSentOnDemandTimes(BudgetThresholdReached::class, 2);
        $this->assertSame([80, 100], DB::table('chatbot_budget_alerts')->orderBy('threshold')->pluck('threshold')->map(fn ($t) => (int) $t)->all());
        $this->assertSame(2, DB::table('chatbot_budget_alerts')->whereNotNull('notified_at')->count());
    }

    public function test_email_peringatan_berbahasa_indonesia(): void
    {
        $mail = (new BudgetThresholdReached('Finance Group', 'FIN', $this->fin->id, '2026-10', 80, '0.8500000000', '1.0000', 'block'))
            ->toMail(new \stdClass);

        $this->assertSame('Anggaran Ethoz Chat Finance Group mencapai 80%', $mail->subject);
        $this->assertStringContainsString('Oktober 2026', implode(' ', $mail->introLines));
        $this->assertStringContainsString('Tim Support HCMS', implode(' ', $mail->introLines));
    }

    public function test_mode_downgrade_mengalihkan_panggilan_penjawab_ke_model_cadangan(): void
    {
        $this->budget($this->fin, '0.1000', 'downgrade');
        $user = $this->employee('Finance & Accounting');
        $this->record($user, input: 100_000);   // tepat 100%

        Http::fake(fn (ClientRequest $r) => Http::response([
            'model' => $r['model'], 'content' => [['type' => 'text', 'text' => 'Cuti 12 hari.']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]));

        $this->ask($user)->assertOk()->assertJsonPath('reply', 'Cuti 12 hari.');

        Http::assertSent(fn (ClientRequest $r) => $r['model'] === 'claude-haiku-5-5');
        Http::assertNotSent(fn (ClientRequest $r) => $r['model'] === self::MODEL);

        $row = DB::table('chatbot_usage_ledger')->where('purpose', 'jawaban')->latest('id')->first();
        $this->assertSame('claude-haiku-5-5', $row->model);   // model yang benar-benar dipakai
        $this->assertTrue((bool) $row->is_downgraded);
        $this->assertSame('claude-haiku-5-5', ChatbotMessage::assistant()->latest('id')->first()->model);
    }

    public function test_downgrade_tidak_berlaku_bagi_tenant_lain_dan_panggilan_non_penjawab(): void
    {
        $this->budget($this->fin, '0.1000', 'downgrade');
        $user = $this->employee('Finance & Accounting');
        $this->record($user, input: 200_000);

        $decision = app(BudgetGuard::class)->decide($user);
        $this->assertSame('claude-haiku-5-5', $decision->downgradeTo);
        $this->assertFalse(UsagePurpose::Rerank->answers());

        $other = $this->employee('Unit Lain');
        $this->assertNull(app(BudgetGuard::class)->decide($other)->downgradeTo);
    }

    public function test_mode_block_membalas_pesan_baku_tanpa_memanggil_model(): void
    {
        $this->budget($this->fin, '0.1000', 'block');
        $user = $this->employee('Finance & Accounting');
        $this->record($user, input: 150_000);
        Http::fake();

        $reply = $this->ask($user)->assertOk()->json('reply');

        $this->assertStringContainsString('kuota Ethoz Chat untuk unit kerja Kamu', $reply);
        $this->assertStringContainsString('Tim Support HCMS', $reply);
        $this->assertSame(ChatbotMessage::BLOCKED, ChatbotMessage::assistant()->latest('id')->first()->outcome);
        Http::assertNothingSent();
    }

    public function test_pesan_anggaran_habis_mengikuti_sapaan_di_pengaturan_bot(): void
    {
        ChatbotSetting::current()->update(['address' => 'Anda']);
        $this->budget($this->fin, '0.1000', 'block');
        $user = $this->employee('Finance & Accounting');
        $this->record($user, input: 150_000);
        Http::fake();

        $reply = $this->ask($user)->assertOk()->json('reply');

        $this->assertStringContainsString('kuota Ethoz Chat untuk unit kerja Anda', $reply);
        $this->assertStringNotContainsString('Kamu', $reply);
        Http::assertNothingSent();
    }

    public function test_mode_block_pada_aliran_dikirim_sebagai_jawaban_biasa(): void
    {
        $this->budget($this->fin, '0.1000', 'block');
        $user = $this->employee('Finance & Accounting');
        $this->record($user, input: 150_000);
        Http::fake();

        $body = $this->actingAs($user)
            ->post('/api/chatbot/stream', ['messages' => [['role' => 'user', 'content' => 'Berapa hak cuti tahunan?']]])
            ->streamedContent();

        preg_match_all('/^event: (\S+)$/m', $body, $m);
        $this->assertSame(['meta', 'delta', 'sources', 'suggestions', 'done'], $m[1]);
        $this->assertStringContainsString('Tim Support HCMS', $body);
        $this->assertStringNotContainsString('event: error', $body);
        Http::assertNothingSent();
    }

    public function test_anggaran_yang_belum_habis_dan_mode_alert_only_tidak_mengubah_jawaban(): void
    {
        $this->budget($this->fin, '10.0000', 'block');
        $user = $this->employee('Finance & Accounting');
        $this->record($user, input: 100_000);

        Http::fake(fn (ClientRequest $r) => Http::response(['model' => $r['model'], 'content' => [['type' => 'text', 'text' => 'Cuti 12 hari.']]]));

        $this->ask($user)->assertOk()->assertJsonPath('reply', 'Cuti 12 hari.');
        Http::assertSent(fn (ClientRequest $r) => $r['model'] === self::MODEL);
    }

    public function test_pemeriksaan_anggaran_tidak_menjumlahkan_buku_besar(): void
    {
        $this->budget($this->fin, '0.1000', 'block');
        $user = $this->employee('Finance & Accounting');
        $this->record($user, input: 50_000);

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });

        app(BudgetGuard::class)->decide($user);

        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'chatbot_usage_ledger'))));
    }
}
