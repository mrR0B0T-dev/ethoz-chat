<?php

namespace Tests\Feature;

use App\Jobs\ExtractDocumentText;
use App\Models\ChatbotKnowledge;
use App\Models\User;
use App\Services\ChatbotService;
use App\Services\DocumentTextExtractor;
use App\Services\JobdescLocator;
use App\Services\KnowledgeRetriever;
use App\Services\KnowledgeSplitter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Berkas job description terstruktur: ratusan jabatan dalam satu berkas,
 * dipisah "=====", masing-masing dibuka "JOB DESCRIPTION — JABATAN — Pemilik"
 * dan memuat baris "Nama jabatan:".
 *
 * Disimpan sebagai satu entri, berkas ±1,1 juta karakter itu tidak pernah
 * sampai ke model secara utuh dan pencarian potongan menyeret jabatan lain.
 * Karena itu diunggah = dipecah: satu entri per jabatan.
 */
class JobdescSplitTest extends TestCase
{
    use RefreshDatabase;

    /** Satu blok jabatan persis seperti berkas aslinya. */
    protected function blok(string $jabatan, string $pemilik, string $unit, string $tugas): string
    {
        $upper = mb_strtoupper($jabatan);

        return "JOB DESCRIPTION — {$upper} — {$pemilik}\n"
            ."Nama jabatan: {$jabatan}\n"
            ."Pemilik jabatan: {$pemilik} ({$jabatan})\n"
            ."Unit kerja: {$unit}\n"
            ."A. RINGKASAN PEKERJAAN — {$jabatan} ({$pemilik})\n"
            ."Tujuan posisi {$jabatan}: {$tugas}\n"
            ."D. WEWENANG — {$jabatan} ({$pemilik})\n"
            ."Wewenang finansial: Tidak ada.\n"
            ."F. PERNYATAAN DAN PENANDATANGAN — {$jabatan} ({$pemilik})\n"
            ."Pemilik jabatan: {$pemilik} ({$jabatan})\n";
    }

    /** Daftar isi pembuka + tiga jabatan, dua di antaranya bernama sama. */
    protected function berkas(): string
    {
        $pemisah = "\n".str_repeat('=', 80)."\n";

        return "JOB DESCRIPTION PT BDP 2026 — jobdesc - batch1 (VERSI TEKS TERSTRUKTUR)\n"
            ."Sumber: jobdesc - batch1 (9 halaman, 3 job description).\n"
            ."DAFTAR JOB DESCRIPTION (nomor. nama jabatan — pemilik jabatan — unit kerja)\n"
            ."B1v2-001. Auditor — Eddy Yudhia Kusuma — Internal Audit (halaman 1–3)\n"
            ."B1v2-002. Group Head Finance And Accounting — Rini H. Maharani — Finance (halaman 4–6)\n"
            ."B1v2-003. Staff Finance — Wiwoho Paulus — Finance (halaman 7–9)\n"
            .$pemisah
            .$this->blok('Auditor', 'Eddy Yudhia Kusuma', 'Internal Audit',
                'Melakukan program kerja audit internal terhadap perseroan.')
            .$pemisah
            .$this->blok('Group Head Finance And Accounting', 'Rini H. Maharani', 'Finance',
                'Memimpin penyusunan laporan keuangan konsolidasi perseroan.')
            .$pemisah
            .$this->blok('Staff Finance', 'Wiwoho Paulus', 'Finance',
                'Mencatat piutang dan menagih tenant.')
            .$pemisah;
    }

    protected function admin(): User
    {
        return User::factory()->create(['role' => 'hr']);
    }

    /** Jalankan pekerjaan ekstraksi seperti queue worker, atas berkas teks di cakram palsu. */
    protected function ekstrak(ChatbotKnowledge $entry, string $isi, string $nama = 'jobdesc_batch1.txt'): void
    {
        Storage::fake('local');
        Storage::disk('local')->put("chatbot-documents/{$nama}", $isi);

        (new ExtractDocumentText($entry->id, 'local', "chatbot-documents/{$nama}", 'txt', $nama))
            ->handle(app(DocumentTextExtractor::class), app(KnowledgeSplitter::class));
    }

