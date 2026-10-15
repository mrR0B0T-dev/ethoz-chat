<?php

namespace Tests\Feature;

use App\Jobs\ExtractDocumentText;
use App\Models\ChatbotJobPosition;
use App\Models\ChatbotKnowledge;
use App\Models\User;
use App\Services\DocumentTextExtractor;
use App\Services\JobPositionParser;
use App\Services\JobPositionQuery;
use App\Services\KnowledgeSplitter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Lapisan jabatan terstruktur.
 *
 * Job description adalah data tabel yang tersimpan sebagai teks bebas.
 * Pertanyaan yang menuntut pendaftaran, penghitungan, atau garis pelaporan
 * tidak bisa dijawab dengan mengambil lima entri paling cocok — jawabannya
 * tersebar di puluhan entri. Di sini baris berlabel di kepala tiap blok
 * dibaca menjadi kolom, lalu diuji pada bentuk dokumen yang sebenarnya.
 */
class JobPositionTest extends TestCase
{
    use RefreshDatabase;

    /** Satu blok persis seperti berkas aslinya. */
    protected function blok(string $nama, string $pemilik, string $unit, string $atasan): string
    {
        return "JOB DESCRIPTION — ".mb_strtoupper($nama)." — {$pemilik}\n"
            ."Nama jabatan: {$nama}\n"
            ."Pemilik jabatan: {$pemilik} ({$nama})\n"
            ."Unit kerja: {$unit}\n"
            ."Atasan langsung: {$atasan}\n"
            ."Nomor dokumen: Form/BDP/011-00\n"
            ."Tanggal revisi: 01 April 2025\n"
            ."Sumber: jobdesc - batch1, halaman 406–408.\n"
            ."A. RINGKASAN PEKERJAAN — {$nama} ({$pemilik})\n"
            ."Tujuan posisi {$nama}: Memimpin fungsi terkait.\n"
            ."D. WEWENANG — {$nama} ({$pemilik})\n"
            ."Wewenang finansial: Tidak ada.\n";
    }

    /** Simpan satu blok sebagai entri pengetahuan, lalu baca jabatannya. */
    protected function simpan(string $nama, string $pemilik, string $unit, string $atasan): ChatbotKnowledge
    {
        $entry = ChatbotKnowledge::create([
            'title' => 'JOB DESCRIPTION — '.mb_strtoupper($nama).' — '.$pemilik,
            'content' => $this->blok($nama, $pemilik, $unit, $atasan),
            'source' => 'document',
            'file_name' => 'batch1.txt',
        ]);

        $this->parser()->syncFor($entry);

        return $entry;
    }

    /**
     * Rantai empat tingkat pada unit Finance & Accounting — setiap tingkat
     * menulis atasannya dengan cara yang berbeda, persis seperti dokumen:
     * nama lengkap, "&" bukan "And", singkatan DH/SH, dan kurung bersarang.
     */
    protected function seedFinance(): void
    {
        foreach ([
            ['Group Head Finance And Accounting', 'Rini H. Maharani', 'Finance & Accounting', 'Abdul Basit (Senior Executive Vice President)'],
            ['Department Head Corporate Finance', 'Bambang Siswoyo', 'Finance & Accounting', 'Rini H. Maharani (Group Head Finance & Accounting)'],
            ['Section Head Finance-1 (Account Payable)', 'Citra Chairunissa', 'Finance & Accounting', 'Bambang Siswoyo (DH Corporate Finance)'],
            ['Staff Account Payable', 'Dewi Lestari', 'Finance & Accounting', 'Citra Chairunissa (SH Finance-1 (Account Payable))'],
            ['Staff Driver', 'Slamet Riyadi', 'Human Capital', 'Eka Putra (SH General Affair)'],
        ] as [$nama, $pemilik, $unit, $atasan]) {
            $this->simpan($nama, $pemilik, $unit, $atasan);
        }
    }

