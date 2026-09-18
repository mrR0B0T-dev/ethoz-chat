<?php

namespace Tests\Feature;

use App\Jobs\ExtractDocumentText;
use App\Models\ChatbotKnowledge;
use App\Models\User;
use App\Services\DocumentTextExtractor;
use App\Services\KnowledgeSplitter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kategori dokumen: dipilih admin di konsol, dihitung di halaman pemantauan.
 *
 * Pilihannya tetap (config chatbot.categories) supaya bisa dihitung dan
 * disaring; yang tidak dipilih admin ditebak dari judul/nama berkas.
 */
class KnowledgeCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function admin(): User
    {
        return User::factory()->create(['role' => 'hr']);
    }

    // ── Tebakan kategori ─────────────────────────────────────────

    public function test_kategori_ditebak_dari_judul_dan_nama_berkas(): void
    {
        // Judul-judul yang benar-benar ada di basis pengetahuan.
        foreach ([
            ['PEDOMAN PELAKSANAAN - Presensi 2023', 'Pedoman Pelaksanaan Presensi - DONE.docx', 'pedoman'],
            ['PEDOMAN PELAKSANAAN - Waktu Kerja & Kerja Lembur 2', 'PP Waktu Kerja & Kerja Lembur_0001 - DONE.docx', 'pedoman'],
            ['MEMO - Mekanisme Pengambilan Cuti Besar 2025', 'Memo Mekanisme Pengambilan Cuti Besar - DONE.docx', 'memo'],
            // "Panduan" ada di judul, tetapi ini memo: yang spesifik menang.
            ['MEMO - Panduan Pakaian Kerja 2022', 'Panduan Pakaian Kerja - DONE.docx', 'memo'],
            ['SURAT EDARAN - Kebijakan Pinjaman Pegawai 2017', 'SE Kebijakan Pinjaman Pegawai - DONE.docx', 'surat_edaran'],
            ['STRUKTUR ORGANISASI - Update 11 Sep 2026', 'struktur_organisasi_update_11sep2026.txt', 'struktur'],
            ['JOBDESC PT BDP 2026 - BATCH 1', 'jobdesc_pt_bdp_2026_batch1.txt', 'jobdesc'],
            ['JOB DESCRIPTION — AUDITOR — Eddy Yudhia Kusuma', 'jobdesc_pt_bdp_2026_batch1.txt', 'jobdesc'],
            ['Daftar Isi — JOBDESC PT BDP 2026 - BATCH 1', null, 'jobdesc'],
            // Nama berkas saja yang memberi petunjuk.
            ['batch1', 'jobdesc_batch1.txt', 'jobdesc'],
            ['Catatan rapat', 'rapat.txt', 'lainnya'],
            ['Jatah Cuti', null, 'lainnya'],
        ] as [$title, $file, $expected]) {
            $this->assertSame($expected, ChatbotKnowledge::inferCategory($title, $file), "'{$title}' / '{$file}'");
        }
    }

    // ── Entri manual (CRUD) ──────────────────────────────────────

    public function test_entri_manual_tanpa_kategori_ditebak_dari_judul(): void
    {
        $this->actingAs($this->admin())
            ->postJson('/api/admin/chatbot/knowledge', [
                'title' => 'Memo Jam Kerja Ramadan',
                'content' => 'Jam kerja selama Ramadan 08.00–15.00.',
            ])
            ->assertCreated()
            ->assertJsonPath('category', 'memo');
    }

    public function test_kategori_pilihan_admin_dihormati_dan_bisa_diubah(): void
    {
        $admin = $this->admin();

        $id = $this->actingAs($admin)
            ->postJson('/api/admin/chatbot/knowledge', [
                'title' => 'Memo Jam Kerja Ramadan',
                'content' => 'Jam kerja selama Ramadan 08.00–15.00.',
                'category' => 'pedoman',
            ])
            ->assertCreated()
            ->assertJsonPath('category', 'pedoman')
            ->json('id');

        $this->actingAs($admin)
            ->putJson("/api/admin/chatbot/knowledge/{$id}", [
                'title' => 'Memo Jam Kerja Ramadan',
                'content' => 'Jam kerja selama Ramadan 08.00–15.00.',
                'category' => 'memo',
            ])
            ->assertOk()
            ->assertJsonPath('category', 'memo');

        // Tanpa kolom category, nilai lama tidak disentuh.
        $this->actingAs($admin)
            ->putJson("/api/admin/chatbot/knowledge/{$id}", [
                'title' => 'Memo Jam Kerja Ramadan (rev)',
                'content' => 'Jam kerja selama Ramadan 08.00–15.00.',
            ])
            ->assertOk()
            ->assertJsonPath('category', 'memo');

        $this->actingAs($admin)
            ->getJson('/api/admin/chatbot/knowledge')
            ->assertOk()
            ->assertJsonPath('0.category', 'memo');
    }

    public function test_kategori_di_luar_pilihan_ditolak(): void
    {
        $this->actingAs($this->admin())
            ->postJson('/api/admin/chatbot/knowledge', [
                'title' => 'Apa saja',
                'content' => 'Isi.',
                'category' => 'rahasia',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category');
    }

    // ── Unggahan ─────────────────────────────────────────────────

    public function test_unggahan_membawa_kategori_pilihan_admin(): void
    {
        Queue::fake();
        Storage::fake('local');

        $this->actingAs($this->admin())
            ->post('/api/admin/chatbot/documents', [
                'file' => UploadedFile::fake()->createWithContent('aturan.txt', 'Isi.'),
                'category' => 'surat_edaran',
            ])
            ->assertAccepted()
            ->assertJsonPath('category', 'surat_edaran');
    }

    public function test_unggahan_tanpa_kategori_ditebak_dari_nama_berkas(): void
    {
        Queue::fake();
        Storage::fake('local');

        $this->actingAs($this->admin())
            ->post('/api/admin/chatbot/documents', [
                'file' => UploadedFile::fake()->createWithContent('SE Kebijakan Pinjaman.txt', 'Isi.'),
            ])
            ->assertAccepted()
            ->assertJsonPath('category', 'surat_edaran');

        $this->actingAs($this->admin())
            ->post('/api/admin/chatbot/documents', [
                'file' => UploadedFile::fake()->createWithContent('rapat.txt', 'Isi.'),
            ])
            ->assertAccepted()
            ->assertJsonPath('category', 'lainnya');
    }

    public function test_status_dokumen_menyertakan_kategori(): void
    {
        ChatbotKnowledge::create([
            'title' => 'Pindaian', 'content' => '', 'source' => 'document',
            'file_name' => 'pindaian.png', 'category' => 'memo',
            'status' => ChatbotKnowledge::STATUS_PROCESSING,
        ]);

        $this->actingAs($this->admin())
            ->getJson('/api/admin/chatbot/documents/status')
            ->assertOk()
            ->assertJsonPath('documents.0.category', 'memo');
    }

    // ── Pemecahan berkas job description ─────────────────────────

    protected function berkasJobdesc(): string
    {
        $blok = fn ($j) => "JOB DESCRIPTION — ".mb_strtoupper($j)." — Pemilik\nNama jabatan: {$j}\nTugas.\n";

        return "Daftar isi.\n\n=====\n".$blok('Auditor')."\n=====\n".$blok('Staff Driver')."\n";
    }

    protected function ekstrak(ChatbotKnowledge $entry): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('chatbot-documents/batch1.txt', $this->berkasJobdesc());

        (new ExtractDocumentText($entry->id, 'local', 'chatbot-documents/batch1.txt', 'txt', 'batch1.txt'))
            ->handle(app(DocumentTextExtractor::class), app(KnowledgeSplitter::class));
    }

    public function test_entri_hasil_pemecahan_berkategori_jobdesc(): void
    {
        // Nama berkas tidak memberi petunjuk, jadi entrinya masih "lainnya" —
        // isinya yang menentukan: kumpulan job description.
        $entry = ChatbotKnowledge::create([
            'title' => 'batch1', 'content' => '', 'source' => 'document',
            'file_name' => 'batch1.txt', 'status' => ChatbotKnowledge::STATUS_QUEUED,
        ]);
        $this->assertSame('lainnya', $entry->fresh()->category);

        $this->ekstrak($entry);

        $this->assertSame(3, ChatbotKnowledge::count());
        $this->assertSame(3, ChatbotKnowledge::where('category', 'jobdesc')->count());
    }

    public function test_kategori_pilihan_admin_diwariskan_ke_entri_pecahan(): void
    {
        $entry = ChatbotKnowledge::create([
            'title' => 'batch1', 'content' => '', 'source' => 'document',
            'file_name' => 'batch1.txt', 'category' => 'pedoman',
            'status' => ChatbotKnowledge::STATUS_QUEUED,
        ]);

        $this->ekstrak($entry);

        $this->assertSame(3, ChatbotKnowledge::where('category', 'pedoman')->count());
    }

    // ── Pemantauan ───────────────────────────────────────────────

    public function test_pemantauan_menghitung_dokumen_per_kategori(): void
    {
        ChatbotKnowledge::create(['title' => 'PP Cuti', 'content' => 'x', 'source' => 'document', 'file_name' => 'pp-cuti.docx', 'category' => 'pedoman']);
        ChatbotKnowledge::create(['title' => 'PP Lembur', 'content' => 'x', 'source' => 'document', 'file_name' => 'pp-lembur.docx', 'category' => 'pedoman']);
        ChatbotKnowledge::create(['title' => 'Jatah Cuti', 'content' => 'x', 'category' => 'pedoman']); // manual
        // Satu berkas jobdesc → tiga entri: berkas dihitung SATU.
        foreach (['Daftar Isi', 'Auditor', 'Staff Driver'] as $t) {
            ChatbotKnowledge::create(['title' => $t, 'content' => 'x', 'source' => 'document', 'file_name' => 'batch1.txt', 'category' => 'jobdesc']);
        }
        // Entri lama, di luar rentang 7 hari.
        ChatbotKnowledge::create(['title' => 'Memo Lama', 'content' => 'x', 'category' => 'memo', 'created_at' => now()->subDays(30)]);

        $k = $this->actingAs($this->admin())
            ->getJson('/api/admin/chatbot/metrics?days=7')
            ->assertOk()
            ->json('knowledge');

        $this->assertSame(7, $k['total']);
        $this->assertSame(3, $k['files']);

        $byKey = collect($k['by_category'])->keyBy('key');

        // Semua kategori hadir dalam urutan config, yang kosong pun nol.
        $this->assertSame(array_keys(ChatbotKnowledge::categories()), $byKey->keys()->all());

        $this->assertSame(['label' => 'Pedoman Pelaksanaan', 'entries' => 3, 'files' => 2, 'added' => 3],
            collect($byKey['pedoman'])->only(['label', 'entries', 'files', 'added'])->all());
        $this->assertSame(['entries' => 3, 'files' => 1, 'added' => 3],
            collect($byKey['jobdesc'])->only(['entries', 'files', 'added'])->all());
        $this->assertSame(['entries' => 1, 'files' => 0, 'added' => 0],
            collect($byKey['memo'])->only(['entries', 'files', 'added'])->all());
        $this->assertSame(0, $byKey['surat_edaran']['entries']);
    }

    // ── Halaman ──────────────────────────────────────────────────

    public function test_konsol_dan_pemantauan_memuat_kait_kategori(): void
    {
        $admin = $this->admin();

        $konsol = $this->actingAs($admin)->get('/admin/chatbot')->assertOk()->getContent();
        foreach (['id="uploadCategory"', 'id="kbFilters"', 'Pedoman Pelaksanaan', 'const CATEGORIES ='] as $needle) {
            $this->assertStringContainsString($needle, $konsol);
        }

        $monitor = $this->actingAs($admin)->get('/admin/chatbot/monitor')->assertOk()->getContent();
        foreach (['id="categories"', 'id="catSummary"', 'Dokumen per Kategori', 'renderCategories(m.knowledge)'] as $needle) {
            $this->assertStringContainsString($needle, $monitor);
        }
    }
}