    protected function entriAntre(string $title, string $file): ChatbotKnowledge
    {
        return ChatbotKnowledge::create([
            'title' => $title,
            'content' => '',
            'source' => 'document',
            'file_name' => $file,
            'char_count' => 0,
            'is_active' => true,
            'status' => ChatbotKnowledge::STATUS_QUEUED,
        ]);
    }

    protected function konteks(string $question): string
    {
        $prompt = app(ChatbotService::class)->buildSystemPrompt($question);

        return substr($prompt, (int) strrpos($prompt, '<KONTEKS>'));
    }

    // ── Pemecahan saat unggah ────────────────────────────────────

    public function test_berkas_jobdesc_dipecah_satu_entri_per_jabatan(): void
    {
        $entry = $this->entriAntre('jobdesc_batch1', 'jobdesc_batch1.txt');

        $this->ekstrak($entry, $this->berkas());

        $rows = ChatbotKnowledge::orderBy('id')->get();
        $this->assertCount(4, $rows, 'daftar isi + 3 jabatan');

        // Entri asal (id yang sudah terlihat di konsol) menampung blok pembuka.
        $entry->refresh();
        $this->assertSame('Daftar Isi — jobdesc_batch1', $entry->title);
        $this->assertStringStartsWith('JOB DESCRIPTION PT BDP 2026', $entry->content);
        $this->assertSame(ChatbotKnowledge::STATUS_DONE, $entry->status);
        $this->assertStringContainsString('dipecah menjadi 4 entri (3 job description + daftar isi)', $entry->status_message);

        // Judul tiap jabatan diambil dari baris pertamanya.
        $this->assertSame([
            'JOB DESCRIPTION — AUDITOR — Eddy Yudhia Kusuma',
            'JOB DESCRIPTION — GROUP HEAD FINANCE AND ACCOUNTING — Rini H. Maharani',
            'JOB DESCRIPTION — STAFF FINANCE — Wiwoho Paulus',
        ], $rows->slice(1)->pluck('title')->values()->all());

        foreach ($rows->slice(1) as $row) {
            $this->assertSame('document', $row->source);
            $this->assertSame('jobdesc_batch1.txt', $row->file_name);
            $this->assertSame(mb_strlen($row->content), $row->char_count);
            $this->assertTrue($row->is_active);
            $this->assertSame(ChatbotKnowledge::STATUS_DONE, $row->status);
            $this->assertStringNotContainsString('=====', $row->content);
        }

        // Tidak ada blok yang tercampur.
        $auditor = $rows[1];
        $this->assertStringContainsString('program kerja audit internal', $auditor->content);
        $this->assertStringNotContainsString('laporan keuangan konsolidasi', $auditor->content);
    }

    public function test_judul_entri_dipangkas_dua_ratus_karakter(): void
    {
        $panjang = str_repeat('X', 400);
        $isi = "JOB DESCRIPTION — {$panjang} — Pemilik\nNama jabatan: {$panjang}\n"
            ."\n=====\n"
            ."JOB DESCRIPTION — AUDITOR — Eddy\nNama jabatan: Auditor\n";

        $entry = $this->entriAntre('jd', 'jd.txt');
        $this->ekstrak($entry, $isi);

        $this->assertSame(200, mb_strlen($entry->fresh()->title));
    }

    public function test_pemisah_dengan_akhiran_baris_windows_tetap_dikenali(): void
    {
        $isi = str_replace("\n", "\r\n", $this->berkas());

        $entry = $this->entriAntre('jd', 'jd.txt');
        $this->ekstrak($entry, $isi);

        $this->assertSame(4, ChatbotKnowledge::count());
    }

    public function test_dokumen_kebijakan_tanpa_pemisah_tetap_satu_entri(): void
    {
        $entry = $this->entriAntre('PP Cuti Pegawai', 'pp-cuti.txt');

        $this->ekstrak($entry, "Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja.\n\nPengajuan cuti paling lambat H-3.");

        $this->assertSame(1, ChatbotKnowledge::count());
        $entry->refresh();
        $this->assertSame('PP Cuti Pegawai', $entry->title);
        $this->assertStringContainsString('12 (dua belas) hari kerja', $entry->content);
        $this->assertNull($entry->status_message);
    }