    protected function parser(): JobPositionParser
    {
        return app(JobPositionParser::class);
    }

    protected function jabatan(): JobPositionQuery
    {
        return app(JobPositionQuery::class);
    }

    // ── Pembacaan blok ───────────────────────────────────────────

    public function test_baris_berlabel_dibaca_menjadi_kolom(): void
    {
        $fields = $this->parser()->parse($this->blok(
            'Group Head Finance And Accounting',
            'Rini H. Maharani',
            'Finance & Accounting',
            'Abdul Basit (Senior Executive Vice President)',
        ));

        $this->assertSame([
            'kode' => 'Form/BDP/011-00',
            'nama_jabatan' => 'Group Head Finance And Accounting',
            // "(Group Head Finance And Accounting)" di belakang nama hanya
            // mengulang jabatannya — yang disimpan orangnya.
            'pemilik' => 'Rini H. Maharani',
            'unit_kerja' => 'Finance & Accounting',
            // Atasan disimpan APA ADANYA: kurungnya memuat jabatan atasan.
            'atasan_langsung' => 'Abdul Basit (Senior Executive Vice President)',
        ], $fields);
    }

    public function test_variasi_spasi_huruf_dan_tanda_kutip_tetap_terbaca(): void
    {
        $fields = $this->parser()->parse(
            "JOB DESCRIPTION — AUDITOR — Eddy\n"
            ."NAMA JABATAN   :   \"Auditor\"\n"
            ."  pemilik jabatan:'Eddy Yudhia Kusuma'\n"
            ."Unit Kerja :  Internal Audit  \r\n"
            ."Atasan Langsung: Bayu Suryanto (DH Internal Audit)\n"
        );

        $this->assertSame('Auditor', $fields['nama_jabatan']);
        $this->assertSame('Eddy Yudhia Kusuma', $fields['pemilik']);
        $this->assertSame('Internal Audit', $fields['unit_kerja']);
        $this->assertSame('Bayu Suryanto (DH Internal Audit)', $fields['atasan_langsung']);
    }

    public function test_judul_blok_dipakai_saat_baris_berlabel_tidak_ada(): void
    {
        $fields = $this->parser()->parse(
            "JOB DESCRIPTION — AUDITOR — Eddy Yudhia Kusuma\n"
            ."A. RINGKASAN PEKERJAAN\n"
            ."Melakukan audit internal.\n"
        );

        $this->assertSame('AUDITOR', $fields['nama_jabatan']);
        $this->assertSame('Eddy Yudhia Kusuma', $fields['pemilik']);
        $this->assertNull($fields['unit_kerja']);
        $this->assertNull($fields['atasan_langsung']);
    }

    public function test_judul_tanpa_pemilik_tetap_terbaca(): void
    {
        // Sebagian blok memang tidak mencantumkan pemiliknya di judul, dan
        // tanda hubung biasa adalah bagian dari namanya.
        $fields = $this->parser()->parse("JOB DESCRIPTION — HOUSKEEPING - LANDSCAPE\nA. RINGKASAN\n");

        $this->assertSame('HOUSKEEPING - LANDSCAPE', $fields['nama_jabatan']);
        $this->assertNull($fields['pemilik']);
    }

    public function test_kepala_halaman_format_lama_dikenali(): void
    {
        // Format lama menempelkan nomor dokumen pada baris yang sama; tanpa
        // penanganan khusus, nomor itu ikut menjadi bagian nama jabatan.
        $fields = $this->parser()->parse(
            "[Halaman 1]\nJob Description\n"
            ."Nama Jabatan : Auditor No. Dok : Form/BDP/011-00\n"
            ."Unit Kerja : Internal Audit\n"
        );

        $this->assertSame('Auditor', $fields['nama_jabatan']);
        $this->assertSame('Internal Audit', $fields['unit_kerja']);
    }

