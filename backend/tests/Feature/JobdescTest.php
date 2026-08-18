<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Models\User;
use App\Services\ChatbotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pertanyaan tentang satu jabatan harus dijawab dari dokumen jabatan itu
 * secara UTUH.
 *
 * Pencarian potongan biasa gagal di sini dengan cara yang tidak kelihatan:
 * bagian "Wewenang" dan "Kualifikasi Umum" tidak memuat kata dari pertanyaan
 * sehingga kalah skor dan hilang, sementara potongan jabatan lain justru ikut
 * terbawa. Jawabannya tetap terlihat rapi — hanya saja tidak lengkap dan
 * sebagian miliknya orang lain.
 */
class JobdescTest extends TestCase
{
    use RefreshDatabase;

    /** Kepala halaman persis seperti berkas aslinya. */
    protected function halaman(string $jabatan, string $unit, string $isi): string
    {
        return "[Halaman 1]\nJob Description\n"
            ."Nama Jabatan : {$jabatan} No. Dok : Form/BDP/011-00\n"
            ."Unit Kerja : {$unit}\nTanggal\nRevisi\n: 01 April 2025\n\n"
            .$isi."\n\n";
    }

    /**
     * Dua jabatan berurutan. Bagian "Wewenang" sengaja tidak memuat satu pun
     * kata dari pertanyaan — persis kondisi yang membuatnya hilang dulu.
     */
    protected function seedJobdesc(): void
    {
        $auditor = $this->halaman('Auditor', 'Internal Audit',
            "Ringkasan Pekerjaan\nTujuan Posisi\nMelakukan audit internal perseroan.\n\n"
            ."Interaksi Hubungan Kerja\nEksternal:\nVendor\nInternal:\nBOD, Komisaris\n\n"
            ."Tugas dan Tanggung Jawab\n1. Program Kerja Internal\n\n"
            ."Indikator Kinerja (Hasil Akhir)\nLaporan Audit Cabang & Pusat\n\n"
            ."Wewenang\nFinansial\nMengakses catatan keuangan perseroan.\n"
            ."Non-Finansial\nMengadakan rapat berkala dengan BOD.\n\n"
            ."Kualifikasi Umum\nKompetensi dibutuhkan Level dibutuhkan\n"
            ."Attention to details (Lv.4)\n\n"
            ."Persyaratan\nMinimum\nPendidikan\nS1 Akuntansi\n"
            ."Pengalaman\nMinimal 2 tahun Internal Audit\n"
            ."Pengetahuan Khusus\nMemahami ISO 9001\n\n"
            ."Pemilik Jabatan , Atasan Langsung,\nFajar Nugraha Bayu Suryanto\n"
            ."(Auditor) (DH Internal Audit)");

        $driver = $this->halaman('Staff Driver', 'Human Capital',
            "Ringkasan Pekerjaan\nTujuan Posisi\nMengoperasikan kendaraan operasional.\n\n"
            ."Wewenang\nNon-Finansial\nMenentukan rute perjalanan tercepat.\n\n"
            ."Pemilik Jabatan , Atasan Langsung,\nSlamet Riyadi Dewi Lestari\n"
            ."(Staff Driver) (SH General Affair)");

        ChatbotKnowledge::create([
            'title' => 'JOBDESC PT BDP 2026 - BATCH 1',
            'content' => $auditor.$driver,
            'scope' => 'all',
        ]);
    }

    protected function promptFor(string $question, string $role = 'staff'): string
    {
        return app(ChatbotService::class)
            ->buildSystemPrompt(User::factory()->create(['role' => $role]), $question);
    }

    /** Potongan blok konteks saja — offset strrpos() berbasis byte. */
    protected function konteks(string $prompt): string
    {
        return substr($prompt, (int) strrpos($prompt, '<KONTEKS>'));
    }