    public function test_dokumen_biasa_yang_memakai_garis_sama_dengan_tidak_dipecah(): void
    {
        // Struktur organisasi memakai "=====" sebagai garis bagian, bukan
        // pemisah dokumen. Memecahnya membuang judul dari admin dan melahirkan
        // entri berjudul "Sumber: halaman 11. …" — bukan yang diinginkan.
        $isi = "STRUKTUR ORGANISASI PERUSAHAAN\nVersi dokumen: April 2025.\n"
            ."\n=================\n"
            ."Tingkatan jabatan, dari atas ke bawah:\n- BOD/SEVP: Direktur Utama.\n"
            ."\n=================\n"
            ."Sumber: halaman 11. Internal Audit berada langsung di bawah Direktur Utama.\n";

        $entry = $this->entriAntre('STRUKTUR ORGANISASI - Update 11 Sep 2026', 'struktur.txt');
        $this->ekstrak($entry, $isi);

        $this->assertSame(1, ChatbotKnowledge::count());
        $this->assertSame('STRUKTUR ORGANISASI - Update 11 Sep 2026', $entry->fresh()->title);
        $this->assertStringContainsString('Tingkatan jabatan', $entry->fresh()->content);
    }

    public function test_pemecahan_dilaporkan_ke_konsol_lewat_status(): void
    {
        $entry = $this->entriAntre('jobdesc_batch1', 'jobdesc_batch1.txt');
        $this->ekstrak($entry, $this->berkas());

        $this->actingAs($this->admin())
            ->getJson('/api/admin/chatbot/documents/status')
            ->assertOk()
            ->assertJsonCount(4, 'documents')
            ->assertJsonFragment(['id' => $entry->id, 'title' => 'Daftar Isi — jobdesc_batch1'])
            ->assertJsonFragment(['title' => 'JOB DESCRIPTION — AUDITOR — Eddy Yudhia Kusuma', 'file_name' => 'jobdesc_batch1.txt']);
    }

    // ── Perintah pemecah entri lama ──────────────────────────────

    public function test_perintah_memecah_entri_lama_dan_aman_diulang(): void
    {
        ChatbotKnowledge::create([
            'title' => 'JOBDESC PT BDP 2026 - BATCH 1',
            'content' => $this->berkas(),
            'source' => 'document',
            'file_name' => 'jobdesc_batch1.txt',
        ]);
        ChatbotKnowledge::create(['title' => 'Panduan Cuti', 'content' => 'Cuti tahunan 12 hari kerja.']);

        $this->artisan('chatbot:split-jobdesc', ['--dry-run' => true])
            ->expectsOutputToContain('JOBDESC PT BDP 2026 - BATCH 1')
            ->assertSuccessful();
        $this->assertSame(2, ChatbotKnowledge::count(), '--dry-run tidak mengubah apa pun');

        $this->artisan('chatbot:split-jobdesc')->assertSuccessful();
        $this->assertSame(5, ChatbotKnowledge::count());
        $this->assertSame('Daftar Isi — JOBDESC PT BDP 2026 - BATCH 1', ChatbotKnowledge::first()->title);

        // Kedua kali: tidak ada lagi kumpulan, tidak ada yang berubah.
        $this->artisan('chatbot:split-jobdesc')
            ->expectsOutputToContain('Tidak ada entri kumpulan')
            ->assertSuccessful();
        $this->assertSame(5, ChatbotKnowledge::count());
    }

    // ── Pencarian atas entri hasil pemecahan ─────────────────────

    public function test_jabatan_ditemukan_utuh_dari_entri_hasil_pemecahan(): void
    {
        $this->ekstrak($this->entriAntre('jobdesc_batch1', 'jobdesc_batch1.txt'), $this->berkas());

        $konteks = $this->konteks('apa tugas dan wewenang Group Head Finance And Accounting?');

        $this->assertStringContainsString('_jd', $konteks, 'harus lewat mode jabatan, bukan potongan');
        $this->assertStringContainsString('Nama jabatan: Group Head Finance And Accounting', $konteks);
        $this->assertStringContainsString('laporan keuangan konsolidasi', $konteks);
        $this->assertStringContainsString('D. WEWENANG — Group Head Finance And Accounting', $konteks);

        // Jabatan lain — termasuk yang unitnya sama — tidak ikut.
        $this->assertStringNotContainsString('Nama jabatan: Staff Finance', $konteks);
        $this->assertStringNotContainsString('Nama jabatan: Auditor', $konteks);
        $this->assertSame(1, substr_count($konteks, '<DOKUMEN '));
    }