    public function test_blok_yang_bukan_jabatan_dilewati_bukan_disimpan_kosong(): void
    {
        // Daftar isi berkas: menyebut jabatan berkali-kali, tetapi bukan
        // job description. Satu baris palsu di sini akan ikut terhitung pada
        // "ada berapa posisi Group Head?" dan jawabannya salah diam-diam.
        $daftarIsi = "JOB DESCRIPTION PT BDP 2026 — jobdesc - batch1 (VERSI TEKS TERSTRUKTUR)\n"
            ."Sumber: jobdesc - batch1 (488 halaman, 142 job description).\n"
            ."DAFTAR JOB DESCRIPTION (nomor. nama jabatan — pemilik jabatan — unit kerja)\n"
            ."B1v2-001. Auditor — Eddy Yudhia Kusuma — Internal Audit (halaman 1–3)\n";

        $this->assertNull($this->parser()->parse($daftarIsi));
        $this->assertNull($this->parser()->parse(
            "Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja dalam satu tahun."
        ));
        $this->assertNull($this->parser()->parse('   '));
    }

    public function test_formulir_kosong_di_dalam_pedoman_bukan_jabatan(): void
    {
        /*
         | Diambil dari PEDOMAN PELAKSANAAN Tata Kelola: formulir tanda tangan
         | dengan titik-titik untuk diisi tangan. Berlabel persis seperti job
         | description, jadi tanpa penjagaan nilai-isian ia tercatat sebagai
         | satu jabatan bernama ".." — dan setiap penghitungan jabatan ikut
         | salah tanpa terlihat salah.
         */
        $this->assertNull($this->parser()->parse(
            "LAMPIRAN - Pernyataan Kepatuhan\nNama : ..\nJabatan : ..\nUnit Kerja : ..\nTanda tangan : ____\n"
        ));
    }

    public function test_entri_yang_bukan_jabatan_tidak_menyisakan_baris(): void
    {
        $entry = ChatbotKnowledge::create([
            'title' => 'JOB DESCRIPTION — AUDITOR — Eddy',
            'content' => $this->blok('Auditor', 'Eddy', 'Internal Audit', 'Bayu (DH Internal Audit)'),
            'source' => 'document',
        ]);

        $this->assertNotNull($this->parser()->syncFor($entry));
        $this->assertDatabaseCount('chatbot_job_positions', 1);

        // Admin mengganti isinya menjadi dokumen lain: barisnya harus hilang,
        // bukan tertinggal basi dan tetap ikut terhitung.
        $entry->update(['content' => 'Cuti tahunan 12 hari kerja.']);

        $this->assertNull($this->parser()->syncFor($entry));
        $this->assertDatabaseCount('chatbot_job_positions', 0);
    }

    // ── Pengisian saat unggah ────────────────────────────────────

    public function test_unggahan_mengisi_kedua_tabel_sekaligus(): void
    {
        $pemisah = "\n".str_repeat('=', 80)."\n";
        $isi = "Daftar isi berkas.\nB1v2-001. Auditor — Eddy — Internal Audit\n"
            .$pemisah.$this->blok('Auditor', 'Eddy Yudhia Kusuma', 'Internal Audit', 'Bayu Suryanto (DH Internal Audit)')
            .$pemisah.$this->blok('Staff Driver', 'Slamet Riyadi', 'Human Capital', 'Eka Putra (SH General Affair)');

        $entry = ChatbotKnowledge::create([
            'title' => 'batch1', 'content' => '', 'source' => 'document',
            'file_name' => 'batch1.txt', 'status' => ChatbotKnowledge::STATUS_QUEUED,
        ]);

        Storage::fake('local');
        Storage::disk('local')->put('chatbot-documents/batch1.txt', $isi);

        (new ExtractDocumentText($entry->id, 'local', 'chatbot-documents/batch1.txt', 'txt', 'batch1.txt'))
            ->handle(app(DocumentTextExtractor::class), app(KnowledgeSplitter::class));

        // Tiga entri pengetahuan (daftar isi + dua jabatan), tetapi hanya dua
        // di antaranya jabatan.
        $this->assertSame(3, ChatbotKnowledge::count());
        $this->assertSame(2, ChatbotJobPosition::count());

        $this->assertDatabaseHas('chatbot_job_positions', [
            'nama_jabatan' => 'Auditor',
            'pemilik' => 'Eddy Yudhia Kusuma',
            'unit_kerja' => 'Internal Audit',
            'atasan_langsung' => 'Bayu Suryanto (DH Internal Audit)',
        ]);

        // Barisnya menunjuk ke entri yang memuat teks jabatan itu.
        $position = ChatbotJobPosition::where('nama_jabatan', 'Auditor')->firstOrFail();
        $this->assertStringContainsString('Nama jabatan: Auditor', $position->knowledge->content);
    }

