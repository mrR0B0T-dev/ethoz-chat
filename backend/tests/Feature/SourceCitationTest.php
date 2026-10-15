<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Models\ChatbotMessage;
use App\Models\User;
use App\Services\ChatbotService;
use App\Services\SourceMarker;
use App\Services\SourceMarkerStream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Sumber jawaban = dokumen yang DIKUTIP, bukan dokumen yang dicari.
 *
 * Kasus asalnya: "Bagaimana kalau lupa absen?" menemukan job description
 * Staff HRIS (tugasnya menyebut absensi berkali-kali) di samping pedoman yang
 * benar-benar mengatur lupa absen. Model mengutip pedomannya, tetapi daftar
 * sumber menampilkan job description itu lebih dulu — dan pedoman yang
 * dikutip tergeser ke balik elipsis.
 *
 * Kini model menutup jawabannya dengan [SUMBER: …], server membaca lalu
 * membuangnya, dan hanya entri yang dinyatakan dipakai yang dikirim sebagai
 * sumber. Penanda itu tidak boleh terlihat pegawai di jalur mana pun.
 */
class SourceCitationTest extends TestCase
{
    use RefreshDatabase;

    protected const PERTANYAAN = 'Bagaimana kalau lupa absen?';

    protected const PEDOMAN = 'PEDOMAN PELAKSANAAN - Presensi 2023';

    protected const HRIS = 'JOB DESCRIPTION — STAFF HRIS — Dewi Lestari';

    protected const KUTIPAN = '"Pegawai yang lupa melakukan absen datang atau pulang wajib mengajukan koreksi absen melalui aplikasi HCMS."';

    protected ChatbotKnowledge $pedoman;