    public function test_berkas_utuh_yang_belum_dipecah_masih_bisa_dibaca(): void
    {
        // Entri lama sebelum perintah pemecah dijalankan: format baru, tetapi
        // masih satu entri raksasa. Penemu jabatan tetap harus menemukannya.
        ChatbotKnowledge::create(['title' => 'JOBDESC PT BDP 2026 - BATCH 1', 'content' => $this->berkas()]);

        $konteks = $this->konteks('job description Staff Finance');

        $this->assertStringContainsString('Nama jabatan: Staff Finance', $konteks);
        $this->assertStringContainsString('Mencatat piutang', $konteks);
        $this->assertStringNotContainsString('Nama jabatan: Auditor', $konteks);
        $this->assertStringNotContainsString('DAFTAR JOB DESCRIPTION', $konteks);
    }

    public function test_daftar_isi_bukan_jabatan(): void
    {
        $this->ekstrak($this->entriAntre('jobdesc_batch1', 'jobdesc_batch1.txt'), $this->berkas());

        // "Auditor" disebut di daftar isi juga — yang dibawa harus bloknya, bukan daftarnya.
        $konteks = $this->konteks('jobdesc Auditor');

        $this->assertStringContainsString('Nama jabatan: Auditor', $konteks);
        $this->assertStringNotContainsString('DAFTAR JOB DESCRIPTION', $konteks);
    }

    public function test_pertanyaan_umum_tidak_terseret_ke_mode_jabatan(): void
    {
        $this->ekstrak($this->entriAntre('jobdesc_batch1', 'jobdesc_batch1.txt'), $this->berkas());
        ChatbotKnowledge::create(['title' => 'Panduan Cuti', 'content' => 'Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja.']);

        $konteks = $this->konteks('berapa hak cuti tahunan?');

        $this->assertStringContainsString('12 (dua belas) hari kerja', $konteks);
        $this->assertStringNotContainsString('_jd', $konteks);
    }

    /** Entri hasil pemecahan langsung, tanpa lewat pekerjaan ekstraksi. */
    protected function entriJabatan(string $jabatan, string $pemilik = 'Pemilik', string $tugas = 'Tugas.'): ChatbotKnowledge
    {
        $blok = $this->blok($jabatan, $pemilik, 'Unit', $tugas);

        return ChatbotKnowledge::create([
            'title' => mb_substr(strtok($blok, "\n"), 0, 200),
            'content' => $blok,
            'source' => 'document',
        ]);
    }

    public function test_keterangan_dalam_kurung_tidak_wajib_diketik(): void
    {
        // Nama aslinya "… Corporate Secretary (HCS)". Tidak ada pegawai yang
        // mengetik "HCS" — dan "Secretary" yang ikut cocok hanyalah ekor dari
        // nama panjang itu, bukan jabatan yang ditanya.
        $this->entriJabatan('Group Head Human Capital & Corporate Secretary (HCS)', 'Alfian', 'Memimpin divisi HCS.');
        $this->entriJabatan('Secretary', 'Valonia', 'Mengatur agenda direksi.');

        $konteks = $this->konteks('job description Group Head Human Capital & Corporate Secretary');

        $this->assertStringContainsString('Memimpin divisi HCS.', $konteks);
        $this->assertStringNotContainsString('Mengatur agenda direksi.', $konteks);
        $this->assertSame(1, substr_count($konteks, '<DOKUMEN '));

        // Ditanya sendiri, "Secretary" tetap ketemu.
        $this->assertStringContainsString('Mengatur agenda direksi.', $this->konteks('jobdesc Secretary'));
    }

    public function test_keterangan_yang_diketik_memilih_variannya(): void
    {
        $this->entriJabatan('Staff Tax (PPh)', 'Andi', 'Menghitung PPh pasal 21.');
        $this->entriJabatan('Staff Tax (PPN)', 'Budi', 'Menyusun SPT masa PPN.');

        // Tanpa keterangan: kedua varian ikut — pengguna tidak memilih.
        $keduanya = $this->konteks('jobdesc Staff Tax');
        $this->assertStringContainsString('Menghitung PPh pasal 21.', $keduanya);
        $this->assertStringContainsString('Menyusun SPT masa PPN.', $keduanya);

        // Dengan keterangan: hanya varian itu.
        $pph = $this->konteks('jobdesc Staff Tax PPh');
        $this->assertStringContainsString('Menghitung PPh pasal 21.', $pph);
        $this->assertStringNotContainsString('Menyusun SPT masa PPN.', $pph);
    }

