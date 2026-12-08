<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Services\ChatbotService;
use App\Services\PayrollSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Simulasi perhitungan hak pegawai.
 *
 * Angkanya dihitung PHP, bukan model — jadi yang diuji di sini aritmatikanya,
 * bukan kepatuhan model. Gaji uji sengaja 8.650.000 karena habis dibagi 173,
 * sehingga upah sejamnya bulat Rp 50.000 dan kekeliruan sekecil apa pun
 * langsung terlihat.
 */
class SimulasiTest extends TestCase
{
    use RefreshDatabase;

    protected function sim(): PayrollSimulator
    {
        return app(PayrollSimulator::class);
    }

    public function test_lembur_hari_kerja_dihitung_tepat(): void
    {
        // 8.650.000 / 173 = 50.000 sejam.
        // Jam ke-1  : 1,5 x 50.000            =  75.000
        // Jam ke-2-3: 2 jam x 2 x 50.000      = 200.000
        $hasil = $this->sim()->simulate('tolong hitung lembur 3 jam dengan gaji 8.650.000');

        $this->assertNotNull($hasil);
        $this->assertSame([], $hasil['kurang']);
        $this->assertSame(275_000, $hasil['total']);
    }

    public function test_lembur_hari_libur_memakai_pengali_dua(): void
    {
        // 8 jam x 2 x 50.000 = 800.000
        $hasil = $this->sim()->simulate('simulasi lembur 8 jam hari minggu, gaji 8.650.000');

        $this->assertSame(800_000, $hasil['total']);
        $this->assertStringContainsString('Sabtu/Minggu/Hari Raya', $hasil['judul']);
    }

    public function test_batas_jam_lembur_dokumen_diterapkan(): void
    {
        // Dokumen membatasi 3 jam sehari pada hari kerja; sisanya tidak dihitung
        // dan pembatasannya dinyatakan, bukan didiamkan.
        $hasil = $this->sim()->simulate('hitung lembur 6 jam hari kerja gaji 8.650.000');

        $this->assertSame(275_000, $hasil['total']);
        $this->assertNotEmpty(array_filter(
            $hasil['catatan'],
            fn (string $c) => str_contains($c, 'paling banyak 3'),
        ));
    }

    public function test_gaji_boleh_ditulis_sebagai_juta(): void
    {
        $hasil = $this->sim()->simulate('hitung lembur 1 jam, gaji 8,65 juta');

        $this->assertSame(75_000, $hasil['total']);
    }

    public function test_masukan_yang_kurang_ditanyakan_bukan_ditebak(): void
    {
        // Menebak gaji seseorang jauh lebih berbahaya daripada bertanya sekali.
        $hasil = $this->sim()->simulate('tolong simulasikan upah lembur saya 3 jam');

        $this->assertNotNull($hasil);
        $this->assertNull($hasil['total']);
        $this->assertContains('gaji sebulan', $hasil['kurang']);
    }

    public function test_pertanyaan_biasa_tidak_memicu_simulasi(): void
    {
        // "Apa itu lembur" harus dijawab dengan kutipan aturan, bukan angka.
        $this->assertNull($this->sim()->simulate('apa itu lembur menurut perusahaan?'));
        $this->assertNull($this->sim()->simulate('hitung sisa cuti tahunan saya'));
    }

    public function test_angka_jam_tidak_salah_terbaca_sebagai_gaji(): void
    {
        $hasil = $this->sim()->simulate('hitung lembur 3 jam');

        $this->assertContains('gaji sebulan', $hasil['kurang']);
    }

    public function test_prompt_memuat_blok_perhitungan_dan_dasarnya(): void
    {
        ChatbotKnowledge::create([
            'title' => 'PEDOMAN PELAKSANAAN',
            'content' => 'Perhitungan upah lembur biasa sejam adalah 1/173 x Gaji sebulan.',
        ]);

        $prompt = app(ChatbotService::class)->buildSystemPrompt('hitung lembur 3 jam dengan gaji 8.650.000',
        );

        $this->assertStringContainsString('<PERHITUNGAN jenis="lembur">', $prompt);
        $this->assertStringContainsString('TOTAL: Rp275.000', $prompt);
        $this->assertStringContainsString('Dasar: Perhitungan upah lembur biasa sejam', $prompt);
        $this->assertStringContainsString('</PERHITUNGAN>', $prompt);
    }

    public function test_prompt_tanpa_permintaan_hitung_tidak_memuat_blok(): void
    {
        ChatbotKnowledge::create([
            'title' => 'PEDOMAN PELAKSANAAN',
            'content' => 'Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja.',
        ]);

        $prompt = app(ChatbotService::class)->buildSystemPrompt('berapa hak cuti tahunan?',
        );

        // Bagian instruksi memang menyebut <PERHITUNGAN>; yang tidak boleh ada
        // adalah BLOK DATANYA.
        $this->assertStringNotContainsString('<PERHITUNGAN jenis=', $prompt);
        $this->assertStringNotContainsString('TOTAL: Rp', $prompt);
    }

    public function test_aturan_tiga_tetap_utuh_dan_pengecualiannya_hanya_lima_simulasi(): void
    {
        // Modul simulasi dari HC sengaja mengalahkan larangan berhitung —
        // tetapi teks Aturan 3 tetap utuh, dan pengecualiannya dibatasi pada
        // lima jenis simulasi yang disebut di modul, bukan dicabut seluruhnya.
        $prompt = app(ChatbotService::class)->buildSystemPrompt('apa itu cuti?');

        $this->assertStringContainsString('NEVER calculate, add up, convert units', $prompt);
        $this->assertStringContainsString('never extend them with arithmetic of your own', $prompt);
        $this->assertStringContainsString(
            "For the five calculations listed in <purpose> it overrides: Rule 3's ban on\ncalculating",
            $prompt,
        );
        $this->assertStringContainsString("policy text stays\nverbatim (Rules 1–2)", $prompt);
    }

    public function test_simulasi_bisa_dimatikan(): void
    {
        config(['chatbot.simulasi.enabled' => false]);

        $this->assertNull($this->sim()->simulate('hitung lembur 3 jam gaji 8.650.000'));
    }
}
