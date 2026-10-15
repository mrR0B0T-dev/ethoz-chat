<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Models\User;
use App\Services\FollowUpResolver;
use App\Services\JobdescLocator;
use App\Services\KnowledgeRetriever;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pertanyaan lanjutan: "ya boleh", "ya", "kalau wewenangnya?".
 *
 * Laporan bug: setelah asisten menawarkan "range nilai Competency atau Core
 * Values", balasan "ya boleh" dan "ya" dijawab penolakan baku — pencarian
 * dokumen hanya membaca pesan terakhir, dan pesan itu tidak memuat satu pun
 * kata yang bisa dicari.
 */
class FollowUpTest extends TestCase
{
    use RefreshDatabase;

    protected const MODEL_JAWAB = 'claude-sonnet-5';

    protected const MODEL_TULIS_ULANG = 'claude-haiku-5-5';

    protected const JAWABAN = 'Berikut range nilai Competency dan Core Values.';

    /** Jawaban KPI yang ditutup tawaran — persis bentuk di laporan bug. */
    protected const JAWABAN_KPI = "Berikut range nilai KPI yang tertulis di dokumen:\n\n"
        ."**Perihal: Range Nilai Key Performance Indicator (KPI)**\n"
        ."- \"Nilai 1: Tidak memperlihatkan kinerja yang diharapkan. Realisasi: R < 75% dari target.\"\n"
        ."- \"Nilai 5: Menunjukkan kinerja yang istimewa. Realisasi: R > 120%.\"\n\n"
        .'Kalau kamu butuh penjelasan terkait range nilai Competency atau Core Values juga, tinggal bilang ya.';