    public function test_pertanyaan_jabatan_membawa_seluruh_bagian_jobdesc(): void
    {
        $this->seedJobdesc();

        $konteks = $this->konteks($this->promptFor('jelaskan job description lengkap jabatan Auditor'));

        foreach ([
            'Nama Jabatan : Auditor',
            'Unit Kerja : Internal Audit',
            'Ringkasan Pekerjaan',
            'Interaksi Hubungan Kerja',
            'Tugas dan Tanggung Jawab',
            'Indikator Kinerja (Hasil Akhir)',
            'Wewenang',
            'Kualifikasi Umum',
            'Pengetahuan Khusus',
            'Pemilik Jabatan',
        ] as $bagian) {
            $this->assertStringContainsString($bagian, $konteks, "bagian '{$bagian}' hilang dari konteks");
        }
    }

    public function test_jabatan_lain_tidak_ikut_terbawa(): void
    {
        // Kegagalan paling berbahaya: tugas jabatan lain tercampur ke jawaban
        // sehingga terlihat sah padahal milik orang lain.
        $this->seedJobdesc();

        $konteks = $this->konteks($this->promptFor('job description jabatan Auditor'));

        $this->assertStringNotContainsString('Staff Driver', $konteks);
        $this->assertStringNotContainsString('Mengoperasikan kendaraan operasional', $konteks);
    }

    public function test_jabatan_bernama_dua_kata_dikenali(): void
    {
        $this->seedJobdesc();

        $konteks = $this->konteks($this->promptFor('apa tugas Staff Driver?'));

        $this->assertStringContainsString('Mengoperasikan kendaraan operasional', $konteks);
        $this->assertStringNotContainsString('Melakukan audit internal perseroan', $konteks);
    }

    public function test_pertanyaan_umum_tetap_memakai_pencarian_biasa(): void
    {
        // "audit" bukan "auditor": satu kata yang mirip tidak boleh menyeret
        // seluruh dokumen jabatan.
        $this->seedJobdesc();
        ChatbotKnowledge::create([
            'title' => 'Panduan Cuti',
            'content' => 'Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja.',
            'scope' => 'all',
        ]);

        $konteks = $this->konteks($this->promptFor('berapa hak cuti tahunan?'));

        $this->assertStringContainsString('12 (dua belas) hari kerja', $konteks);
        $this->assertStringNotContainsString('Nama Jabatan : Auditor', $konteks);
    }

    public function test_kata_umum_tidak_memicu_mode_jabatan(): void
    {
        // "staff" sendirian dipakai banyak jabatan — tanpa kata keduanya,
        // pertanyaannya bukan tentang satu jabatan tertentu. Yang diuji di
        // sini MODE-nya (id blok "_jd"), bukan isi yang kebetulan terbawa:
        // pencarian potongan biasa boleh saja menemukan hal yang relevan.
        $this->seedJobdesc();

        $konteks = $this->konteks($this->promptFor('siapa saja staff di perusahaan ini?'));

        $this->assertStringNotContainsString('_jd', $konteks);
    }

    public function test_batas_peran_tetap_berlaku_pada_mode_jabatan(): void
    {
        // Mode jabatan melewati jalur pencarian biasa — pastikan ia tidak ikut
        // melewati penyaringan peran.
        ChatbotKnowledge::create([
            'title' => 'JOBDESC RAHASIA',
            'content' => $this->halaman('Chief Auditor', 'Internal Audit', 'Wewenang khusus direksi.'),
            'scope' => 'hr',
        ]);

        $staff = $this->konteks($this->promptFor('job description Chief Auditor', 'staff'));
        $this->assertStringNotContainsString('Wewenang khusus direksi', $staff);

        $hr = $this->konteks($this->promptFor('job description Chief Auditor', 'hr'));
        $this->assertStringContainsString('Wewenang khusus direksi', $hr);
    }