    public function test_berkas_berisi_satu_jabatan_juga_terbaca(): void
    {
        // Berkas satu jabatan tidak dipecah (pemecahan baru berlaku sejak dua
        // blok), jadi jalur ini mudah terlewat.
        $entry = ChatbotKnowledge::create([
            'title' => 'auditor', 'content' => '', 'source' => 'document',
            'file_name' => 'auditor.txt', 'status' => ChatbotKnowledge::STATUS_QUEUED,
        ]);

        Storage::fake('local');
        Storage::disk('local')->put(
            'chatbot-documents/auditor.txt',
            $this->blok('Auditor', 'Eddy', 'Internal Audit', 'Bayu (DH Internal Audit)'),
        );

        (new ExtractDocumentText($entry->id, 'local', 'chatbot-documents/auditor.txt', 'txt', 'auditor.txt'))
            ->handle(app(DocumentTextExtractor::class), app(KnowledgeSplitter::class));

        $this->assertSame(1, ChatbotKnowledge::count());
        $this->assertSame(1, ChatbotJobPosition::count());
    }

    public function test_blok_yang_tidak_terbaca_tidak_menggagalkan_unggahan(): void
    {
        $pemisah = "\n".str_repeat('=', 80)."\n";
        // Blok kedua punya baris "Nama jabatan:" (jadi ikut terpecah) tetapi
        // nilainya kosong — tidak bisa menjadi baris jabatan.
        $isi = $this->blok('Auditor', 'Eddy', 'Internal Audit', 'Bayu (DH Internal Audit)')
            .$pemisah."JOB DESCRIPTION\nNama jabatan:\nIsi rusak.\n"
            .$pemisah.$this->blok('Staff Driver', 'Slamet', 'Human Capital', 'Eka (SH General Affair)');

        $entry = ChatbotKnowledge::create([
            'title' => 'batch1', 'content' => '', 'source' => 'document',
            'file_name' => 'batch1.txt', 'status' => ChatbotKnowledge::STATUS_QUEUED,
        ]);

        Storage::fake('local');
        Storage::disk('local')->put('chatbot-documents/batch1.txt', $isi);

        (new ExtractDocumentText($entry->id, 'local', 'chatbot-documents/batch1.txt', 'txt', 'batch1.txt'))
            ->handle(app(DocumentTextExtractor::class), app(KnowledgeSplitter::class));

        // Unggahannya tetap selesai dan dua jabatan yang sehat tetap tercatat.
        $this->assertSame(ChatbotKnowledge::STATUS_DONE, $entry->fresh()->status);
        $this->assertSame(3, ChatbotKnowledge::count());
        $this->assertSame(2, ChatbotJobPosition::count());
    }