    protected const JAWABAN_JOBDESC = "Berikut job description Staff Driver:\n\n"
        ."**Perihal: Nama Jabatan**\n- \"Staff Driver\"\n\n"
        ."**Perihal: Pemilik Jabatan**\n- \"Aditia Pradana (Staff Driver)\"";

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.key' => 'sk-ant-test',
            'services.anthropic.model' => self::MODEL_JAWAB,
            'services.anthropic.rewrite_model' => self::MODEL_TULIS_ULANG,
        ]);
    }

    // ── Bahan ────────────────────────────────────────────────────

    protected function seedPenilaian(): void
    {
        ChatbotKnowledge::create([
            'title' => 'PEDOMAN PELAKSANAAN - BDP Easy 2024',
            'content' => "II.C. RANGE NILAI — Pedoman Pelaksanaan BDP Easy\n\n"
                ."1. Key Performance Indicator\n"
                ."Range nilai Key Performance Indicator (KPI), dari nilai 0 sampai 5:\n"
                ."- Nilai 1: Tidak memperlihatkan kinerja yang diharapkan. Realisasi: R < 75% dari target.\n\n"
                ."2. Competency\n"
                ."Range nilai Competency, dari nilai 0 sampai 5:\n"
                ."- Nilai 1: Belum memenuhi ekspektasi. Realisasi: R < 30% dari target.\n\n"
                ."3. Core Values\n"
                ."Range nilai Core Values, dengan skala dari \"Selalu\" sampai \"Tidak Pernah\":\n"
                .'- A = 10: Selalu menerapkan values',
        ]);
    }

    protected function seedCuti(): void
    {
        ChatbotKnowledge::create([
            'title' => 'PEDOMAN PELAKSANAAN - Cuti Pegawai 2022',
            'content' => 'Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja dalam satu tahun.',
        ]);
    }

    /** Satu jabatan dalam format hasil pemecahan berkas jobdesc. */
    protected function seedJabatan(string $jabatan, string $pemilik, string $wewenang): void
    {
        $upper = mb_strtoupper($jabatan);

        ChatbotKnowledge::create([
            'title' => "JOB DESCRIPTION — {$upper} — {$pemilik}",
            'content' => "JOB DESCRIPTION — {$upper} — {$pemilik}\n"
                ."Nama jabatan: {$jabatan}\n"
                ."Pemilik jabatan: {$pemilik} ({$jabatan})\n\n"
                ."D. WEWENANG — {$jabatan} ({$pemilik})\n"
                ."Wewenang finansial {$jabatan}:\n- {$wewenang}\n\n"
                ."F. PERNYATAAN DAN PENANDATANGAN — {$jabatan} ({$pemilik})\n"
                ."Pemilik jabatan: {$pemilik} ({$jabatan})",
        ]);
    }

    protected function seedDuaJabatan(): void
    {
        $this->seedJabatan('Staff Driver', 'Aditia Pradana', 'Dapat mengusulkan pengisian bahan bakar kendaraan.');
        $this->seedJabatan('Staff Messenger', 'Fauzan', 'Dapat menolak pengiriman dokumen tanpa tanda terima.');
    }

    /** Percakapan persis laporan bug: tanya KPI, dijawab + ditawari, lalu $balasan. */
    protected function tawaran(string $balasan): array
    {
        return [
            ['role' => 'user', 'content' => 'Berapa range nilai KPI?'],
            ['role' => 'assistant', 'content' => self::JAWABAN_KPI],
            ['role' => 'user', 'content' => $balasan],
        ];
    }

    // ── Stub Anthropic ───────────────────────────────────────────

    /**
     * Permintaan ke model penulis ulang dijawab $rewrite; permintaan ke model
     * penjawab dijawab self::JAWABAN.
     *
     * @param  string|\Closure(): mixed  $rewrite  hasil tulis ulang, atau penghasil respons/galat
     */
    protected function fakeApi(string|\Closure $rewrite): void
    {
        Http::fake(function (ClientRequest $request) use ($rewrite) {
            if ($request['model'] === self::MODEL_TULIS_ULANG) {
                return is_string($rewrite) ? $this->teks($rewrite) : $rewrite();
            }

            return $this->teks(self::JAWABAN);
        });
    }

    protected function teks(string $text, string $stopReason = 'end_turn')
    {
        return Http::response([
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => $stopReason,
        ]);
    }

    protected function kirim(array $messages)
    {
        return $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => $messages]);
    }

    /**
     * Blok <KONTEKS> yang dikirim ke model PENJAWAB — harus dipanggil tepat
     * sekali.
     *
     * Hanya bloknya, bukan seluruh prompt: contoh few-shot di instruksi dasar
     * memuat kutipan cuti sendiri. Diambil dari kemunculan TERAKHIR karena
     * aturan-aturan di atasnya menyebut "<KONTEKS>" berkali-kali; substr(),
     * karena strrpos() mengembalikan offset byte.
     */
    protected function konteksJawab(): string
    {
        $sent = Http::recorded(fn (ClientRequest $r) => $r['model'] === self::MODEL_JAWAB);
        $this->assertCount(1, $sent, 'Model penjawab harus dipanggil tepat sekali.');

        $prompt = $sent->first()[0]['system'];

        return substr($prompt, (int) strrpos($prompt, '<KONTEKS>'));
    }

    protected function permintaanTulisUlang(): Collection
    {
        return Http::recorded(fn (ClientRequest $r) => $r['model'] === self::MODEL_TULIS_ULANG)
            ->map(fn (array $pair) => $pair[0]);
    }

    // ── Kriteria 1 & 2: "ya boleh" / "ya" atas tawaran ───────────

    public function test_ya_boleh_atas_tawaran_menemukan_competency_dan_core_values(): void
    {
        $this->seedPenilaian();
        $this->seedCuti();
        $this->fakeApi('Berapa range nilai Competency dan Core Values?');

        $this->kirim($this->tawaran('ya boleh'))
            ->assertOk()
            ->assertJsonPath('reply', self::JAWABAN)
            ->assertJsonPath('sources', ['PEDOMAN PELAKSANAAN - BDP Easy 2024']);

        $konteks = $this->konteksJawab();
        $this->assertStringContainsString('Range nilai Competency', $konteks);
        $this->assertStringContainsString('Range nilai Core Values', $konteks);
        $this->assertStringNotContainsString('Cuti tahunan diberikan', $konteks);
    }

    public function test_ya_saja_berperilaku_sama(): void
    {
        $this->seedPenilaian();
        $this->fakeApi('Berapa range nilai Competency dan Core Values?');

        $this->kirim($this->tawaran('ya'))
            ->assertOk()
            ->assertJsonPath('reply', self::JAWABAN);

        $this->assertStringContainsString('Range nilai Core Values', $this->konteksJawab());
    }

    public function test_permintaan_tulis_ulang_memakai_model_murah_dan_riwayat_terakhir(): void
    {
        $this->seedPenilaian();
        $this->fakeApi('Berapa range nilai Competency dan Core Values?');

        $this->kirim([
            ['role' => 'user', 'content' => 'pertanyaan paling lama soal presensi'],
            ['role' => 'assistant', 'content' => 'jawaban paling lama soal presensi'],
            ['role' => 'user', 'content' => 'Apa saja aspek penilaian kinerja?'],
            ['role' => 'assistant', 'content' => 'Aspek kuantitatif dan kualitatif.'],
            ['role' => 'user', 'content' => 'Apa itu aspek kualitatif?'],
            ['role' => 'assistant', 'content' => 'Competency dan core values.'],
            ...$this->tawaran('ya boleh'),
        ])->assertOk();

        $rewrite = $this->permintaanTulisUlang();
        $this->assertCount(1, $rewrite);
        $request = $rewrite->first();

        $this->assertSame('https://api.anthropic.com/v1/messages', $request->url());
        $this->assertTrue($request->hasHeader('x-api-key', 'sk-ant-test'));
        $this->assertTrue($request->hasHeader('anthropic-version', '2023-06-01'));
        $this->assertSame(150, $request['max_tokens']);
        $this->assertSame(['type' => 'disabled'], $request['thinking']);
        $this->assertArrayNotHasKey('temperature', $request->data());
        $this->assertArrayNotHasKey('top_p', $request->data());
        $this->assertArrayNotHasKey('top_k', $request->data());
        $this->assertStringContainsString('single standalone question in Bahasa Indonesia', $request['system']);
        $this->assertStringContainsString('Output ONLY the rewritten question', $request['system']);

        // Riwayat dikirim sebagai data dalam SATU giliran user.
        $this->assertCount(1, $request['messages']);
        $this->assertSame('user', $request['messages'][0]['role']);

        $transcript = $request['messages'][0]['content'];
        $this->assertStringContainsString('<latest_message>ya boleh</latest_message>', $transcript);
        $this->assertStringContainsString('Core Values juga, tinggal bilang ya.', $transcript);
        // Hanya enam pesan riwayat terakhir.
        $this->assertStringContainsString('Apa saja aspek penilaian kinerja?', $transcript);
        $this->assertStringNotContainsString('paling lama', $transcript);
    }

    public function test_model_tulis_ulang_bisa_diganti_lewat_konfigurasi(): void
    {
        config(['services.anthropic.rewrite_model' => 'claude-haiku-4-5']);
        $this->seedPenilaian();
        Http::fake(fn (ClientRequest $r) => $this->teks(
            $r['model'] === 'claude-haiku-4-5' ? 'Berapa range nilai Competency?' : self::JAWABAN,
        ));

        $this->kirim($this->tawaran('ya'))->assertOk();

        Http::assertSent(fn (ClientRequest $r) => $r['model'] === 'claude-haiku-4-5');
        Http::assertSent(fn (ClientRequest $r) => $r['model'] === self::MODEL_JAWAB);
    }

    public function test_jawaban_panjang_dikirim_kepala_dan_ekornya_saja(): void
    {
        $this->seedPenilaian();
        $this->fakeApi('Berapa range nilai Competency dan Core Values?');

        $panjang = 'Nama Jabatan: Staff Driver. '.str_repeat('Isi tengah yang tidak dibutuhkan. ', 400)
            .'Kalau kamu butuh penjelasan terkait range nilai Competency juga, tinggal bilang ya.';

        $this->kirim([
            ['role' => 'user', 'content' => 'Berapa range nilai KPI?'],
            ['role' => 'assistant', 'content' => $panjang],
            ['role' => 'user', 'content' => 'ya'],
        ])->assertOk();

        $transcript = $this->permintaanTulisUlang()->first()['messages'][0]['content'];

        $this->assertStringContainsString('Nama Jabatan: Staff Driver.', $transcript);
        $this->assertStringContainsString('tinggal bilang ya.', $transcript);
        $this->assertStringContainsString('[…]', $transcript);
        $this->assertLessThan(3000, mb_strlen($transcript));
    }

    // ── Heuristik bila penulisan ulang tidak tersedia ────────────

    /** @return array<string, array{\Closure(): mixed}> */
    public static function kegagalanTulisUlang(): array
    {
        return [
            'status 500' => [fn () => Http::response(['error' => ['type' => 'api_error', 'message' => 'boom']], 500)],
            'koneksi putus' => [fn () => throw new ConnectionException('Connection timed out')],
            'teks kosong' => [fn () => Http::response(['content' => [], 'stop_reason' => 'end_turn'])],
            'terpotong max_tokens' => [fn () => Http::response([
                'content' => [['type' => 'text', 'text' => 'Berapa range']], 'stop_reason' => 'max_tokens',
            ])],
            'ditolak' => [fn () => Http::response(['content' => [], 'stop_reason' => 'refusal'])],
            'malah menjawab' => [fn () => Http::response([
                'content' => [['type' => 'text', 'text' => str_repeat('Range nilai Competency adalah 0 sampai 5. ', 20)]],
                'stop_reason' => 'end_turn',
            ])],
        ];
    }

    #[DataProvider('kegagalanTulisUlang')]
    public function test_tulis_ulang_gagal_jatuh_ke_heuristik_tanpa_merusak_jawaban(\Closure $gagal): void
    {
        $this->seedPenilaian();
        $this->seedCuti();
        $this->fakeApi($gagal);

        $this->kirim($this->tawaran('ya boleh'))
            ->assertOk()
            ->assertJsonPath('reply', self::JAWABAN);

        // Ekor jawaban asisten — tempat tawarannya — tetap membawa pencarian
        // ke Competency dan Core Values.
        $konteks = $this->konteksJawab();
        $this->assertStringContainsString('Range nilai Competency', $konteks);
        $this->assertStringContainsString('Range nilai Core Values', $konteks);
        $this->assertStringNotContainsString('Cuti tahunan diberikan', $konteks);
    }

    public function test_tulis_ulang_dimatikan_langsung_heuristik_tanpa_panggilan_api(): void
    {
        config(['chatbot.followup.rewrite' => false]);
        $this->seedPenilaian();
        $this->fakeApi('tidak boleh dipakai');

        $this->kirim($this->tawaran('ya'))->assertOk()->assertJsonPath('reply', self::JAWABAN);

        $this->assertCount(0, $this->permintaanTulisUlang());
        $this->assertStringContainsString('Range nilai Core Values', $this->konteksJawab());
    }

    /**
     * Persis langkah 3 laporan bug: "ya" setelah "ya boleh" DITOLAK. Pesan
     * pengguna sebelumnya ("ya boleh") dan jawaban terakhir (penolakan) sama
     * sekali tidak membawa topik — heuristik harus melewati keduanya.
     */
    public function test_heuristik_melewati_penolakan_dan_konfirmasi_sebelumnya(): void
    {
        $this->seedPenilaian();
        $this->fakeApi(fn () => Http::response(['error' => ['type' => 'overloaded_error']], 529));

        $this->kirim([
            ...$this->tawaran('ya boleh'),
            ['role' => 'assistant', 'content' => config('chatbot.grounded.refusal')],
            ['role' => 'user', 'content' => 'ya'],
        ])->assertOk()->assertJsonPath('reply', self::JAWABAN);

        $this->assertStringContainsString('Range nilai Core Values', $this->konteksJawab());
    }

    // ── Kriteria 3: lanjutan atas sebuah jabatan ─────────────────

    public function test_kalau_wewenangnya_tetap_pada_jabatan_yang_sama(): void
    {
        $this->seedDuaJabatan();
        $this->fakeApi('Apa wewenang jabatan Staff Driver?');

        $this->kirim([
            ['role' => 'user', 'content' => 'Apa jobdesc Staff Driver?'],
            ['role' => 'assistant', 'content' => self::JAWABAN_JOBDESC],
            ['role' => 'user', 'content' => 'kalau wewenangnya?'],
        ])->assertOk()
            ->assertJsonPath('sources', ['JOB DESCRIPTION — STAFF DRIVER — Aditia Pradana']);

        $konteks = $this->konteksJawab();
        $this->assertStringContainsString('Dapat mengusulkan pengisian bahan bakar', $konteks);
        // Dulu "wewenangnya" mencocokkan bagian Wewenang SEMUA jabatan.
        $this->assertStringNotContainsString('Dapat menolak pengiriman dokumen', $konteks);
    }

    public function test_kalau_wewenangnya_lewat_heuristik_juga_tetap_pada_jabatan_yang_sama(): void
    {
        $this->seedDuaJabatan();
        $this->fakeApi(fn () => throw new ConnectionException('Connection timed out'));

        $this->kirim([
            ['role' => 'user', 'content' => 'Apa jobdesc Staff Driver?'],
            ['role' => 'assistant', 'content' => self::JAWABAN_JOBDESC],
            ['role' => 'user', 'content' => 'kalau wewenangnya?'],
        ])->assertOk();

        $konteks = $this->konteksJawab();
        $this->assertStringContainsString('Dapat mengusulkan pengisian bahan bakar', $konteks);
        $this->assertStringNotContainsString('Dapat menolak pengiriman dokumen', $konteks);
    }

    // ── Kriteria 4, 5, 7: pertanyaan yang berdiri sendiri ────────

    public function test_pertanyaan_baru_tentang_topik_lain_tidak_tercampur_riwayat(): void
    {
        $this->seedPenilaian();
        $this->seedCuti();
        $this->fakeApi('tidak boleh dipakai');

        $this->kirim($this->tawaran('Berapa hak cuti tahunan?'))
            ->assertOk()
            ->assertJsonPath('sources', ['PEDOMAN PELAKSANAAN - Cuti Pegawai 2022']);

        $konteks = $this->konteksJawab();
        $this->assertStringContainsString('Cuti tahunan diberikan', $konteks);
        $this->assertStringNotContainsString('Range nilai', $konteks);
        $this->assertCount(0, $this->permintaanTulisUlang());
    }

    public function test_pesan_pertama_tanpa_riwayat_tetap_berjalan(): void
    {
        $this->seedPenilaian();
        $this->fakeApi('tidak boleh dipakai');

        $this->kirim([['role' => 'user', 'content' => 'Berapa range nilai KPI?']])
            ->assertOk()
            ->assertJsonPath('reply', self::JAWABAN);

        Http::assertSentCount(1);
        $this->assertStringContainsString('Range nilai Key Performance Indicator', $this->konteksJawab());
    }

    public function test_ya_sebagai_pesan_pertama_tetap_ditolak_tanpa_panggilan_api(): void
    {
        // Tanpa riwayat tidak ada yang bisa dirujuk "ya": perilaku lama.
        $this->seedPenilaian();
        $this->fakeApi('tidak boleh dipakai');

        $this->kirim([['role' => 'user', 'content' => 'ya']])
            ->assertOk()
            ->assertJsonPath('reply', config('chatbot.grounded.refusal'));

        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function pertanyaanMandiri(): array
    {
        return [
            'pertanyaan baku' => ['Berapa hak cuti tahunan?'],
            'dibuka "gimana" tapi topiknya utuh' => ['Gimana cara mengajukan cuti tahunan?'],
            'dibuka "bisa" tapi topiknya utuh' => ['Bisa ambil cuti tahunan setengah hari?'],
        ];
    }

    #[DataProvider('pertanyaanMandiri')]
    public function test_pertanyaan_mandiri_tidak_memicu_panggilan_tambahan(string $pertanyaan): void
    {
        $this->seedCuti();
        $this->fakeApi('tidak boleh dipakai');

        $this->kirim($this->tawaran($pertanyaan))->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $r) => $r['model'] === self::MODEL_JAWAB);
    }

    // ── Kriteria 6: yang memang tidak ada tetap ditolak ──────────

    public function test_lanjutan_yang_jawabannya_tidak_ada_tetap_ditolak(): void
    {
        $this->seedPenilaian();
        $this->seedCuti();
        $this->fakeApi('Berapa harga saham di bursa efek?');

        $this->kirim($this->tawaran('kalau sahamnya?'))
            ->assertOk()
            ->assertJsonPath('reply', config('chatbot.grounded.refusal'))
            ->assertJsonPath('sources', []);

        // Hanya penulisan ulang; model penjawab tidak pernah dipanggil.
        Http::assertSentCount(1);
        $this->assertCount(1, $this->permintaanTulisUlang());
    }

    // ── Jalur aliran (SSE) dan log ───────────────────────────────

    public function test_aliran_sse_juga_membaca_seluruh_percakapan(): void
    {
        $this->seedPenilaian();
        $sse = implode("\n", [
            'event: content_block_delta',
            'data: '.json_encode(['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => self::JAWABAN]]),
            '',
            'event: message_stop',
            'data: '.json_encode(['type' => 'message_stop']),
            '',
        ]);

        Http::fake(fn (ClientRequest $r) => $r['model'] === self::MODEL_TULIS_ULANG
            ? $this->teks('Berapa range nilai Competency dan Core Values?')
            : Http::response($sse, 200, ['Content-Type' => 'text/event-stream']));

        $body = $this->actingAs(User::factory()->create())
            ->post('/api/chatbot/stream', ['messages' => $this->tawaran('ya boleh')])
            ->streamedContent();

        $this->assertStringContainsString(self::JAWABAN, $body);
        $this->assertStringContainsString('PEDOMAN PELAKSANAAN - BDP Easy 2024', $body);
        $this->assertStringContainsString('Range nilai Core Values', $this->konteksJawab());
    }

    public function test_pesan_asli_dan_kueri_hasil_resolusi_dicatat_di_log_debug(): void
    {
        Log::spy();
        $this->seedPenilaian();
        $this->fakeApi('Berapa range nilai Competency dan Core Values?');

        $this->kirim($this->tawaran('ya boleh'))->assertOk();

        Log::shouldHaveReceived('debug')->with('Chatbot: kueri pencarian.', [
            'pesan' => 'ya boleh',
            'kueri' => 'Berapa range nilai Competency dan Core Values?',
            'cara' => 'tulis_ulang',
        ]);
    }

    // ── Deteksi pesan lanjutan ───────────────────────────────────

    /** @return array<string, array{string, bool}> */
    public static function pesan(): array
    {
        return [
            'ya' => ['ya', false],
            'iya' => ['iya', false],
            'ya boleh' => ['ya boleh', false],
            'oke lanjut' => ['ok lanjut', false],
            'lanjutkan' => ['lanjutkan', false],
            'mau' => ['mau', false],
            'sure' => ['sure', false],
            'kalau wewenangnya?' => ['kalau wewenangnya?', false],
            'gimana caranya?' => ['gimana caranya?', false],
            'dan itu …' => ['dan itu berlaku untuk kontrak?', false],
            'jelaskan poin 3' => ['jelaskan poin 3', false],
            'bisa dijelaskan lebih detail?' => ['bisa dijelaskan lebih detail?', false],
            'kalau pegawai kontrak?' => ['kalau pegawai kontrak?', false],
            'wewenangnya apa?' => ['wewenangnya apa?', false],
            'pertanyaan baku' => ['Berapa hak cuti tahunan?', true],
            'nama jabatan' => ['Apa jobdesc Staff Driver?', true],
            'gimana + topik utuh' => ['Gimana cara mengajukan cuti tahunan?', true],
            'kalau + topik utuh' => ['Kalau sakit perlu surat dokter?', true],
            'boleh + topik utuh' => ['Apakah boleh cuti setengah hari?', true],
            'tulisan ulang' => ['Berapa range nilai Competency dan Core Values?', true],
        ];
    }

    #[DataProvider('pesan')]
    public function test_deteksi_pesan_yang_berdiri_sendiri(string $pesan, bool $mandiri): void
    {
        $this->assertSame($mandiri, app(FollowUpResolver::class)->isSelfSufficient($pesan));
    }

    // ── Pelebaran pencarian (tahap yang hanya hidup di MySQL) ────

    /**
     * KnowledgeRetriever dengan FULLTEXT tiruan.
     *
     * Pengujian berjalan di SQLite, padahal penggabungan hasil dua kueri dan
     * jalan LIKE judul hanya hidup bila FULLTEXT ada. Hasil "FULLTEXT" di sini
     * ditentukan pengujian per kueri boolean; kueri yang dijalankan dicatat.
     *
     * @param  array<string, list<int>>  $hits  kueri boolean => id entri, urut relevansi
     */
    protected function retrieverFulltext(array $hits): KnowledgeRetriever
    {
        return new class(app(JobdescLocator::class), $hits) extends KnowledgeRetriever
        {
            /** @var list<string> */
            public array $queries = [];

            public function __construct(JobdescLocator $jobdesc, private array $hits)
            {
                parent::__construct($jobdesc);
            }

            protected function fulltextAvailable(): bool
            {
                return true;
            }

            protected function fulltextRows(string $booleanQuery, int $limit): Collection
            {
                $this->queries[] = $booleanQuery;
                $ids = array_slice($this->hits[$booleanQuery] ?? [], 0, $limit);
                $rows = ChatbotKnowledge::ready()->whereIn('id', $ids)->get()->keyBy('id');

                return collect($ids)->filter(fn ($id) => $rows->has($id))->map(fn ($id) => $rows[$id])->values();
            }
        };
    }

    protected function entri(string $title, string $content, bool $aktif = true): int
    {
        return ChatbotKnowledge::create(['title' => $title, 'content' => $content, 'is_active' => $aktif])->id;
    }

    public function test_hasil_kueri_resolusi_dan_pesan_asli_digabung_tanpa_ganda(): void
    {
        $penilaian = $this->entri('Range Nilai Competency', 'Range nilai Competency dari nilai 0 sampai 5.');
        $cuti = $this->entri('Cuti Melahirkan', 'Cuti melahirkan diberikan selama 3 bulan.');

        $retriever = $this->retrieverFulltext([
            'range* nilai* competency*' => [$penilaian],
            // Entri penilaian ditemukan KEDUA kueri — harus tetap muncul sekali.
            'kalau* cuti* melahirkan*' => [$cuti, $penilaian],
        ]);

        // Tulisan ulang yang meleset tidak menghapus maksud harfiah pengguna.
        $found = $retriever->search('Berapa range nilai Competency?', 'kalau cuti melahirkan?');

        $this->assertSame(['range* nilai* competency*', 'kalau* cuti* melahirkan*'], $retriever->queries);
        $this->assertTrue($found['matched']);
        $this->assertEqualsCanonicalizing(['Range Nilai Competency', 'Cuti Melahirkan'], $found['sources']);

        $ids = array_column($found['passages'], 'id');
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_pertanyaan_mandiri_dan_pesan_tanpa_kata_hanya_satu_kueri(): void
    {
        $penilaian = $this->entri('Range Nilai Competency', 'Range nilai Competency dari nilai 0 sampai 5.');
        $hits = ['range* nilai* competency*' => [$penilaian]];

        $mandiri = $this->retrieverFulltext($hits);
        $mandiri->search('Berapa range nilai Competency?', 'Berapa range nilai Competency?');
        $this->assertSame(['range* nilai* competency*'], $mandiri->queries);

        // "ya" tidak punya kata yang bisa dicari: dilewati, bukan pemindaian penuh.
        $ya = $this->retrieverFulltext($hits);
        $this->assertTrue($ya->search('Berapa range nilai Competency?', 'ya')['matched']);
        $this->assertSame(['range* nilai* competency*'], $ya->queries);
    }

    public function test_judul_menjadi_upaya_terakhir_sebelum_menolak(): void
    {
        $pengalih = $this->entri('Panduan Presensi', 'Toleransi keterlambatan 15 menit.');
        $this->entri('PEDOMAN PELAKSANAAN - Penilaian Kompetensi 2022', 'Dilakukan setahun sekali oleh atasan langsung.');

        // FULLTEXT hanya mengenali awalan: "nilai*" tidak menemukan "Penilaian".
        $found = $this->retrieverFulltext(['nilai* kompetensi*' => [$pengalih]])
            ->search('Berapa nilai kompetensi?');

        $this->assertTrue($found['matched']);
        $this->assertSame(['PEDOMAN PELAKSANAAN - Penilaian Kompetensi 2022'], $found['sources']);
    }

    public function test_judul_wajib_memuat_kedua_kata_terpanjang(): void
    {
        $pengalih = $this->entri('Panduan Presensi', 'Toleransi keterlambatan 15 menit.');
        $this->entri('PEDOMAN PELAKSANAAN - Penilaian Kompetensi 2022', 'Dilakukan setahun sekali oleh atasan langsung.');

        // "nilai" ada di judul, "saham" tidak: satu kata saja tidak cukup.
        $found = $this->retrieverFulltext(['nilai* saham*' => [$pengalih]])
            ->search('Berapa nilai saham?');

        $this->assertFalse($found['matched']);
    }

    public function test_jalan_judul_tetap_hanya_entri_yang_siap(): void
    {
        $pengalih = $this->entri('Panduan Presensi', 'Toleransi keterlambatan 15 menit.');
        $this->entri('PEDOMAN PELAKSANAAN - Penilaian Kompetensi 2022', 'Dilakukan setahun sekali.', aktif: false);

        $found = $this->retrieverFulltext(['nilai* kompetensi*' => [$pengalih]])
            ->search('Berapa nilai kompetensi?');

        $this->assertFalse($found['matched']);
    }
}
