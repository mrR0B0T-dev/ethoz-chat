<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Models\ChatbotMessage;
use App\Models\User;
use App\Services\AnthropicClient;
use App\Services\Usage\CallContext;
use App\Services\Usage\UsageFilter;
use App\Services\Usage\UsageLedger;
use App\Services\Usage\UsagePurpose;
use App\Services\Usage\UsageReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Concerns\BuildsUsageLedger;
use Tests\TestCase;

/**
 * Buku besar: SETIAP panggilan Anthropic tercatat satu baris, lewat satu
 * pintu (AnthropicClient), termasuk yang gagal — dan kegagalan mencatat tidak
 * pernah menggagalkan jawaban.
 */
class UsageLedgerTest extends TestCase
{
    use BuildsUsageLedger;
    use RefreshDatabase;

    protected const PERTANYAAN = 'Berapa hak cuti tahunan?';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.key' => 'sk-ant-test',
            'services.anthropic.model' => 'claude-sonnet-5',
            'services.anthropic.rewrite_model' => 'claude-haiku-5-5',
        ]);

        ChatbotKnowledge::create([
            'title' => 'Panduan Cuti',
            'content' => 'Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja dalam satu tahun. '
                .'Pengajuan cuti tahunan dilakukan lewat HCMS paling lambat tiga hari sebelumnya.',
        ]);
    }

    /** Respons tiruan yang memantulkan model permintaan, dengan pemakaian tetap. */
    protected function echoModel(array $usage = ['input_tokens' => 1000, 'output_tokens' => 100]): void
    {
        Http::fake(fn (ClientRequest $r) => Http::response([
            'model' => $r['model'],
            'content' => [['type' => 'text', 'text' => 'Cuti tahunan 12 hari kerja.']],
            'stop_reason' => 'end_turn',
            'usage' => $usage,
        ]));
    }

    // ── Kriteria 1: tiga putaran alat + dua rerank = lima baris, satu turn_id ──

    public function test_satu_pertanyaan_dengan_tiga_putaran_alat_dan_dua_rerank_menjadi_lima_baris(): void
    {
        $this->echoModel();
        $client = app(AnthropicClient::class);
        $user = User::factory()->create();
        $turn = CallContext::turn($user);

        foreach (range(1, 3) as $i) {
            $client->messages(['model' => 'claude-sonnet-5', 'max_tokens' => 100, 'messages' => []], $turn->for(UsagePurpose::ToolRound));
        }

        foreach (range(1, 2) as $i) {
            $client->messages(['model' => 'claude-haiku-5-5', 'max_tokens' => 100, 'messages' => []], $turn->for(UsagePurpose::Rerank));
        }

        $rows = DB::table('chatbot_usage_ledger')->orderBy('id')->get();

        $this->assertCount(5, $rows);
        $this->assertSame([$turn->turnId], $rows->pluck('turn_id')->unique()->values()->all());
        $this->assertSame(['tool_round', 'tool_round', 'tool_round', 'rerank', 'rerank'], $rows->pluck('purpose')->all());

        // Sonnet 5: 1000×$2 + 100×$10 per juta = $0,003; Haiku 5.5: 1000×$0,10 + 100×$0,50 = $0,00015.
        $this->assertMoney('0.0030000000', $rows[0]->cost_usd);
        $this->assertMoney('0.0001500000', $rows[4]->cost_usd);

        // Biaya per pertanyaan = kelima panggilan.
        $turnRow = DB::table('chatbot_usage_turns')->where('turn_id', $turn->turnId)->first();
        $this->assertSame(5, (int) $turnRow->calls);
        $this->assertMoney('0.0093000000', $turnRow->cost_usd);

        $headline = app(UsageReport::class)->build(UsageFilter::fromRequest(request()))['headline'];
        $this->assertSame(1, $headline['questions']);
        $this->assertMoney('0.0093000000', $headline['avg']);
    }

    public function test_penulisan_ulang_dan_jawaban_berbagi_turn_id_dan_tertaut_ke_pertanyaan(): void
    {
        Http::fake(fn (ClientRequest $r) => Http::response([
            'model' => $r['model'],
            'content' => [['type' => 'text', 'text' => $r['model'] === 'claude-haiku-5-5'
                ? 'Bagaimana cara pengajuan cuti tahunan?'
                : 'Pengajuan cuti tahunan lewat HCMS.']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 400, 'output_tokens' => 20],
        ]));

        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/chatbot/send', ['messages' => [
            ['role' => 'user', 'content' => self::PERTANYAAN],
            ['role' => 'assistant', 'content' => 'Cuti tahunan 12 hari kerja. Mau tahu cara pengajuannya?'],
            ['role' => 'user', 'content' => 'ya boleh'],
        ]])->assertOk();

        $rows = DB::table('chatbot_usage_ledger')->orderBy('id')->get();
        $question = ChatbotMessage::where('role', 'user')->latest('id')->firstOrFail();

        $this->assertSame(['rewrite', 'jawaban'], $rows->pluck('purpose')->all());
        $this->assertCount(1, $rows->pluck('turn_id')->unique());
        $this->assertSame([$user->id], $rows->pluck('user_id')->unique()->values()->all());
        $this->assertSame([$question->id], $rows->pluck('message_id')->unique()->values()->all());
        $this->assertSame([$question->conversation_id], $rows->pluck('conversation_id')->unique()->values()->all());
        $this->assertSame(['claude-haiku-5-5', 'claude-sonnet-5'], $rows->pluck('model')->all());
    }

    public function test_jawaban_biasa_tercatat_dengan_tarif_dan_tanpa_teks(): void
    {
        $this->echoModel(['input_tokens' => 1200, 'output_tokens' => 80, 'cache_read_input_tokens' => 5000]);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->assertOk()
            ->assertJsonPath('reply', 'Cuti tahunan 12 hari kerja.');

        $row = DB::table('chatbot_usage_ledger')->sole();

        $this->assertSame('jawaban', $row->purpose);
        $this->assertSame(1200, (int) $row->input_tokens);
        $this->assertSame(80, (int) $row->output_tokens);
        $this->assertSame(5000, (int) $row->cache_read_tokens);
        $this->assertNotNull($row->price_id);
        // 1200×2 + 80×10 + 5000×0,2 = 4200 → $0,0042.
        $this->assertMoney('0.0042000000', $row->cost_usd);

        // Buku besar tidak menyimpan teks pertanyaan maupun jawaban.
        $this->assertStringNotContainsString('cuti', mb_strtolower(json_encode($row)));
    }

    // ── Kriteria 2: aliran — input dari message_start, output dari message_delta terakhir ──

    public function test_jawaban_mengalir_mencatat_input_dari_message_start_dan_output_akhir_dari_message_delta_terakhir(): void
    {
        $events = [
            ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5', 'usage' => [
                'input_tokens' => 1500,
                'cache_creation_input_tokens' => 2000,
                'cache_read_input_tokens' => 30000,
                'cache_creation' => ['ephemeral_5m_input_tokens' => 1500, 'ephemeral_1h_input_tokens' => 500],
                'output_tokens' => 1,
            ]]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Cuti tahunan 12 hari kerja.']],
            ['type' => 'message_delta', 'delta' => [], 'usage' => ['output_tokens' => 40]],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 95]],
            ['type' => 'message_stop'],
        ];

        Http::fake(['api.anthropic.com/*' => Http::response(
            implode('', array_map(fn ($e) => 'event: '.$e['type']."\ndata: ".json_encode($e)."\n\n", $events)),
            200,
            ['Content-Type' => 'text/event-stream', 'request-id' => 'req_uji_123'],
        )]);

        $this->actingAs(User::factory()->create())
            ->post('/api/chatbot/stream', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->streamedContent();

        $row = DB::table('chatbot_usage_ledger')->sole();

        $this->assertSame(1500, (int) $row->input_tokens);      // message_start
        $this->assertSame(95, (int) $row->output_tokens);       // message_delta TERAKHIR, bukan 1 atau 40
        $this->assertSame(2000, (int) $row->cache_write_tokens);
        $this->assertSame(1500, (int) $row->cache_write_5m_tokens);
        $this->assertSame(500, (int) $row->cache_write_1h_tokens);
        $this->assertSame(30000, (int) $row->cache_read_tokens);
        $this->assertSame('req_uji_123', $row->request_id);
        $this->assertFalse((bool) $row->is_error);

        // 1500×2 + 95×10 + 1500×2,5 + 500×4 + 30000×0,2 = 15.700 → $0,0157.
        $this->assertMoney('0.0157000000', $row->cost_usd);
        // (2000 + 30000)×2 − (3750 + 2000 + 6000) = 52.250 → $0,05225 hemat.
        $this->assertMoney('0.0522500000', $row->cache_savings_usd);

        // chatbot_messages tetap mencatat seperti sebelumnya.
        $answer = ChatbotMessage::assistant()->firstOrFail();
        $this->assertSame(1500, $answer->input_tokens);
        $this->assertSame(95, $answer->output_tokens);
    }

    // ── Panggilan gagal ikut tercatat ────────────────────────────

    public function test_panggilan_yang_ditolak_hulu_tercatat_sebagai_galat(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)]);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->assertOk()
            ->assertJsonPath('reply', 'Maaf, asisten sedang sibuk. Coba lagi sebentar.');

        $row = DB::table('chatbot_usage_ledger')->sole();
        $this->assertTrue((bool) $row->is_error);
        $this->assertSame(529, (int) $row->http_status);
        $this->assertSame('overloaded_error', $row->error_type);
        $this->assertMoney('0', $row->cost_usd);
    }

    public function test_jaringan_putus_tetap_tercatat_dan_pegawai_menerima_balasan_cadangan(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timeout'));

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->assertOk()
            ->assertJsonPath('reply', 'Maaf, asisten sedang sibuk. Coba lagi sebentar.');

        $row = DB::table('chatbot_usage_ledger')->sole();
        $this->assertTrue((bool) $row->is_error);
        $this->assertSame('connection_failed', $row->error_type);
    }

    public function test_aliran_yang_gagal_sebelum_teks_tercatat_sebagai_galat(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['type' => 'overloaded_error']], 529)]);

        $this->actingAs(User::factory()->create())
            ->post('/api/chatbot/stream', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->streamedContent();

        $row = DB::table('chatbot_usage_ledger')->sole();
        $this->assertTrue((bool) $row->is_error);
        $this->assertSame('overloaded_error', $row->error_type);
    }

    // ── Kriteria 10: buku besar gagal, jawaban tetap normal ──────

    public function test_tabel_buku_besar_hilang_jawaban_tetap_normal(): void
    {
        $this->echoModel();
        Schema::drop('chatbot_usage_ledger');

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->assertOk()
            ->assertJsonPath('reply', 'Cuti tahunan 12 hari kerja.');

        $this->assertSame(ChatbotMessage::ANSWERED, ChatbotMessage::assistant()->firstOrFail()->outcome);
    }

    public function test_penulis_buku_besar_melempar_galat_jawaban_mengalir_tetap_normal(): void
    {
        $this->mock(UsageLedger::class, fn ($mock) => $mock->shouldReceive('record')->andThrow(new RuntimeException('disk penuh')));

        Http::fake(['api.anthropic.com/*' => Http::response(
            "event: message_start\ndata: ".json_encode(['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5', 'usage' => ['input_tokens' => 10]]])."\n\n"
            ."event: content_block_delta\ndata: ".json_encode(['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'Cuti tahunan 12 hari kerja.']])."\n\n"
            ."event: message_stop\ndata: ".json_encode(['type' => 'message_stop'])."\n\n",
            200,
            ['Content-Type' => 'text/event-stream'],
        )]);

        $body = $this->actingAs(User::factory()->create())
            ->post('/api/chatbot/stream', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->streamedContent();

        $this->assertStringContainsString('Cuti tahunan 12 hari kerja.', $body);
        $this->assertStringNotContainsString('event: error', $body);
        $this->assertStringContainsString('event: done', $body);
    }

    public function test_model_tanpa_tarif_dicatat_berbiaya_nol_dan_ditandai(): void
    {
        config(['services.anthropic.model' => 'claude-model-baru']);
        $this->echoModel();

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->assertOk();

        $row = DB::table('chatbot_usage_ledger')->sole();
        $this->assertNull($row->price_id);
        $this->assertMoney('0', $row->cost_usd);

        $report = app(UsageReport::class)->build(UsageFilter::fromRequest(request()));
        $this->assertSame(['claude-model-baru'], array_column($report['quality']['unpriced'], 'key'));
    }

    public function test_id_model_bertanggal_memakai_tarif_tanpa_tanggalnya(): void
    {
        config(['services.anthropic.model' => 'claude-haiku-4-5-20251001']);
        $this->echoModel(['input_tokens' => 1_000_000, 'output_tokens' => 0]);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->assertOk();

        $row = DB::table('chatbot_usage_ledger')->sole();
        $this->assertSame('claude-haiku-4-5-20251001', $row->model);
        $this->assertMoney('1.0000000000', $row->cost_usd);   // Haiku 4.5: $1 per juta token input
    }
}