    protected ChatbotKnowledge $hris;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.key' => 'sk-ant-test',
            'services.anthropic.model' => 'claude-sonnet-5',
        ]);
    }

    /** Dua entri yang sama-sama ditemukan pertanyaan lupa absen. */
    protected function seedLupaAbsen(): void
    {
        $this->pedoman = ChatbotKnowledge::create([
            'title' => self::PEDOMAN,
            'content' => "Pasal 5 Lupa Absen\n"
                .'Pegawai yang lupa melakukan absen datang atau pulang wajib mengajukan koreksi absen '
                .'melalui aplikasi HCMS.',
        ]);

        // Tugasnya menyebut absen/absensi berkali-kali — inilah yang dulu
        // ikut tercantum sebagai sumber walau tidak dikutip sama sekali.
        $this->hris = ChatbotKnowledge::create([
            'title' => self::HRIS,
            'content' => "JOB DESCRIPTION — STAFF HRIS — Dewi Lestari\nNama jabatan: Staff HRIS\n"
                ."C. TUGAS DAN TANGGUNG JAWAB\n"
                ."1. Mengelola data absensi pegawai.\n2. Memeriksa absensi harian.\n"
                ."3. Merekap absensi bulanan.\n4. Menindaklanjuti koreksi absen pegawai yang lupa.",
        ]);
    }

    protected function user(): User
    {
        return User::factory()->create();
    }

    protected function fakeJson(string $text, string $stopReason = 'end_turn'): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => $stopReason,
        ])]);
    }

    /**
     * Badan SSE berbentuk Anthropic, teksnya dipotong per $pieces.
     *
     * @param  list<string>  $pieces
     */
    protected function fakeStream(array $pieces, bool $complete = true, string $stopReason = 'end_turn'): void
    {
        $events = [['message_start', ['type' => 'message_start', 'message' => [
            'model' => 'claude-sonnet-5', 'usage' => ['input_tokens' => 1000, 'output_tokens' => 1],
        ]]]];

        foreach ($pieces as $piece) {
            $events[] = ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0,
                'delta' => ['type' => 'text_delta', 'text' => $piece]]];
        }

        if ($complete) {
            $events[] = ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason],
                'usage' => ['output_tokens' => 50]]];
            $events[] = ['message_stop', ['type' => 'message_stop']];
        }

        $body = implode('', array_map(
            fn (array $e) => "event: {$e[0]}\ndata: ".json_encode($e[1])."\n\n",
            $events,
        ));

        Http::fake(['api.anthropic.com/*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
    }

    protected function send(string $question = self::PERTANYAAN): array
    {
        return $this->actingAs($this->user())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => $question]]])
            ->assertOk()
            ->json();
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    protected function stream(string $question = self::PERTANYAAN): array
    {
        $body = $this->actingAs($this->user())
            ->post('/api/chatbot/stream', ['messages' => [['role' => 'user', 'content' => $question]]])
            ->streamedContent();

        preg_match_all('/^event: (\S+)\ndata: (.*)$/m', $body, $m, PREG_SET_ORDER);

        return array_map(fn (array $x) => [$x[1], json_decode($x[2], true)], $m);
    }

    /** Seluruh teks yang tampil di layar pegawai dari satu aliran. */
    protected function shownText(array $events): string
    {
        return implode('', array_map(
            fn (array $e) => $e[1]['text'] ?? '',
            array_filter($events, fn (array $e) => $e[0] === 'delta'),
        ));
    }

    protected function sourcesEvent(array $events): array
    {
        return array_column($events, 1, 0)['sources']['sources'];
    }

    /** System prompt yang benar-benar dikirim ke model. */
    protected function sentPrompt(): string
    {
        return Http::recorded()->last()[0]['system'];
    }

    // ── Prompt: setiap dokumen bernomor, judul tetap tidak dikirim ────

    public function test_setiap_dokumen_bernomor_tanpa_judul(): void
    {
        $this->seedLupaAbsen();

        $prompt = app(ChatbotService::class)->buildSystemPrompt(self::PERTANYAAN);

        $this->assertStringContainsString('sumber="'.$this->pedoman->id.'"', $prompt);
        $this->assertStringContainsString('sumber="'.$this->hris->id.'"', $prompt);

        // Judul tetap tidak sampai ke model (Aturan 5): nomornya
        // diterjemahkan kembali menjadi judul di sisi server.
        $this->assertStringNotContainsString(self::PEDOMAN, $prompt);
    }

    public function test_instruksi_penanda_menjadi_bagian_terakhir_prompt(): void
    {
        $this->seedLupaAbsen();

        $prompt = app(ChatbotService::class)->buildSystemPrompt(self::PERTANYAAN);

        $this->assertStringContainsString('# PENANDA SUMBER', $prompt);
        $this->assertStringContainsString('[SUMBER: -]', $prompt);
        $this->assertGreaterThan(strrpos($prompt, '</KONTEKS>'), strpos($prompt, '# PENANDA SUMBER'));
        $this->assertStringEndsWith('tetap wajib diakhiri dengannya.', trim($prompt));
    }

    // ── 1. Hanya dokumen yang dikutip yang menjadi sumber ─────────────

    public function test_lupa_absen_hanya_mengutip_pedoman_lewat_json(): void
    {
        $this->seedLupaAbsen();
        $this->fakeJson(self::KUTIPAN."\n\n[SUMBER: {$this->pedoman->id}]");

        $json = $this->send();

        // Prasyarat kasusnya: job description HRIS memang ikut DITEMUKAN.
        $this->assertStringContainsString('Mengelola data absensi pegawai.', $this->sentPrompt());

        $this->assertSame([self::PEDOMAN], $json['sources']);
        $this->assertSame([self::PEDOMAN], ChatbotMessage::assistant()->firstOrFail()->sources);
    }

    public function test_lupa_absen_hanya_mengutip_pedoman_lewat_aliran(): void
    {
        $this->seedLupaAbsen();
        $this->fakeStream([self::KUTIPAN, "\n\n[SUMBER: ", (string) $this->pedoman->id, ']']);

        $events = $this->stream();

        $this->assertStringContainsString('Mengelola data absensi pegawai.', $this->sentPrompt());
        $this->assertSame([self::PEDOMAN], $this->sourcesEvent($events));
        $this->assertSame([self::PEDOMAN], ChatbotMessage::assistant()->firstOrFail()->sources);
    }

    // ── 2. Penanda tidak pernah terlihat pegawai ──────────────────────

    public function test_penanda_tidak_ada_di_balasan_json_maupun_riwayat(): void
    {
        $this->seedLupaAbsen();
        $this->fakeJson(self::KUTIPAN."\n\n[SUMBER: {$this->pedoman->id}]");

        $user = $this->user();
        $json = $this->actingAs($user)
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => self::PERTANYAAN]]])
            ->json();

        $this->assertSame(self::KUTIPAN, $json['reply']);

        // Riwayat yang dibuka ulang membaca isi yang tersimpan.
        $history = $this->actingAs($user)
            ->getJson('/api/chatbot/conversations/'.$json['conversation_id'])
            ->json('messages');

        $this->assertStringNotContainsStringIgnoringCase('[SUMBER', json_encode($history, JSON_UNESCAPED_UNICODE));
    }

    public function test_penanda_yang_tiba_sepotong_demi_sepotong_tidak_pernah_tampil(): void
    {
        $this->seedLupaAbsen();
        // Pecahan terburuk: setiap karakter penanda datang sendiri-sendiri.
        $pieces = [self::KUTIPAN, "\n\n"];
        foreach (mb_str_split("[SUMBER: {$this->pedoman->id}]") as $char) {
            $pieces[] = $char;
        }
        $this->fakeStream($pieces);

        $events = $this->stream();

        foreach ($events as [$name, $data]) {
            if ($name === 'delta') {
                $this->assertStringNotContainsString('[', $data['text'], 'potongan penanda bocor: '.$data['text']);
            }
        }

        $this->assertSame(self::KUTIPAN."\n\n", $this->shownText($events));
        $this->assertSame(self::KUTIPAN, ChatbotMessage::assistant()->firstOrFail()->content);
        $this->assertSame([self::PEDOMAN], $this->sourcesEvent($events));
    }

    public function test_penanda_yang_ditempel_di_ujung_kalimat_juga_dibuang(): void
    {
        $this->seedLupaAbsen();
        $this->fakeStream([self::KUTIPAN.' [SUMB', 'ER: '.$this->pedoman->id.']']);

        $events = $this->stream();

        $this->assertStringNotContainsStringIgnoringCase('sumb', $this->shownText($events));
        $this->assertSame([self::PEDOMAN], $this->sourcesEvent($events));
    }

    public function test_aliran_putus_di_tengah_penanda_tidak_menampilkan_potongannya(): void
    {
        $this->seedLupaAbsen();
        // Koneksi hulu putus tepat saat penanda baru separuh terkirim.
        $this->fakeStream([self::KUTIPAN, "\n\n[SUMB"], complete: false);

        $events = $this->stream();

        $this->assertSame(['meta', 'delta', 'delta', 'error', 'done'], array_column($events, 0));
        $this->assertStringNotContainsString('[', $this->shownText($events));
        $this->assertSame(self::KUTIPAN, ChatbotMessage::assistant()->firstOrFail()->content);
    }

    public function test_kurung_biasa_tetap_tampil_utuh(): void
    {
        $this->seedLupaAbsen();
        // Penanda potongan kutipan (Aturan 2) dan kutipan berkurung siku
        // bukan penanda sumber — keduanya harus tetap sampai ke pegawai.
        $text = '"Pegawai yang lupa [...] wajib mengajukan koreksi." Unit [Sumber Daya Manusia] memprosesnya.';
        $this->fakeStream([$text, "\n[SUMBER: {$this->pedoman->id}]"]);

        $events = $this->stream();

        $this->assertSame($text."\n", $this->shownText($events));
    }

    // ── 3. Penanda tidak ada → perilaku lama, tercatat di log ─────────

    public function test_tanpa_penanda_kembali_ke_seluruh_hasil_pencarian_dan_dicatat(): void
    {
        $this->seedLupaAbsen();
        Log::spy();
        $this->fakeJson(self::KUTIPAN);

        $json = $this->send();

        $this->assertEqualsCanonicalizing([self::PEDOMAN, self::HRIS], $json['sources']);

        Log::shouldHaveReceived('debug')->withArgs(fn (string $message, array $context) => str_contains($message, 'penanda sumber tidak ada')
            && $context['status'] === 'missing'
            && $context['message_id'] === $json['message_id']);
    }

    public function test_penanda_tak_terbaca_juga_kembali_ke_perilaku_lama(): void
    {
        $this->seedLupaAbsen();
        // Model menulis judul alih-alih nomor.
        $this->fakeStream([self::KUTIPAN, "\n[SUMBER: Pedoman Presensi]"]);

        $events = $this->stream();

        $this->assertEqualsCanonicalizing([self::PEDOMAN, self::HRIS], $this->sourcesEvent($events));
        $this->assertStringNotContainsString('SUMBER', $this->shownText($events));
    }

    public function test_nomor_yang_tidak_dikirim_diabaikan(): void
    {
        $this->seedLupaAbsen();
        $this->fakeJson(self::KUTIPAN."\n[SUMBER: 999999, {$this->pedoman->id}]");

        $this->assertSame([self::PEDOMAN], $this->send()['sources']);
    }

    public function test_hanya_nomor_asing_kembali_ke_perilaku_lama(): void
    {
        $this->seedLupaAbsen();
        $this->fakeJson(self::KUTIPAN."\n[SUMBER: 999999]");

        $this->assertEqualsCanonicalizing([self::PEDOMAN, self::HRIS], $this->send()['sources']);
    }

    public function test_penanda_terpotong_max_tokens_tidak_dipercaya(): void
    {
        $this->seedLupaAbsen();
        // "[SUMBER: 1" bisa jadi "[SUMBER: 12]" yang terpotong — angka
        // separuhnya tidak boleh menunjuk dokumen lain.
        $this->fakeStream([self::KUTIPAN, "\n[SUMBER: {$this->pedoman->id}"], stopReason: 'max_tokens');

        $events = $this->stream();

        $this->assertEqualsCanonicalizing([self::PEDOMAN, self::HRIS], $this->sourcesEvent($events));
        $this->assertStringNotContainsString('SUMBER', $this->shownText($events));
    }

    // ── 4. [SUMBER: -] → tanpa sumber ─────────────────────────────────

    // Http::fake() bertumpuk — stub pertama yang menang — jadi tiap jalur
    // diuji di pengujiannya sendiri.

    public function test_sumber_strip_berarti_tanpa_sumber_lewat_json(): void
    {
        $this->seedLupaAbsen();
        $this->fakeJson("Ketentuannya tidak saya temukan secara khusus.\n[SUMBER: -]");

        $json = $this->send();

        $this->assertSame([], $json['sources']);
        $this->assertSame('Ketentuannya tidak saya temukan secara khusus.', $json['reply']);
    }

    public function test_sumber_strip_berarti_tanpa_sumber_lewat_aliran(): void
    {
        $this->seedLupaAbsen();
        $this->fakeStream(["Ketentuannya tidak saya temukan secara khusus.\n", '[SUMBER: -]']);

        $this->assertSame([], $this->sourcesEvent($this->stream()));
    }

    public function test_penolakan_tanpa_penanda_pun_tanpa_sumber(): void
    {
        $this->seedLupaAbsen();
        // Model menolak (Aturan 6) dan lupa menulis penanda: jangan sampai
        // fallback menampilkan sumber di bawah "tidak saya temukan".
        $this->fakeJson((string) config('chatbot.grounded.refusal'));

        $this->assertSame([], $this->send()['sources']);
    }

    // ── 5. Dua sumber, urutan model yang dipakai ──────────────────────

    public function test_dua_sumber_mengikuti_urutan_pernyataan_model_lewat_json(): void
    {
        $this->seedLupaAbsen();
        // Urutan lama mengikuti abjad judul (JOB … sebelum PEDOMAN …). Model
        // menyatakan pedoman lebih dulu — itulah yang harus tampil.
        $this->fakeJson(self::KUTIPAN."\n[SUMBER: {$this->pedoman->id}, {$this->hris->id}]");

        $this->assertSame([self::PEDOMAN, self::HRIS], $this->send()['sources']);
    }

    public function test_dua_sumber_mengikuti_urutan_pernyataan_model_lewat_aliran(): void
    {
        $this->seedLupaAbsen();
        $this->fakeStream([self::KUTIPAN, "\n[SUMBER: {$this->hris->id} {$this->pedoman->id}]"]);

        $this->assertSame([self::HRIS, self::PEDOMAN], $this->sourcesEvent($this->stream()));
    }

    // ── Diagnosis (Tugas 5) ───────────────────────────────────────────

    public function test_log_mencatat_yang_ditemukan_dan_yang_dipakai(): void
    {
        $this->seedLupaAbsen();
        Log::spy();
        $this->fakeJson(self::KUTIPAN."\n[SUMBER: {$this->pedoman->id}]");

        $this->send();

        Log::shouldHaveReceived('debug')->withArgs(function (string $message, array $context) {
            return $message === 'Chatbot: sumber jawaban.'
                && $context['status'] === 'declared'
                && $context['declared'] === [$this->pedoman->id]
                && in_array($this->hris->id, $context['retrieved'], true)
                && $context['unused'] === [$this->hris->id]
                && $context['unknown'] === [];
        });
    }

    // ── Pembaca penanda ───────────────────────────────────────────────

    public function test_penanda_dibaca_dengan_toleran(): void
    {
        foreach ([
            '[SUMBER: 12, 87]' => [12, 87],
            '[sumber:12 87]' => [12, 87],
            '[ SUMBER : 12 ,87 ]' => [12, 87],
            '[SUMBER: 12, 87' => [12, 87],          // kurung tutup hilang
            '[SUMBER: #12; #87]' => [12, 87],
            '[SUMBER: doc_12_c03, doc_87_jd01]' => [12, 87],
            '[SUMBER: 12 dan 12, 87]' => [12, 87],  // ganda dibuang
        ] as $marker => $ids) {
            $this->assertSame(['none' => false, 'ids' => $ids], SourceMarker::parse($marker), $marker);
        }

        foreach (['[SUMBER: -]', '[sumber: –]', '[SUMBER:-'] as $marker) {
            $this->assertSame(['none' => true, 'ids' => []], SourceMarker::parse($marker), $marker);
        }

        foreach (['[SUMBER: ]', '[SUMBER: Pedoman Cuti]', '[Sumber Daya Manusia]'] as $marker) {
            $this->assertNull(SourceMarker::parse($marker), $marker);
        }
    }

    /**
     * Penyaring hanya pernah MENAMBAH teks yang tampil, tidak pernah menarik
     * kembali. Maka cukup memeriksa hasil akhirnya: bila hasil akhir bersih,
     * tidak ada keadaan di tengah jalan yang pernah memperlihatkan penanda.
     * Diuji pada SETIAP titik potong yang mungkin.
     */
    public function test_penyaring_bersih_pada_setiap_titik_potong(): void
    {
        $answer = "Ketentuannya:\n- \"Koreksi [...] lewat HCMS.\" Lihat [Halaman 3] dan [tautan](https://x.id).\n";

        foreach (["\n[SUMBER: 12, 87]", ' [sumber: 12]', "\n[ SUMBER : -]", "\n[SUMBER: 12, 8"] as $marker) {
            $raw = $answer.$marker;

            for ($cut = 0; $cut <= strlen($raw); $cut++) {
                $stream = new SourceMarkerStream;
                $shown = $stream->push(substr($raw, 0, $cut)).$stream->push(substr($raw, $cut)).$stream->finish();

                $this->assertSame(rtrim($answer), rtrim($shown), "dipotong di {$cut}: ".json_encode($marker));
                $this->assertCount(1, $stream->markers());
            }
        }
    }
}
