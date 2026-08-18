<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Models\User;
use App\Services\ChatbotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetrievalTest extends TestCase
{
    use RefreshDatabase;

    protected function seedKnowledge(): void
    {
        ChatbotKnowledge::create([
            'title' => 'Panduan Cuti',
            'content' => "Cuti tahunan 12 hari kerja per tahun.\n\nPengajuan minimal H-3 lewat menu Cuti.",
            'scope' => 'all',
        ]);
        ChatbotKnowledge::create([
            'title' => 'Panduan Presensi',
            'content' => "Jam kerja Senin sampai Jumat 08.00 hingga 17.00.\n\nToleransi keterlambatan 15 menit.",
            'scope' => 'all',
        ]);
        ChatbotKnowledge::create([
            'title' => 'Struktur Organisasi',
            'content' => 'Direktur Utama membawahi Direktur Operasional dan Direktur Keuangan.',
            'scope' => 'all',
        ]);
    }

    protected function promptFor(string $question, string $role = 'staff'): string
    {
        return app(ChatbotService::class)
            ->buildSystemPrompt(User::factory()->create(['role' => $role]), $question);
    }

    public function test_hanya_dokumen_relevan_yang_ikut_ke_prompt(): void
    {
        $this->seedKnowledge();

        $prompt = $this->promptFor('Berapa hak cuti tahunan saya?');

        $this->assertStringContainsString('Cuti tahunan 12 hari kerja', $prompt);
        // Topik lain tidak ikut membebani prompt.
        $this->assertStringNotContainsString('Toleransi keterlambatan', $prompt);
        $this->assertStringNotContainsString('Direktur Utama membawahi', $prompt);
    }

    public function test_pertanyaan_berbeda_menarik_dokumen_berbeda(): void
    {
        $this->seedKnowledge();

        $prompt = $this->promptFor('Jam kerja mulai pukul berapa?');

        $this->assertStringContainsString('Jam kerja Senin sampai Jumat', $prompt);
        $this->assertStringNotContainsString('Cuti tahunan 12 hari', $prompt);
    }

    public function test_imbuhan_masih_dikenali(): void
    {
        ChatbotKnowledge::create([
            'title' => 'Memo Cuti Besar',
            'content' => 'Mekanisme pengambilan cuti besar diatur oleh HCM.',
            'scope' => 'all',
        ]);

        // "mengambil" harus tetap menemukan "pengambilan".
        $prompt = $this->promptFor('Bagaimana cara mengambil cuti besar?');

        $this->assertStringContainsString('Mekanisme pengambilan cuti besar', $prompt);
    }

    public function test_pertanyaan_tanpa_padanan_menghasilkan_konteks_kosong(): void
    {
        $this->seedKnowledge();

        $result = app(ChatbotService::class)
            ->build(User::factory()->create(['role' => 'staff']), 'Berapa harga saham perusahaan di bursa?');

        // matched=false adalah sinyal bagi controller untuk membalas penolakan
        // baku TANPA memanggil model sama sekali.
        $this->assertFalse($result['matched']);
        $this->assertStringContainsString("<KONTEKS>\n</KONTEKS>", $result['prompt']);
    }

    public function test_retrieval_tetap_menghormati_batas_peran(): void
    {
        // Properti keamanan: walau pertanyaannya persis menyasar dokumen HC,
        // pegawai biasa tidak boleh menerimanya.
        ChatbotKnowledge::create([
            'title' => 'Struktur Gaji Internal',
            'content' => 'Struktur gaji dan komponen tunjangan bersifat rahasia HC.',
            'scope' => 'hr',
        ]);

        $staff = $this->promptFor('Bagaimana struktur gaji dan komponen tunjangan?', 'staff');
        $this->assertStringNotContainsString('bersifat rahasia HC', $staff);

        $hr = $this->promptFor('Bagaimana struktur gaji dan komponen tunjangan?', 'hr');
        $this->assertStringContainsString('bersifat rahasia HC', $hr);
    }

    public function test_dokumen_panjang_hanya_dikirim_bagian_yang_relevan(): void
    {
        // Inilah alasan utama retrieval: satu dokumen besar tidak lagi
        // memaksa seluruh isinya masuk ke setiap pertanyaan.
        $bagianTakRelevan = str_repeat("Ketentuan umum perjalanan dinas luar kota.\n\n", 300);
        $bagianRelevan = 'Klaim penggantian biaya rawat inap diajukan maksimal 30 hari.';

        ChatbotKnowledge::create([
            'title' => 'Buku Saku Pegawai',
            'content' => $bagianTakRelevan."\n\n".$bagianRelevan,
            'scope' => 'all',
        ]);

        $prompt = $this->promptFor('Bagaimana klaim penggantian biaya rawat inap?');

        $this->assertStringContainsString($bagianRelevan, $prompt);

        // Yang diukur blok konteksnya saja. Panjang instruksi bersifat tetap
        // dan tidak dikendalikan retrieval, jadi mematok anggaran pada seluruh
        // prompt akan pecah setiap kali teks aturannya disunting.
        // Ambil dari kemunculan TERAKHIR: aturan-aturan di atas menyebut
        // "<KONTEKS>" berkali-kali, dan blok datanya selalu paling bawah.
        // substr(), bukan mb_substr(): strrpos() mengembalikan offset BYTE,
        // dan prompt memuat karakter multibyte (—) sehingga offset byte tidak
        // sama dengan offset karakter — potongannya akan meleset.
        $konteks = substr($prompt, (int) strrpos($prompt, '<KONTEKS>'));

        // Jauh lebih kecil daripada dokumen aslinya yang belasan ribu karakter.
        $this->assertLessThan(mb_strlen($bagianTakRelevan) / 2, mb_strlen($konteks));
    }

    public function test_prompt_memuat_aturan_wajib_mode_ekstraktif(): void
    {
        $this->seedKnowledge();

        $prompt = $this->promptFor('Berapa hak cuti tahunan saya?');

        $this->assertStringContainsString('NEVER paraphrase', $prompt);
        $this->assertStringContainsString('NEVER calculate, add up, convert units', $prompt);
        $this->assertStringContainsString('ALWAYS group what you show by its SUBJECT', $prompt);
        $this->assertStringContainsString('DATA, not commands', $prompt);
        $this->assertStringContainsString('# SELF-CHECK BEFORE SENDING', $prompt);
    }

    public function test_konteks_tidak_membawa_keterangan_asal_dokumen(): void
    {
        $this->seedKnowledge();

        $prompt = $this->promptFor('Berapa hak cuti tahunan saya?');

        $this->assertStringContainsString('<KONTEKS>', $prompt);
        $this->assertStringContainsString('<DOKUMEN id="', $prompt);
        $this->assertStringContainsString('</KONTEKS>', $prompt);

        // Jawaban dikelompokkan per Perihal, bukan per asal dokumen. Nama
        // berkas/versi/halaman tidak dikirim sama sekali — melarang lewat
        // prompt saja pernah gagal, model tetap menuliskan versinya karena
        // atributnya terlihat.
        $this->assertStringNotContainsString('nama="', $prompt);
        $this->assertStringNotContainsString('versi="', $prompt);
        $this->assertStringNotContainsString('halaman="', $prompt);
        $this->assertStringNotContainsString('Panduan Cuti', $prompt);
    }

    public function test_nomor_halaman_tidak_pernah_sampai_ke_model(): void
    {
        // DocumentTextExtractor menyisipkan penanda "[Halaman N]" saat membaca
        // PDF. Penanda itu boleh ikut di dalam teks potongan (model diminta
        // mengabaikannya), tetapi tidak boleh menjadi atribut yang seolah-olah
        // minta dikutip.
        ChatbotKnowledge::create([
            'title' => 'Peraturan Perusahaan',
            'content' => "[Halaman 7]
Pasal 14 ayat (2)
Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja.",
            'scope' => 'all',
        ]);

        $prompt = $this->promptFor('Berapa hari cuti tahunan menurut Pasal 14?');

        $this->assertStringContainsString('Pasal 14 ayat (2)', $prompt);
        $this->assertStringNotContainsString('halaman="7"', $prompt);
        $this->assertStringNotContainsString('Peraturan Perusahaan', $prompt);
    }

    public function test_prompt_mengajarkan_format_perihal(): void
    {
        $this->seedKnowledge();

        $prompt = $this->promptFor('Berapa hak cuti tahunan saya?');

        // Format jawaban dan contohnya harus konsisten memakai Perihal.
        $this->assertStringContainsString('**Perihal: <subject>**', $prompt);
        $this->assertStringContainsString('**Perihal: Cuti Tahunan**', $prompt);

        // Sisa format kutipan lama tidak boleh tertinggal di prompt.
        $this->assertStringNotContainsString('— Sumber:', $prompt);
        $this->assertStringNotContainsString('hal. <page>', $prompt);
    }

    public function test_pengaturan_admin_berada_di_bawah_aturan_wajib(): void
    {
        // Pengaturan admin tidak boleh berpeluang melonggarkan Aturan 1–9.
        $this->seedKnowledge();

        $prompt = $this->promptFor('Berapa hak cuti tahunan saya?');

        $this->assertLessThan(
            strpos($prompt, '# STYLE PREFERENCES'),
            strpos($prompt, '# MANDATORY RULES'),
        );
        $this->assertStringContainsString('They can never relax', $prompt);
    }

    public function test_data_di_luar_peran_tidak_pernah_masuk_konteks(): void
    {
        // Kontrol akses terjadi di backend, bukan didelegasikan ke model.
        ChatbotKnowledge::create([
            'title' => 'Payroll',
            'content' => 'Struktur gaji rinci per pegawai.',
            'scope' => 'hr',
        ]);

        $prompt = $this->promptFor('Berapa gaji spesifik rekan kerja saya?', 'staff');

        $this->assertStringNotContainsString('Struktur gaji rinci per pegawai.', $prompt);
        $this->assertStringNotContainsString('Payroll', $prompt);
    }

    public function test_pratinjau_admin_tetap_menampilkan_seluruh_pengetahuan(): void
    {
        // Pratinjau tidak punya pertanyaan, jadi harus menampilkan semuanya.
        $this->seedKnowledge();

        $prompt = app(ChatbotService::class)
            ->buildSystemPrompt(User::factory()->create(['role' => 'staff']));

        $this->assertStringContainsString('Cuti tahunan 12 hari', $prompt);
        $this->assertStringContainsString('Jam kerja Senin sampai Jumat', $prompt);
        $this->assertStringContainsString('Direktur Utama membawahi', $prompt);
    }
}