    public function test_penyuntingan_entri_dari_konsol_memperbarui_barisnya(): void
    {
        $entry = ChatbotKnowledge::create([
            'title' => 'JOB DESCRIPTION — AUDITOR — Eddy',
            'content' => $this->blok('Auditor', 'Eddy', 'Internal Audit', 'Bayu (DH Internal Audit)'),
            'source' => 'document',
        ]);
        $this->parser()->syncFor($entry);

        $this->actingAs(User::factory()->create(['role' => 'hr']))
            ->putJson("/api/admin/chatbot/knowledge/{$entry->id}", [
                'title' => 'JOB DESCRIPTION — AUDITOR — Eddy',
                'content' => $this->blok('Auditor', 'Eddy', 'Internal Audit Pusat', 'Bayu (GH Internal Audit)'),
            ])
            ->assertOk();

        $this->assertDatabaseHas('chatbot_job_positions', [
            'knowledge_id' => $entry->id,
            'unit_kerja' => 'Internal Audit Pusat',
            'atasan_langsung' => 'Bayu (GH Internal Audit)',
        ]);
        $this->assertDatabaseCount('chatbot_job_positions', 1);
    }

    public function test_entri_dihapus_ikut_menghapus_baris_jabatannya(): void
    {
        $this->seedFinance();
        $this->assertSame(5, ChatbotJobPosition::count());

        ChatbotKnowledge::where('title', 'like', '%STAFF DRIVER%')->delete();

        $this->assertSame(4, ChatbotJobPosition::count());
    }

    // ── Perintah pengisian ulang ─────────────────────────────────

    public function test_perintah_mengisi_tabel_dan_melaporkan_ringkasan(): void
    {
        // Dua jabatan + satu entri dokumen yang bukan jabatan.
        ChatbotKnowledge::create([
            'title' => 'JOB DESCRIPTION — AUDITOR — Eddy',
            'content' => $this->blok('Auditor', 'Eddy', 'Internal Audit', 'Bayu (DH Internal Audit)'),
            'source' => 'document', 'file_name' => 'batch1.txt',
        ]);
        ChatbotKnowledge::create([
            'title' => 'JOB DESCRIPTION — STAFF DRIVER — Slamet',
            'content' => $this->blok('Staff Driver', 'Slamet', 'Human Capital', 'Eka (SH General Affair)'),
            'source' => 'document', 'file_name' => 'batch1.txt',
        ]);
        ChatbotKnowledge::create([
            'title' => 'PEDOMAN PELAKSANAAN - Cuti', 'content' => 'Cuti tahunan 12 hari kerja.',
            'source' => 'document', 'file_name' => 'pp-cuti.docx',
        ]);
        // Entri manual tidak ikut dibaca — perintah ini hanya menyusuri dokumen.
        ChatbotKnowledge::create(['title' => 'Catatan', 'content' => 'Isi bebas.']);

        $this->artisan('chatbot:parse-positions')
            ->expectsOutputToContain('Terbaca sebagai jabatan : 2')
            ->expectsOutputToContain('Dilewati (bukan jabatan): 1')
            ->expectsOutputToContain('Gagal dibaca            : 0')
            ->assertSuccessful();

        $this->assertSame(2, ChatbotJobPosition::count());
    }

    public function test_pengisian_ulang_tidak_menggandakan_baris(): void
    {
        $this->seedFinance();
        $this->assertSame(5, ChatbotJobPosition::count());

        $ids = ChatbotJobPosition::orderBy('id')->pluck('id')->all();

        $this->artisan('chatbot:parse-positions')->assertSuccessful();
        $this->artisan('chatbot:parse-positions')->assertSuccessful();

        $this->assertSame(5, ChatbotJobPosition::count());
        // Baris yang sama diperbarui, bukan diganti baris baru.
        $this->assertSame($ids, ChatbotJobPosition::orderBy('id')->pluck('id')->all());
    }

    public function test_opsi_fresh_membangun_ulang_tabel(): void
    {
        $this->seedFinance();

        // Baris yatim dari pembacaan lama yang polanya sudah diperbaiki.
        $yatim = ChatbotJobPosition::first();
        $yatim->update(['nama_jabatan' => 'SALAH BACA']);

        $this->artisan('chatbot:parse-positions', ['--fresh' => true])
            ->expectsOutputToContain('Tabel jabatan dikosongkan.')
            ->assertSuccessful();

        $this->assertSame(5, ChatbotJobPosition::count());
        $this->assertDatabaseMissing('chatbot_job_positions', ['nama_jabatan' => 'SALAH BACA']);
    }

