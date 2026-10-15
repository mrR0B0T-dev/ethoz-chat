<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Services\KnowledgeRetriever;
use App\Services\SectionSuggester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Chip pertanyaan lanjutan dari judul bagian dokumen yang ditemukan.
 *
 * Contoh isi di sini meniru format yang benar-benar tersimpan di basis
 * pengetahuan — termasuk "gangguannya": baris bagan organisasi ("1. DIR BFA
 * — Nama"), kode kompetensi ("1. MKK-CAF-001 — …"), garis "=====", judul
 * induk tanpa isi, dan memo hasil ekstraksi PDF tanpa baris kosong.
 */
class SectionSuggesterTest extends TestCase
{
    use RefreshDatabase;

    protected function jabatan(string $nama = 'Staff Driver', string $pemilik = 'Aditia Pradana', bool $denganWewenang = true): ChatbotKnowledge
    {
        $upper = mb_strtoupper($nama);
        $wewenang = $denganWewenang
            ? "D. WEWENANG — {$nama} ({$pemilik})\nWewenang finansial {$nama}:\n- Dapat mengusulkan pengisian bahan bakar kendaraan.\n\n"
            : '';

        return ChatbotKnowledge::create([
            'title' => "JOB DESCRIPTION — {$upper} — {$pemilik}",
            'content' => "JOB DESCRIPTION — {$upper} — {$pemilik}\n"
                ."Nama jabatan: {$nama}\n"
                ."Pemilik jabatan: {$pemilik} ({$nama})\n\n"
                ."A. RINGKASAN PEKERJAAN — {$nama} ({$pemilik})\n"
                ."Tujuan posisi {$nama}: Menjamin kelancaran transportasi operasional perusahaan.\n\n"
                ."B. INTERAKSI HUBUNGAN KERJA — {$nama} ({$pemilik})\n"
                ."Bagan hubungan kerja pada dokumen (dari atas ke bawah):\n"
                ."1. DIR BFA — Asokamala Eka Dewi\n"
                ."2. SEVP — Abdul Basit\n"
                ."3. GH Human Capital & Corporate Secretary — Alfian A.P\n\n"
                ."C. TUGAS DAN TANGGUNG JAWAB — {$nama} ({$pemilik})\n"
                ."1. Mengoperasikan armada kendaraan sesuai jadwal.\n\n"
                .$wewenang
                ."E. KUALIFIKASI UMUM — {$nama} ({$pemilik})\n"
                ."1. MKK-CAF-001 — Vehicle Operation & Safety Driving — Lv.3\n"
                ."Persyaratan Minimum:\n- Pendidikan: SMA\n\n"
                ."F. PERNYATAAN DAN PENANDATANGAN — {$nama} ({$pemilik})\n"
                ."Pemilik jabatan: {$pemilik} ({$nama})",
        ]);
    }

    protected function pedoman(): ChatbotKnowledge
    {
        $garis = str_repeat('=', 60);
        $judul = fn (string $nomor, string $nama) => "{$nomor} {$nama} — Pedoman Pelaksanaan BDP Easy PT Bumi Daya Plaza\n{$garis}\n";

        return ChatbotKnowledge::create([
            'title' => 'PEDOMAN PELAKSANAAN - BDP Easy 2024',
            'content' => "PEDOMAN PELAKSANAAN BDP EASY PT BUMI DAYA PLAZA\n\n"
                .$judul('I.', 'PENDAHULUAN')."\n"
                .$judul('I.A.', 'MAKSUD')."Pedoman ini menjadi acuan penilaian kinerja pegawai.\n\n"
                .$judul('II.', 'KETENTUAN UMUM')."\n"
                .$judul('II.A.', 'ASPEK KUALITATIF')."Penilaian perilaku mencakup competency dan core values.\n\n"
                .$judul('II.B.', 'RANGE NILAI')."Range nilai Key Performance Indicator (KPI), dari nilai 0 sampai 5.\n\n"
                .$judul('III.A.', 'TATA CARA PENGISIAN KPI DI HCMS')."KPI diisi melalui aplikasi HCMS setiap awal tahun.\n",
        ]);
    }

    /** @return list<array{label:string, question:string}> */
    protected function chips(string $question): array
    {
        $found = app(KnowledgeRetriever::class)->search($question, $question);

        return app(SectionSuggester::class)->suggest($question, $found['passages']);
    }

    // ── Job description ──────────────────────────────────────────

    public function test_jabatan_menawarkan_bagian_yang_ada_dengan_pertanyaan_utuh(): void
    {
        $this->jabatan();

        $chips = $this->chips('Apa jobdesc Staff Driver?');

        $this->assertSame([
            ['label' => 'Ringkasan Pekerjaan', 'question' => 'Apa ringkasan pekerjaan Staff Driver?'],
            ['label' => 'Interaksi Hubungan Kerja', 'question' => 'Apa interaksi hubungan kerja Staff Driver?'],
            ['label' => 'Tugas dan Tanggung Jawab', 'question' => 'Apa tugas dan tanggung jawab Staff Driver?'],
            ['label' => 'Wewenang', 'question' => 'Apa wewenang Staff Driver?'],
        ], $chips);
    }

    public function test_bagian_yang_ditanyakan_tidak_ditawarkan_lagi(): void
    {
        $this->jabatan();

        $labels = array_column($this->chips('Apa wewenang Staff Driver?'), 'label');

        $this->assertNotContains('Wewenang', $labels);
        // Kata pertama yang khas sudah cukup: "tugas" → Tugas dan Tanggung Jawab.
        $this->assertNotContains('Tugas dan Tanggung Jawab', array_column($this->chips('Apa tugas Staff Driver?'), 'label'));
    }

    public function test_bagian_yang_tidak_ada_tidak_pernah_ditawarkan(): void
    {
        $this->jabatan(denganWewenang: false);

        $labels = array_column($this->chips('Apa jobdesc Staff Driver?'), 'label');

        $this->assertNotContains('Wewenang', $labels);
        $this->assertContains('Kualifikasi Umum', $labels);
    }

    public function test_baris_bagan_kode_kompetensi_dan_kerangka_bukan_bagian(): void
    {
        $this->jabatan();

        $labels = array_column($this->chips('Apa wewenang Staff Driver?'), 'label');

        foreach ($labels as $label) {
            $this->assertDoesNotMatchRegularExpression('/DIR|SEVP|Sevp|MKK|Pernyataan/u', $label);
        }
    }

    public function test_paling_banyak_empat_dan_pemegang_jabatan_sama_tidak_menggandakan(): void
    {
        $this->jabatan('Staff Driver', 'Aditia Pradana');
        $this->jabatan('Staff Driver', 'Ngateman');

        $chips = $this->chips('Apa jobdesc Staff Driver?');

        $this->assertCount(SectionSuggester::MAX, $chips);
        $this->assertSame(array_unique(array_column($chips, 'label')), array_column($chips, 'label'));
    }

    // ── Dokumen biasa ────────────────────────────────────────────

    public function test_pedoman_menawarkan_bagian_berisi_dengan_singkatan_tetap_kapital(): void
    {
        $this->pedoman();

        $chips = $this->chips('Berapa range nilai KPI?');
        $labels = array_column($chips, 'label');

        $this->assertNotContains('Range Nilai', $labels);              // yang ditanyakan
        $this->assertNotContains('Ketentuan Umum', $labels);           // judul induk tanpa isi
        $this->assertNotContains('Pendahuluan', $labels);              // kerangka
        $this->assertNotContains('Maksud', $labels);                   // kerangka
        $this->assertContains('Aspek Kualitatif', $labels);
        $this->assertContains('Tata Cara Pengisian KPI di HCMS', $labels);
        $this->assertContains(
            'Apa isi bagian Tata Cara Pengisian KPI di HCMS dalam Pedoman Pelaksanaan BDP Easy?',
            array_column($chips, 'question'),
        );
    }

    public function test_bagian_bersaudara_dibedakan_oleh_kata_khasnya(): void
    {
        ChatbotKnowledge::create([
            'title' => 'SURAT EDARAN - Kebijakan Pinjaman Pegawai 2017',
            // Hasil ekstraksi PDF: tanpa baris kosong di antara bagian.
            'content' => "SURAT EDARAN\n1. PENDAHULUAN\nKebijakan pinjaman bagi pegawai tetap.\n"
                ."2. FASILITAS PINJAMAN PENDIDIKAN\nPinjaman untuk biaya pendidikan anak pegawai.\n"
                ."3. FASILITAS PINJAMAN DARURAT\nPinjaman darurat untuk musibah yang menimpa pegawai.\n"
                ."4. FASILITAS PINJAMAN SARANA\nPinjaman untuk sarana penunjang pekerjaan pegawai.\n",
        ]);

        $labels = array_column($this->chips('Bagaimana ketentuan fasilitas pinjaman darurat?'), 'label');

        $this->assertNotContains('Fasilitas Pinjaman Darurat', $labels);
        $this->assertContains('Fasilitas Pinjaman Pendidikan', $labels);
        $this->assertContains('Fasilitas Pinjaman Sarana', $labels);
    }

    public function test_bagian_di_sekitar_jawaban_didahulukan(): void
    {
        config(['chatbot.retrieval.passage_chars' => 300]);
        $isi = fn (string $kata) => str_repeat("Ketentuan {$kata} berlaku untuk seluruh pegawai tetap perusahaan. ", 5);

        ChatbotKnowledge::create([
            'title' => 'PEDOMAN PELAKSANAAN - Cuti Pegawai 2022',
            'content' => "1. CUTI BESAR\n".$isi('besar')."\n\n2. CUTI SAKIT\n".$isi('sakit')
                ."\n\n3. CUTI HAID\nCuti haid diberikan selama 2 (dua) hari.\n\n4. CUTI HAJI\n".$isi('haji')
                ."\n\n5. IZIN PEGAWAI\n".$isi('izin')."\n\n6. CUTI DI LUAR TANGGUNGAN PERUSAHAAN\n".$isi('khusus'),
        ]);

        $labels = array_column($this->chips('Berapa lama cuti haid?'), 'label');

        $this->assertNotContains('Cuti Haid', $labels);
        // Tetangga terdekat lebih dulu daripada bagian di ujung dokumen.
        $this->assertSame(['Cuti Sakit', 'Cuti Haji'], array_slice($labels, 0, 2));
    }

    public function test_tanpa_hasil_pencarian_tidak_ada_chip(): void
    {
        $this->assertSame([], app(SectionSuggester::class)->suggest('apa saja', []));
    }

    public function test_entri_nonaktif_tidak_menjadi_sumber_chip(): void
    {
        $entry = $this->jabatan();
        $passage = ['id' => "doc_{$entry->id}_c01", 'title' => $entry->title, 'text' => 'Tujuan posisi Staff Driver: Menjamin kelancaran.'];

        $entry->update(['is_active' => false]);

        $this->assertSame([], app(SectionSuggester::class)->suggest('Apa jobdesc Staff Driver?', [$passage]));
    }
}
