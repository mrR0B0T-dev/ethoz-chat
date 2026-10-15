<?php

namespace Tests\Feature;

use App\Models\ChatbotDocument;
use App\Models\ChatbotKnowledge;
use App\Models\User;
use App\Services\ChatbotService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Masa berlaku dokumen.
 *
 * Pedoman 2024 dan penggantinya tahun 2026 bisa sama-sama ada di basis
 * pengetahuan. Aturan usang yang dikutip dengan sumber yang rapi lebih
 * berbahaya daripada penolakan — pegawai tidak punya alasan meragukannya.
 */
class DocumentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.key' => 'sk-ant-test',
            'services.anthropic.model' => 'claude-sonnet-5',
        ]);

        // Rabu, 15 Oktober 2026, 10.00 WIB.
        Carbon::setTestNow(Carbon::parse('2026-10-15 03:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function admin(): User
    {
        return User::factory()->create(['role' => 'hr']);
    }

    /** Satu dokumen dengan satu entri berisi $isi. */
    protected function dokumen(string $nama, string $isi, array $attrs = []): ChatbotDocument
    {
        $document = ChatbotDocument::create(['nama' => $nama, 'file_name' => "{$nama}.docx"] + $attrs);

        ChatbotKnowledge::create([
            'document_id' => $document->id,
            'title' => $nama,
            'content' => $isi,
            'source' => 'document',
            'file_name' => "{$nama}.docx",
        ]);

        return $document;
    }

    protected function konteks(string $question): string
    {
        $prompt = app(ChatbotService::class)->buildSystemPrompt($question);
        $start = (int) strrpos($prompt, '<KONTEKS>');

        return substr($prompt, $start, (int) strpos($prompt, '</KONTEKS>', $start) - $start);
    }

    protected function fakeModel(string $text): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
        ])]);
    }

    protected function seedCuti(): array
    {
        $lama = $this->dokumen('PP Cuti Pegawai 2024', 'Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja.', [
            'nomor_dokumen' => 'No. 02/PP/HCS-HCM/I/2024',
            'berlaku_sejak' => '2024-01-01',
        ]);
        $baru = $this->dokumen('PP Cuti Pegawai 2026', 'Cuti tahunan diberikan sebanyak 14 (empat belas) hari kerja.', [
            'nomor_dokumen' => 'No. 01/PP/HCS-HCM/I/2026',
            'berlaku_sejak' => '2026-01-01',
        ]);

        return [$lama, $baru];
    }

    // ── 1. Satu berkas = satu dokumen ─────────────────────────────

    public function test_berkas_jobdesc_menjadi_satu_dokumen_untuk_seluruh_entrinya(): void
    {
        Storage::fake('local');
        $blok = fn (string $j) => 'JOB DESCRIPTION — '.mb_strtoupper($j)." — Pemilik\nNama jabatan: {$j}\nTugas.\n";
        $isi = "Daftar isi berkas.\n\n=====\n".$blok('Auditor')."\n=====\n".$blok('Staff Driver')
            ."\n=====\n".$blok('Staff Finance');

        $this->actingAs($admin = $this->admin())
            ->post('/api/admin/chatbot/documents', [
                'file' => UploadedFile::fake()->createWithContent('jobdesc_batch1.txt', $isi),
                'nomor_dokumen' => 'Form/BDP/011-00',
                'versi' => '2026',
                'berlaku_sejak' => '2026-01-01',
            ])
            ->assertAccepted();

        $this->assertSame(1, ChatbotDocument::count());
        $document = ChatbotDocument::firstOrFail();

        $this->assertSame('jobdesc_batch1', $document->nama);
        $this->assertSame('Form/BDP/011-00', $document->nomor_dokumen);
        $this->assertSame('2026-01-01', $document->berlaku_sejak->toDateString());
        $this->assertSame(ChatbotDocument::STATUS_AKTIF, $document->status);
        $this->assertSame($admin->id, $document->uploaded_by);

        // Daftar isi + tiga jabatan — seluruhnya menunjuk dokumen yang sama.
        $this->assertSame(4, ChatbotKnowledge::count());
        $this->assertSame(4, ChatbotKnowledge::where('document_id', $document->id)->count());
    }

    public function test_bidang_masa_berlaku_divalidasi_saat_unggah(): void
    {
        Storage::fake('local');

        $this->actingAs($this->admin())
            ->postJson('/api/admin/chatbot/documents', [
                'file' => UploadedFile::fake()->createWithContent('pp.txt', 'Isi.'),
                'berlaku_sejak' => '2026-06-01',
                'berlaku_sampai' => '2026-01-01',
                'status' => 'dibatalkan',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['berlaku_sampai', 'status']);

        $this->assertSame(0, ChatbotDocument::count());
    }

    // ── 2. Digantikan: keluar dari pencarian, entrinya tetap ──────

    public function test_dokumen_digantikan_keluar_dari_pencarian_tanpa_menghapus_entrinya(): void
    {
        [$lama, $baru] = $this->seedCuti();

        $sebelum = $this->konteks('Berapa hak cuti tahunan?');
        $this->assertStringContainsString('12 (dua belas)', $sebelum);
        $this->assertStringContainsString('14 (empat belas)', $sebelum);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/chatbot/documents/{$lama->id}/supersede", ['replacement_id' => $baru->id])
            ->assertOk()
            ->assertJsonPath('state', 'kedaluwarsa')
            ->assertJsonPath('digantikan_oleh.nama', 'PP Cuti Pegawai 2026');

        $lama->refresh();
        $this->assertSame(ChatbotDocument::STATUS_KEDALUWARSA, $lama->status);
        $this->assertSame($baru->id, $lama->digantikan_oleh);
        // Berlaku sampai sehari sebelum penggantinya mulai berlaku.
        $this->assertSame('2025-12-31', $lama->berlaku_sampai->toDateString());

        // Entrinya TIDAK dihapus — masih dibutuhkan untuk pertanyaan historis
        // dan audit. Yang berubah hanya dipakai-tidaknya.
        $this->assertSame(1, ChatbotKnowledge::where('document_id', $lama->id)->count());

        $sesudah = $this->konteks('Berapa hak cuti tahunan?');
        $this->assertStringNotContainsString('12 (dua belas)', $sesudah);
        $this->assertStringContainsString('14 (empat belas)', $sesudah);
    }

    public function test_berlaku_sampai_yang_sudah_diisi_tidak_ditimpa_saat_digantikan(): void
    {
        [$lama, $baru] = $this->seedCuti();
        $lama->update(['berlaku_sampai' => '2025-06-30']);

        $lama->supersedeWith($baru);

        $this->assertSame('2025-06-30', $lama->fresh()->berlaku_sampai->toDateString());
    }

    public function test_penggantian_ditolak_bila_tidak_masuk_akal(): void
    {
        [$lama, $baru] = $this->seedCuti();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->postJson("/api/admin/chatbot/documents/{$lama->id}/supersede", ['replacement_id' => $lama->id])
            ->assertUnprocessable();

        // Pengganti yang sudah kedaluwarsa — sekaligus mencegah lingkaran.
        $baru->update(['status' => ChatbotDocument::STATUS_KEDALUWARSA]);
        $this->actingAs($admin)
            ->postJson("/api/admin/chatbot/documents/{$lama->id}/supersede", ['replacement_id' => $baru->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Dokumen pengganti sudah kedaluwarsa. Pilih dokumen yang masih berlaku.');

        $this->assertSame(ChatbotDocument::STATUS_AKTIF, $lama->fresh()->status);
    }

    public function test_pengganti_yang_berlaku_kelak_menjadwalkan_penggantian(): void
    {
        // Pedoman 2027 diunggah bulan Oktober. Bila yang lama langsung gugur,
        // bot tidak punya aturan cuti sama sekali sampai Januari.
        $lama = $this->dokumen('PP Cuti Pegawai 2026', 'Cuti tahunan diberikan sebanyak 14 (empat belas) hari kerja.');
        $baru = $this->dokumen('PP Cuti Pegawai 2027', 'Cuti tahunan diberikan sebanyak 15 (lima belas) hari kerja.', [
            'berlaku_sejak' => '2027-01-01',
        ]);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/chatbot/documents/{$lama->id}/supersede", ['replacement_id' => $baru->id])
            ->assertOk()
            ->assertJsonPath('status', 'aktif')
            ->assertJsonPath('berlaku_sampai', '2026-12-31')
            ->assertJsonPath('digantikan_oleh.id', $baru->id);

        // Hari ini: yang lama masih menjawab, yang baru belum.
        $konteks = $this->konteks('Berapa hak cuti tahunan?');
        $this->assertStringContainsString('14 (empat belas)', $konteks);
        $this->assertStringNotContainsString('15 (lima belas)', $konteks);

        // 1 Januari 2027 WIB: bergantian dengan sendirinya, tanpa campur tangan.
        Carbon::setTestNow(Carbon::parse('2027-01-01 01:00:00', 'Asia/Jakarta'));
        $konteks = $this->konteks('Berapa hak cuti tahunan?');
        $this->assertStringNotContainsString('14 (empat belas)', $konteks);
        $this->assertStringContainsString('15 (lima belas)', $konteks);

        $this->artisan('chatbot:sweep-expired')->assertSuccessful();
        $this->assertSame(ChatbotDocument::STATUS_KEDALUWARSA, $lama->fresh()->status);
    }

    public function test_pengganti_draf_dan_lingkaran_ditolak(): void
    {
        [$lama, $baru] = $this->seedCuti();
        $draf = $this->dokumen('Draf PP Cuti 2027', 'Isi.', ['status' => 'draf']);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->postJson("/api/admin/chatbot/documents/{$lama->id}/supersede", ['replacement_id' => $draf->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Dokumen pengganti masih draf. Aktifkan dokumen pengganti lebih dulu.');

        // A digantikan B (dijadwalkan, A tetap aktif), lalu B digantikan A:
        // keduanya akan gugur dan bot tidak punya aturan sama sekali.
        $c = $this->dokumen('PP Cuti 2028', 'Isi.', ['berlaku_sejak' => '2028-01-01']);
        $baru->supersedeWith($c);

        $this->actingAs($admin)
            ->postJson("/api/admin/chatbot/documents/{$c->id}/supersede", ['replacement_id' => $baru->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Penggantian ini membentuk lingkaran — dokumen pengganti sudah digantikan oleh dokumen ini.');
    }

    public function test_konsol_memuat_kartu_dokumen_dan_bidang_unggahan(): void
    {
        $html = $this->actingAs($this->admin())->get('/admin/chatbot')->assertOk()->getContent();

        foreach (['id="sec-docs"', 'id="docList"', 'href="#sec-docs"', 'id="uploadMeta"',
            'id="um_nomor"', 'id="um_versi"', 'id="um_sejak"', 'id="um_sampai"', 'id="um_status"'] as $hook) {
            $this->assertStringContainsString($hook, $html, "kait {$hook} hilang");
        }
    }

    // ── 3. Hanya dokumen kedaluwarsa yang menjawab → penolakan jujur ──

    public function test_pertanyaan_yang_hanya_terjawab_dokumen_kedaluwarsa_ditolak(): void
    {
        $this->dokumen('PP Uang Makan 2023', 'Uang makan lembur sebesar Rp25.000 per hari.', [
            'status' => ChatbotDocument::STATUS_KEDALUWARSA,
        ]);
        Http::fake();

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => 'Berapa uang makan lembur?']]])
            ->assertOk()
            ->assertJsonPath('reply', (string) config('chatbot.grounded.refusal'))
            ->assertJsonPath('sources', []);

        // Model tidak dipanggil sama sekali: tidak ada bahan, tidak ada kutipan.
        Http::assertNothingSent();
    }

    // ── Tanggal berlaku ───────────────────────────────────────────

    public function test_tanggal_berlaku_inklusif_dan_dibaca_dalam_wib(): void
    {
        // 15 Okt 2026 pukul 20.00 UTC = 16 Okt 2026 pukul 03.00 WIB.
        Carbon::setTestNow(Carbon::parse('2026-10-15 20:00:00', 'UTC'));

        $this->dokumen('Memo Berakhir Kemarin', 'Ketentuan parkir lama berlaku.', ['berlaku_sampai' => '2026-10-15']);
        $this->dokumen('Memo Berakhir Hari Ini', 'Ketentuan parkir sementara berlaku.', ['berlaku_sampai' => '2026-10-16']);
        $this->dokumen('Memo Mulai Hari Ini', 'Ketentuan parkir baru berlaku.', ['berlaku_sejak' => '2026-10-16']);
        $this->dokumen('Memo Mulai Besok', 'Ketentuan parkir rencana berlaku.', ['berlaku_sejak' => '2026-10-17']);

        $konteks = $this->konteks('Bagaimana ketentuan parkir?');

        // Menurut kalender UTC "kemarin" masih hari ini — bot akan terus
        // mengutipnya sampai pukul 07.00 WIB. Batasnya harus WIB.
        $this->assertStringNotContainsString('parkir lama', $konteks);
        $this->assertStringContainsString('parkir sementara', $konteks);
        $this->assertStringContainsString('parkir baru', $konteks);
        $this->assertStringNotContainsString('parkir rencana', $konteks);
    }

    public function test_draf_tidak_dipakai_sampai_diaktifkan(): void
    {
        $draf = $this->dokumen('PP Kerja Jarak Jauh', 'Kerja jarak jauh paling banyak dua hari seminggu.', [
            'status' => ChatbotDocument::STATUS_DRAF,
        ]);

        $this->assertStringNotContainsString('dua hari seminggu', $this->konteks('Berapa hari kerja jarak jauh?'));

        $this->actingAs($this->admin())
            ->putJson("/api/admin/chatbot/documents/{$draf->id}", ['nama' => $draf->nama, 'status' => 'aktif'])
            ->assertOk()
            ->assertJsonPath('state', 'aktif');

        $this->assertStringContainsString('dua hari seminggu', $this->konteks('Berapa hari kerja jarak jauh?'));
    }

    // ── 6. Entri lama tanpa dokumen tetap dipakai ─────────────────

    public function test_entri_tanpa_dokumen_induk_tetap_dipakai_dan_dikutip(): void
    {
        $lama = ChatbotKnowledge::create([
            'title' => 'Panduan Cuti Lama',
            'content' => 'Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja.',
        ]);
        $this->fakeModel("\"Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja.\"\n[SUMBER: {$lama->id}]");

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => 'Berapa hak cuti tahunan?']]])
            ->assertOk()
            ->assertJsonPath('sources', ['Panduan Cuti Lama'])
            ->assertJsonPath('source_details', [
                ['title' => 'Panduan Cuti Lama', 'nomor_dokumen' => null, 'berlaku_sejak' => null],
            ]);
    }

    // ── 4. Penyapu harian ─────────────────────────────────────────

    public function test_penyapu_menandai_dokumen_yang_lewat_masa_berlakunya(): void
    {
        $lewat = $this->dokumen('Memo Lembur Q3', 'Isi.', ['berlaku_sampai' => '2026-09-30']);
        $hariIni = $this->dokumen('Memo Lembur Okt', 'Isi.', ['berlaku_sampai' => '2026-10-15']);
        $tanpaBatas = $this->dokumen('PP Presensi', 'Isi.');
        $draf = $this->dokumen('Draf Lama', 'Isi.', ['berlaku_sampai' => '2026-01-01', 'status' => 'draf']);

        $this->artisan('chatbot:sweep-expired')
            ->expectsOutputToContain('Memo Lembur Q3')
            ->expectsOutputToContain('Dokumen ditandai kedaluwarsa: 1')
            ->assertSuccessful();

        $this->assertSame('kedaluwarsa', $lewat->fresh()->status);
        $this->assertSame('aktif', $hariIni->fresh()->status);   // masih berlaku hari ini
        $this->assertSame('aktif', $tanpaBatas->fresh()->status);
        $this->assertSame('draf', $draf->fresh()->status);       // draf bukan urusan penyapu

        // Diulang: tidak ada lagi yang berubah.
        $this->artisan('chatbot:sweep-expired')
            ->expectsOutputToContain('Dokumen ditandai kedaluwarsa: 0')
            ->assertSuccessful();
    }

    public function test_penyapu_terjadwal_harian(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'chatbot:sweep-expired'));

        $this->assertNotNull($event, 'chatbot:sweep-expired tidak terjadwal');
        $this->assertSame('10 0 * * *', $event->expression);
        $this->assertSame('Asia/Jakarta', (string) $event->timezone);
    }

    // ── 5. Sumber membawa nomor dan tanggal berlaku ───────────────

    public function test_sumber_membawa_nomor_dokumen_dan_tanggal_berlaku(): void
    {
        [, $baru] = $this->seedCuti();
        $id = $baru->knowledge()->firstOrFail()->id;
        $this->fakeModel("\"Cuti tahunan diberikan sebanyak 14 (empat belas) hari kerja.\"\n[SUMBER: {$id}]");

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => 'Berapa hak cuti tahunan?']]])
            ->assertOk()
            ->assertJsonPath('sources', ['PP Cuti Pegawai 2026'])
            ->assertJsonPath('source_details', [[
                'title' => 'PP Cuti Pegawai 2026',
                'nomor_dokumen' => 'No. 01/PP/HCS-HCM/I/2026',
                'berlaku_sejak' => '2026-01-01',
            ]]);
    }

    public function test_aliran_juga_membawa_keterangan_berlaku(): void
    {
        [, $baru] = $this->seedCuti();
        $id = $baru->knowledge()->firstOrFail()->id;

        $body = implode('', array_map(fn (array $e) => "event: {$e[0]}\ndata: ".json_encode($e[1])."\n\n", [
            ['message_start', ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5', 'usage' => ['input_tokens' => 10]]]],
            ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => "\"Empat belas.\"\n[SUMBER: {$id}]"]]],
            ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 5]]],
            ['message_stop', ['type' => 'message_stop']],
        ]));
        Http::fake(['api.anthropic.com/*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);

        $stream = $this->actingAs(User::factory()->create())
            ->post('/api/chatbot/stream', ['messages' => [['role' => 'user', 'content' => 'Berapa hak cuti tahunan?']]])
            ->streamedContent();

        preg_match('/^event: sources\ndata: (.*)$/m', $stream, $m);
        $event = json_decode($m[1], true);

        $this->assertSame(['PP Cuti Pegawai 2026'], $event['sources']);
        $this->assertSame('No. 01/PP/HCS-HCM/I/2026', $event['source_details'][0]['nomor_dokumen']);
        $this->assertSame('2026-01-01', $event['source_details'][0]['berlaku_sejak']);
    }

    public function test_keterangan_berlaku_tidak_ikut_ke_prompt(): void
    {
        $this->seedCuti();

        // Aturan 5 melarang model menyebut versi/tanggal terbit, dan model
        // pernah menuliskan versi semata karena keterangannya terlihat.
        $prompt = app(ChatbotService::class)->buildSystemPrompt('Berapa hak cuti tahunan?');

        $this->assertStringNotContainsString('HCS-HCM', $prompt);
        $this->assertStringNotContainsString('2026-01-01', $prompt);
    }

    // ── Konsol admin ──────────────────────────────────────────────

    public function test_daftar_dokumen_menampilkan_keadaannya_yang_bermasalah_dulu(): void
    {
        $this->dokumen('Aktif Biasa', 'Isi.');
        $this->dokumen('Segera Berakhir', 'Isi.', ['berlaku_sampai' => '2026-11-01']);
        $this->dokumen('Sudah Lewat', 'Isi.', ['berlaku_sampai' => '2026-10-01']);
        $this->dokumen('Masih Draf', 'Isi.', ['status' => 'draf']);
        $this->dokumen('Belum Mulai', 'Isi.', ['berlaku_sejak' => '2027-01-01']);

        $documents = $this->actingAs($this->admin())
            ->getJson('/api/admin/chatbot/documents')
            ->assertOk()
            ->assertJsonPath('today', '2026-10-15')
            ->json('documents');

        $this->assertSame(
            ['segera_berakhir', 'kedaluwarsa', 'belum_berlaku', 'draf', 'aktif'],
            array_column($documents, 'state'),
        );
        $this->assertSame(1, $documents[0]['entries']);
    }

    public function test_diaktifkan_kembali_melepas_tautan_pengganti(): void
    {
        [$lama, $baru] = $this->seedCuti();
        $lama->supersedeWith($baru);

        $this->actingAs($this->admin())
            ->putJson("/api/admin/chatbot/documents/{$lama->id}", [
                'nama' => $lama->nama,
                'berlaku_sampai' => '2026-12-31',
                'status' => 'aktif',
            ])
            ->assertOk()
            ->assertJsonPath('digantikan_oleh', null)
            ->assertJsonPath('state', 'aktif');
    }

    public function test_pengelolaan_dokumen_tertutup_untuk_pegawai_biasa(): void
    {
        [$lama, $baru] = $this->seedCuti();
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($staff)->getJson('/api/admin/chatbot/documents')->assertForbidden();
        $this->actingAs($staff)->putJson("/api/admin/chatbot/documents/{$lama->id}", ['nama' => 'x'])->assertForbidden();
        $this->actingAs($staff)
            ->postJson("/api/admin/chatbot/documents/{$lama->id}/supersede", ['replacement_id' => $baru->id])
            ->assertForbidden();
    }

    public function test_menghapus_dokumen_ikut_menghapus_entrinya(): void
    {
        [$lama] = $this->seedCuti();

        $lama->delete();

        $this->assertSame(1, ChatbotKnowledge::count());
    }

    // ── Entri lama mendapat dokumen induk ─────────────────────────

    public function test_entri_unggahan_lama_ditautkan_ke_dokumen_induk(): void
    {
        foreach (['Daftar Isi — JOBDESC BATCH 1', 'JOB DESCRIPTION — AUDITOR — Eddy', 'JOB DESCRIPTION — DRIVER — Slamet'] as $title) {
            ChatbotKnowledge::create(['title' => $title, 'content' => 'Isi.', 'source' => 'document', 'file_name' => 'batch1.txt']);
        }
        ChatbotKnowledge::create(['title' => 'PEDOMAN PELAKSANAAN - Presensi 2023', 'content' => 'Isi.', 'source' => 'document', 'file_name' => 'pp-presensi.docx']);
        ChatbotKnowledge::create(['title' => 'Catatan manual', 'content' => 'Isi.']);

        $this->artisan('chatbot:link-documents', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ChatbotDocument::count());

        $this->artisan('chatbot:link-documents')
            ->expectsOutputToContain('Selesai: 2 dokumen dibuat, 4 entri ditautkan.')
            ->assertSuccessful();

        $this->assertSame(
            ['JOBDESC BATCH 1', 'PEDOMAN PELAKSANAAN - Presensi 2023'],
            ChatbotDocument::orderBy('id')->pluck('nama')->all(),
        );
        // Entri manual tidak punya berkas — tetap tanpa induk.
        $this->assertNull(ChatbotKnowledge::where('title', 'Catatan manual')->value('document_id'));

        // Diulang: tidak ada yang dibuat lagi.
        $this->artisan('chatbot:link-documents')->assertSuccessful();
        $this->assertSame(2, ChatbotDocument::count());
    }
}