    // ── Kueri terstruktur ────────────────────────────────────────

    public function test_by_unit_mengembalikan_jabatan_pada_unit_itu(): void
    {
        $this->seedFinance();

        $rows = $this->jabatan()->byUnit('Finance & Accounting');

        $this->assertCount(4, $rows);
        $this->assertSame([
            'Group Head Finance And Accounting',
            'Department Head Corporate Finance',
            'Section Head Finance-1 (Account Payable)',
            'Staff Account Payable',
        ], $rows->pluck('nama_jabatan')->all());

        // Bentuk barisnya tetap: lima kolom, tanpa kolom internal.
        $this->assertSame(
            ['nama_jabatan', 'pemilik', 'unit_kerja', 'atasan_langsung', 'knowledge_id'],
            array_keys($rows->first()),
        );

        // "and" dan "&" dianggap sama — pegawai mengetik salah satunya.
        $this->assertCount(4, $this->jabatan()->byUnit('finance and accounting'));
        $this->assertCount(0, $this->jabatan()->byUnit('Legal'));
    }

    public function test_supervisor_of_mengembalikan_nilai_apa_adanya(): void
    {
        $this->seedFinance();

        $this->assertSame(
            'Abdul Basit (Senior Executive Vice President)',
            $this->jabatan()->supervisorOf('Group Head Finance And Accounting'),
        );

        // Ditanya dengan "&" pun tetap ketemu.
        $this->assertSame(
            'Rini H. Maharani (Group Head Finance & Accounting)',
            $this->jabatan()->supervisorOf('Department Head Corporate Finance'),
        );

        $this->assertNull($this->jabatan()->supervisorOf('Jabatan Yang Tidak Ada'));
    }

    public function test_subordinates_of_memahami_singkatan_dan_ampersand(): void
    {
        $this->seedFinance();

        // Atasannya tertulis "Rini H. Maharani (Group Head Finance & Accounting)"
        // sedangkan jabatannya tercatat "... Finance And Accounting".
        $this->assertSame(
            ['Department Head Corporate Finance'],
            $this->jabatan()->subordinatesOf('Group Head Finance And Accounting')->pluck('nama_jabatan')->all(),
        );

        // Atasannya disingkat "DH Corporate Finance".
        $this->assertSame(
            ['Section Head Finance-1 (Account Payable)'],
            $this->jabatan()->subordinatesOf('Department Head Corporate Finance')->pluck('nama_jabatan')->all(),
        );

        // Kurung bersarang: "(SH Finance-1 (Account Payable))".
        $this->assertSame(
            ['Staff Account Payable'],
            $this->jabatan()->subordinatesOf('Section Head Finance-1 (Account Payable)')->pluck('nama_jabatan')->all(),
        );

        $this->assertCount(0, $this->jabatan()->subordinatesOf('Staff Account Payable'));
    }

    public function test_atasan_dengan_dua_jabatan_sekaligus_terbaca_keduanya(): void
    {
        // Satu orang disebut dengan dua jabatan berturut-turut. Pola rakus
        // menyatukannya menjadi satu nama rusak — "Deputy GH Building
        // Management) (GH Building Management" — dan garis pelaporannya putus.
        $this->simpan('Group Head Building Management', 'Yandra Nelfri', 'Building Management', 'Dirut (Direktur Utama)');
        $this->simpan('Deputy Group Head Building Management', 'Imas Setiasih', 'Building Management', 'Dirut (Direktur Utama)');
        $this->simpan('Staff Building Admin', 'Rina', 'Building Management',
            'Yandra Nelfri (Deputy GH Building Management) (GH Building Management)');

        $this->assertSame(
            ['Staff Building Admin'],
            $this->jabatan()->subordinatesOf('Group Head Building Management')->pluck('nama_jabatan')->all(),
        );
        $this->assertSame(
            ['Staff Building Admin'],
            $this->jabatan()->subordinatesOf('Deputy Group Head Building Management')->pluck('nama_jabatan')->all(),
        );
    }