    public function test_kata_pokok_tidak_dihitung_dua_kali_di_keterangan(): void
    {
        // "(Staff Project)" mengulang "staff" — tidak boleh unggul atas "(GM)".
        $this->entriJabatan('Staff Engineering (Staff Project)', 'Cici', 'Mengawasi proyek.');
        $this->entriJabatan('Staff Engineering (GM)', 'Dedi', 'Merawat mesin Graha Mandiri.');

        $konteks = $this->konteks('jobdesc Staff Engineering');

        $this->assertStringContainsString('Mengawasi proyek.', $konteks);
        $this->assertStringContainsString('Merawat mesin Graha Mandiri.', $konteks);
    }

    public function test_jabatan_ditemukan_lewat_judul_walau_bukan_kandidat_fulltext(): void
    {
        // "BO" dan "MM" lebih pendek dari innodb_ft_min_token_size, jadi indeks
        // FULLTEXT hanya melihat "staff administrasi" — kata yang dipakai
        // puluhan jabatan lain. Entrinya bisa tersisih dari daftar kandidat;
        // judulnya yang menyelamatkan.
        $target = $this->entriJabatan('Staff Administrasi BO MM', 'Nurvita', 'Mengelola administrasi BO Menara Mandiri.');
        $lain = $this->entriJabatan('Staff Administrasi Umum', 'Eka', 'Administrasi umum.');

        $found = app(JobdescLocator::class)->locate(
            'apa tugas dan wewenang Staff Administrasi BO MM?',
            collect([$lain]), // kandidat FULLTEXT tanpa entri yang dicari
        );

        $this->assertNotNull($found);
        $this->assertSame(['JOB DESCRIPTION — STAFF ADMINISTRASI BO MM — Nurvita'], $found['sources']);
        $this->assertStringContainsString('Menara Mandiri', $found['passages'][0]['text']);
        $this->assertSame("doc_{$target->id}_jd01", $found['passages'][0]['id']);
    }

    public function test_kueri_fulltext_dibentuk_sesuai_aturan(): void
    {
        $retriever = app(KnowledgeRetriever::class);

        // Huruf kecil, tanpa kata umum, tanpa kata < 3 huruf, tanpa duplikat,
        // tiap kata diberi "*" untuk kecocokan awalan.
        $this->assertSame(
            'tugas* wewenang* group* head* finance* accounting*',
            $retriever->booleanQuery('Apa tugas dan wewenang Group Head Finance And Accounting? tugas!'),
        );

        // Lebih dari 12 kata bermakna dipangkas.
        $panjang = implode(' ', array_map(fn ($i) => "kata{$i}", range(1, 20)));
        $this->assertCount(12, explode(' ', $retriever->booleanQuery($panjang)));

        // Tanpa kata bermakna sama sekali: tidak ada kueri.
        $this->assertNull($retriever->booleanQuery('apa ini di ke?'));
    }

    // ── Jawaban ke klien ─────────────────────────────────────────

    public function test_jawaban_menyertakan_judul_entri_yang_dipakai(): void
    {
        config(['services.anthropic.key' => 'sk-ant-test']);
        $this->ekstrak($this->entriAntre('jobdesc_batch1', 'jobdesc_batch1.txt'), $this->berkas());

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => '**Perihal: Nama Jabatan**']],
            ]),
        ]);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/chatbot/send', ['messages' => [
                ['role' => 'user', 'content' => 'halo'],
                ['role' => 'assistant', 'content' => 'Ada yang bisa saya bantu?'],
                ['role' => 'user', 'content' => 'apa tugas dan wewenang Group Head Finance And Accounting?'],
            ]])
            ->assertOk()
            ->assertJsonPath('sources', ['JOB DESCRIPTION — GROUP HEAD FINANCE AND ACCOUNTING — Rini H. Maharani']);
    }
}
