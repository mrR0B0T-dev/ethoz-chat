<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Models\ChatbotMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Kontrak aliran SSE /api/chatbot/stream: delta → sources → suggestions →
 * done, dengan error yang menutup koneksi rapi — dan jalur JSON yang tetap
 * berbentuk sama.
 */
class StreamContractTest extends TestCase
{
    use RefreshDatabase;

    protected const REFUSAL = 'Maaf, informasi tersebut tidak saya temukan pada dokumen perusahaan yang tersedia.';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.key' => 'sk-ant-test',
            'services.anthropic.model' => 'claude-sonnet-5',
        ]);
    }

    protected function seedJabatan(string $nama, string $wewenang): void
    {
        $upper = mb_strtoupper($nama);

        ChatbotKnowledge::create([
            'title' => "JOB DESCRIPTION — {$upper} — Pemegang",
            'content' => "JOB DESCRIPTION — {$upper} — Pemegang\nNama jabatan: {$nama}\n\n"
                ."A. RINGKASAN PEKERJAAN — {$nama} (Pemegang)\nTujuan posisi {$nama}: melayani operasional.\n\n"
                ."C. TUGAS DAN TANGGUNG JAWAB — {$nama} (Pemegang)\n1. Menjalankan tugas harian.\n\n"
                ."D. WEWENANG — {$nama} (Pemegang)\nWewenang finansial {$nama}:\n- {$wewenang}\n\n"
                ."E. KUALIFIKASI UMUM — {$nama} (Pemegang)\nPendidikan: SMA",
        ]);
    }

    /**
     * Badan SSE persis bentuk Anthropic: berpikir dulu, lalu teks.
     *
     * @param  list<string>  $pieces
     */
    protected function sse(array $pieces, bool $complete = true, bool $errorMidway = false): string
    {
        $events = [
            ['message_start', ['type' => 'message_start', 'message' => [
                'model' => 'claude-sonnet-5', 'usage' => ['input_tokens' => 1500, 'output_tokens' => 1],
            ]]],
            ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']]],
            ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'PIKIRAN-INTERNAL']]],
            ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'TANDA-TANGAN']]],
            ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
            ['ping', ['type' => 'ping']],
        ];

        foreach ($pieces as $i => $piece) {
            $events[] = ['content_block_delta', ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => $piece]]];

            if ($errorMidway && $i === 0) {
                $events[] = ['error', ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]];
            }
        }

        if ($complete) {
            $events[] = ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 95]]];
            $events[] = ['message_stop', ['type' => 'message_stop']];
        }

        return implode('', array_map(
            fn (array $e) => "event: {$e[0]}\ndata: ".json_encode($e[1])."\n\n",
            $events,
        ));
    }

    protected function fakeUpstream(string $body): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
    }

    protected function stream(string $question): string
    {
        return $this->actingAs(User::factory()->create())
            ->post('/api/chatbot/stream', ['messages' => [['role' => 'user', 'content' => $question]]])
            ->streamedContent();
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    protected function events(string $body): array
    {
        preg_match_all('/^event: (\S+)\ndata: (.*)$/m', $body, $m, PREG_SET_ORDER);

        return array_map(fn (array $x) => [$x[1], json_decode($x[2], true)], $m);
    }

    // ── Urutan dan isi peristiwa ─────────────────────────────────

    public function test_peristiwa_mengikuti_kontrak(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        $this->fakeUpstream($this->sse(['**Perihal: Wewenang**', "\n- \"Dapat mengusulkan pengisian bahan bakar.\""]));

        $events = $this->events($this->stream('Apa wewenang Staff Driver?'));
        $names = array_column($events, 0);

        $this->assertSame(['meta', 'delta', 'delta', 'sources', 'suggestions', 'done'], $names);
        $this->assertSame(['JOB DESCRIPTION — STAFF DRIVER — Pemegang'], $events[3][1]['sources']);
        $this->assertSame([
            ['label' => 'Ringkasan Pekerjaan', 'question' => 'Apa ringkasan pekerjaan Staff Driver?'],
            ['label' => 'Tugas dan Tanggung Jawab', 'question' => 'Apa tugas dan tanggung jawab Staff Driver?'],
            ['label' => 'Kualifikasi Umum', 'question' => 'Apa kualifikasi umum Staff Driver?'],
        ], $events[4][1]['suggestions']);

        // id pesan tetap dikirim di awal dan di akhir (aplikasi versi lama).
        $id = ChatbotMessage::assistant()->firstOrFail()->id;
        $this->assertSame($id, $events[0][1]['message_id']);
        $this->assertSame($id, $events[5][1]['message_id']);
    }

    public function test_hanya_teks_yang_diteruskan(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        $this->fakeUpstream($this->sse(['Jawaban.']));

        $body = $this->stream('Apa wewenang Staff Driver?');

        $this->assertStringNotContainsString('PIKIRAN-INTERNAL', $body);
        $this->assertStringNotContainsString('TANDA-TANGAN', $body);
        $this->assertSame('Jawaban.', ChatbotMessage::assistant()->firstOrFail()->content);
    }

    public function test_pemakaian_token_dari_peristiwa_akhir(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        $this->fakeUpstream($this->sse(['Jawaban.']));

        $this->stream('Apa wewenang Staff Driver?');

        $answer = ChatbotMessage::assistant()->firstOrFail();
        $this->assertSame(1500, $answer->input_tokens);   // message_start
        $this->assertSame(95, $answer->output_tokens);    // message_delta terakhir, bukan 1
        $this->assertSame('claude-sonnet-5', $answer->model);
    }

    // ── Gagal di tengah jalan ────────────────────────────────────

    public function test_hulu_putus_di_tengah_jawaban_menyisakan_teks_dan_mengirim_error(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        // Tanpa message_stop: koneksi hulu terputus setelah dua potongan.
        $this->fakeUpstream($this->sse(['Bagian pertama. ', 'Bagian kedua.'], complete: false));

        $events = $this->events($this->stream('Apa wewenang Staff Driver?'));

        $this->assertSame(['meta', 'delta', 'delta', 'error', 'done'], array_column($events, 0));
        $this->assertSame('Jawaban terputus sebelum selesai. Silakan coba lagi.', $events[3][1]['message']);

        $answer = ChatbotMessage::assistant()->firstOrFail();
        $this->assertSame('Bagian pertama. Bagian kedua.', $answer->content);
        $this->assertSame(ChatbotMessage::FALLBACK, $answer->outcome);
    }

    public function test_galat_hulu_di_tengah_aliran_menutup_dengan_error(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        $this->fakeUpstream($this->sse(['Bagian pertama. ', 'tidak pernah sampai'], errorMidway: true));

        $events = $this->events($this->stream('Apa wewenang Staff Driver?'));
        $names = array_column($events, 0);

        $this->assertSame(['meta', 'delta', 'error', 'done'], $names);
        $this->assertStringNotContainsString('tidak pernah sampai', json_encode($events));
    }

    public function test_gagal_sebelum_ada_teks_membawa_pesan_dan_reply(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['type' => 'overloaded_error']], 529)]);

        $events = $this->events($this->stream('Apa wewenang Staff Driver?'));
        $error = $events[1][1];

        $this->assertSame(['meta', 'error', 'done'], array_column($events, 0));
        $this->assertSame('Maaf, asisten sedang sibuk. Coba lagi sebentar.', $error['message']);
        // "reply" untuk aplikasi versi lama yang sudah terpasang.
        $this->assertSame($error['message'], $error['reply']);
    }

    // ── Penolakan ────────────────────────────────────────────────

    public function test_penolakan_model_tidak_membawa_sumber_dan_chip(): void
    {
        // Pencarian "menemukan" potongan lewat kata umum, lalu model menolak.
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        $this->fakeUpstream($this->sse([self::REFUSAL.' Silakan hubungi Tim Support HCMS untuk kepastiannya.']));

        $events = $this->events($this->stream('Berapa harga saham Staff Driver di bursa?'));
        $byName = array_column($events, 1, 0);

        $this->assertSame([], $byName['sources']['sources']);
        $this->assertSame([], $byName['suggestions']['suggestions']);
    }

    public function test_tanpa_bahan_sama_sekali_tetap_mengirim_sources_dan_suggestions_kosong(): void
    {
        Http::fake();

        $events = $this->events($this->stream('Berapa harga saham di bursa?'));

        $this->assertSame(['meta', 'delta', 'sources', 'suggestions', 'done'], array_column($events, 0));
        $this->assertSame([], $events[2][1]['sources']);
        $this->assertSame([], $events[3][1]['suggestions']);
        Http::assertNothingSent();
    }

    // ── Chip: pertanyaan utuh yang menjawab bagiannya ────────────

    public function test_chip_wewenang_mengirim_pertanyaan_utuh_dan_menjawab_bagian_itu(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        $this->seedJabatan('Staff Messenger', 'Dapat menolak pengiriman tanpa tanda terima.');
        $this->fakeUpstream($this->sse(['Jawaban.']));

        $events = $this->events($this->stream('Apa job description Staff Driver?'));
        $chips = array_column($events, 1, 0)['suggestions']['suggestions'];
        $chip = collect($chips)->firstWhere('label', 'Wewenang');

        $this->assertSame('Apa wewenang Staff Driver?', $chip['question']);

        // Mengetuk chip = mengirim pertanyaannya sebagai pesan biasa.
        $this->stream($chip['question']);

        $prompts = Http::recorded()->map(fn (array $pair) => $pair[0]['system']);
        $konteks = substr($prompts->last(), (int) strrpos($prompts->last(), '<KONTEKS>'));

        $this->assertStringContainsString('D. WEWENANG — Staff Driver', $konteks);
        $this->assertStringContainsString('Dapat mengusulkan pengisian bahan bakar.', $konteks);
        $this->assertStringNotContainsString('Staff Messenger', $konteks);
    }

    // ── Transport ────────────────────────────────────────────────

    public function test_header_aliran_mencegah_buffer_proxy(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        $this->fakeUpstream($this->sse(['Jawaban.']));

        $response = $this->actingAs(User::factory()->create())
            ->post('/api/chatbot/stream', ['messages' => [['role' => 'user', 'content' => 'Apa wewenang Staff Driver?']]]);

        $response->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
        $response->assertHeader('X-Accel-Buffering', 'no');
        $response->assertHeader('Connection', 'keep-alive');
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));
        $response->streamedContent();
    }

    public function test_rute_aliran_memakai_auth_dan_throttle_yang_sama_dengan_send(): void
    {
        $send = Route::getRoutes()->getByName('api.chatbot.send')->gatherMiddleware();
        $stream = Route::getRoutes()->getByName('api.chatbot.stream')->gatherMiddleware();

        $this->assertContains('auth:sanctum', $stream);
        $this->assertContains('throttle:30,1', $stream);
        $this->assertEqualsCanonicalizing($send, $stream);
    }

    public function test_endpoint_json_tetap_berbentuk_sama(): void
    {
        $this->seedJabatan('Staff Driver', 'Dapat mengusulkan pengisian bahan bakar.');
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Jawaban.']]])]);

        $response = $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => 'Apa wewenang Staff Driver?']]])
            ->assertOk();

        // Empat kunci lama tetap ada, berurutan, dengan tipe yang sama —
        // aplikasi yang sudah terpasang membacanya. Satu-satunya tambahan
        // adalah keterangan berlaku sumber, di belakang.
        $this->assertSame(
            ['reply', 'conversation_id', 'message_id', 'sources', 'source_details'],
            array_keys($response->json()),
        );
        $this->assertIsList($response->json('sources'));
        $this->assertSame('Jawaban.', $response->json('reply'));
    }
}