    public function test_blok_jabatan_yang_tidak_muat_dibuang_utuh(): void
    {
        // Judul jabatan yang sama dipakai dua unit. Kepala yang berurutan
        // dianggap halaman lanjutan, jadi keduanya dipisah jabatan lain dulu.
        // Anggaran hanya cukup untuk blok pertama: blok kedua harus hilang
        // SELURUHNYA — jabatan setengah jadi lebih berbahaya daripada absen.
        ChatbotKnowledge::create([
            'title' => 'JOBDESC PT BDP 2026 - BATCH 1',
            'content' => $this->halaman('Auditor', 'Internal Audit Pusat', "Wewenang
Finansial
Akses catatan keuangan pusat.")
                .$this->halaman('Staff Driver', 'Human Capital', 'Mengoperasikan kendaraan.')
                .$this->halaman('Auditor', 'Internal Audit Cabang',
                    "Wewenang
Finansial
Akses catatan keuangan cabang.
"
                    .str_repeat("Rincian tambahan cabang.
", 200)),
            'scope' => 'all',
        ]);

        config(['chatbot.jobdesc.char_budget' => 1000]);

        $konteks = $this->konteks($this->promptFor('job description jabatan Auditor'));

        $this->assertStringContainsString('Akses catatan keuangan pusat.', $konteks);
        // Tidak sepotong pun dari blok kedua.
        $this->assertStringNotContainsString('Akses catatan keuangan cabang.', $konteks);
        $this->assertStringNotContainsString('Rincian tambahan cabang.', $konteks);
        $this->assertSame(1, substr_count($konteks, '<DOKUMEN '));
    }

    public function test_blok_tunggal_yang_kebesaran_dipotong_bukan_dibuang(): void
    {
        // Satu-satunya blok melebihi anggaran: memotong lebih baik daripada
        // tidak menjawab sama sekali.
        ChatbotKnowledge::create([
            'title' => 'JOBDESC PT BDP 2026 - BATCH 1',
            'content' => $this->halaman('Auditor', 'Internal Audit',
                "Wewenang
Finansial
Akses catatan keuangan.
"
                .str_repeat("Rincian panjang.
", 500)),
            'scope' => 'all',
        ]);

        config(['chatbot.jobdesc.char_budget' => 2000]);

        $konteks = $this->konteks($this->promptFor('job description jabatan Auditor'));

        $this->assertStringContainsString('Nama Jabatan : Auditor', $konteks);
        $this->assertLessThan(3000, mb_strlen($konteks));
    }

    public function test_mode_jabatan_bisa_dimatikan(): void
    {
        $this->seedJobdesc();

        config(['chatbot.jobdesc.enabled' => false]);

        $konteks = $this->konteks($this->promptFor('job description lengkap jabatan Auditor'));

        // Kembali ke potongan hasil pencarian: id blok memakai awalan "_c",
        // bukan "_jd". (Isinya bisa saja mirip pada basis pengetahuan kecil —
        // yang membedakan jalurnya, bukan kebetulan isinya.)
        $this->assertStringNotContainsString('_jd', $konteks);
        $this->assertStringContainsString('_c', $konteks);
    }

    public function test_prompt_memuat_sepuluh_bagian_wajib(): void
    {
        $this->seedJobdesc();

        $prompt = $this->promptFor('job description jabatan Auditor');

        $this->assertStringContainsString('# JOB DESCRIPTION ANSWERS', $prompt);

        foreach ([
            'Nama Jabatan',
            'Unit Kerja',
            'Ringkasan Pekerjaan (Tujuan Posisi)',
            'Interaksi Hubungan Kerja',
            'Tugas & Tanggung Jawab',
            'Indikator Kinerja (Hasil Akhir)',
            'Wewenang',
            'Kualifikasi Umum',
            'Persyaratan Minimum',
            'Pemilik Jabatan',
        ] as $bagian) {
            $this->assertStringContainsString($bagian, $prompt);
        }
    }
}