    public function test_keterangan_dalam_kurung_pada_nama_jabatan_tidak_wajib_ditulis_atasannya(): void
    {
        // Jabatannya tercatat "... (SEVP)", tetapi bawahannya menulis atasan
        // tanpa keterangan itu.
        $this->simpan('Senior Executive Vice President (SEVP)', 'Abdul Basit', 'Direksi', 'Ronny Amir (Direktur Utama)');
        $this->simpan('Group Head Finance And Accounting', 'Rini H. Maharani', 'Finance & Accounting',
            'Abdul Basit (Senior Executive Vice President)');

        $this->assertSame(
            ['Group Head Finance And Accounting'],
            $this->jabatan()->subordinatesOf('Senior Executive Vice President (SEVP)')->pluck('nama_jabatan')->all(),
        );
    }

    public function test_ejaan_dan_jamak_yang_berbeda_di_dokumen_tetap_tersambung(): void
    {
        // Ketiganya salah tulis pada dokumen sumber, untuk jabatan yang sama:
        // "Operation" vs "Operations", "Departement" vs "Department", dan
        // "Dept. Head." vs "DH".
        $this->simpan('Section Head Building Operations', 'Agus', 'Building Management', 'Budi (DH Building)');
        $this->simpan('Departement Head Corporate Secretary', 'Cahyo', 'Corporate Secretary', 'Alfian (GH HCS)');
        $this->simpan('Dept. Head. Outsourcing Business', 'Dedi', 'Outsource Management', 'Eka (GH OSM)');

        $this->simpan('Staff Teknisi', 'Fajar', 'Building Management', 'Agus (SH Building Operation)');
        $this->simpan('Staff Sekretariat', 'Gita', 'Corporate Secretary', 'Cahyo (DH Corporate Secretary)');
        $this->simpan('Staff Outsourcing', 'Hadi', 'Outsource Management', 'Dedi (DH Outsourcing Business)');

        $this->assertSame(['Staff Teknisi'],
            $this->jabatan()->subordinatesOf('Section Head Building Operations')->pluck('nama_jabatan')->all());
        $this->assertSame(['Staff Sekretariat'],
            $this->jabatan()->subordinatesOf('Departement Head Corporate Secretary')->pluck('nama_jabatan')->all());
        $this->assertSame(['Staff Outsourcing'],
            $this->jabatan()->subordinatesOf('Dept. Head. Outsourcing Business')->pluck('nama_jabatan')->all());
    }

    public function test_by_name_mencocokkan_persis_lebih_dulu_lalu_sebagian(): void
    {
        $this->seedFinance();

        $this->assertSame(
            ['Staff Account Payable'],
            $this->jabatan()->byName('staff account payable')->pluck('nama_jabatan')->all(),
        );

        // Tidak persis: seluruh kata yang ditanya harus ada di namanya.
        $this->assertSame(
            ['Department Head Corporate Finance'],
            $this->jabatan()->byName('corporate finance')->pluck('nama_jabatan')->all(),
        );

        $this->assertCount(0, $this->jabatan()->byName('tidak ada'));
        $this->assertCount(0, $this->jabatan()->byName('   '));
    }

    public function test_count_by_unit_menghitung_per_unit(): void
    {
        $this->seedFinance();

        $this->assertSame([
            ['unit_kerja' => 'Finance & Accounting', 'count' => 4],
            ['unit_kerja' => 'Human Capital', 'count' => 1],
        ], $this->jabatan()->countByUnit()->all());
    }
}
