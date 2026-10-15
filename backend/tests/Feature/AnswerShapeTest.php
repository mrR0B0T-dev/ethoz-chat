<?php

namespace Tests\Feature;

use App\Models\ChatbotKnowledge;
use App\Models\ChatbotSetting;
use App\Services\ChatbotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Bentuk jawaban yang menyesuaikan jenis pertanyaan.
 *
 * Satu pilihan panjang jawaban untuk semua pertanyaan dulu membuat jawaban
 * faktual ("kapan e-slip terbit?") bertele-tele dan jawaban dokumen memuat
 * label kosong berulang ("tidak ditemukan pada dokumen" di setiap bagian).
 *
 * Yang diuji di sini adalah instruksinya. Perilaku model sendiri hanya bisa
 * diperiksa terhadap API sungguhan — lihat IMPLEMENTATION.md §8a.
 */
class AnswerShapeTest extends TestCase
{
    use RefreshDatabase;

    protected function prompt(): string
    {
        ChatbotKnowledge::create([
            'title' => 'Panduan Cuti',
            'content' => 'Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja dalam satu tahun.',
        ]);

        return app(ChatbotService::class)->buildSystemPrompt('Berapa hak cuti tahunan?');
    }

    /** Bagian prompt di antara dua judul, untuk memeriksa susunan di dalamnya. */
    protected function section(string $prompt, string $from, string $to): string
    {
        $start = strpos($prompt, $from);
        $this->assertNotFalse($start, "Bagian '{$from}' tidak ada di prompt.");

        return substr($prompt, $start, strpos($prompt, $to, $start) - $start);
    }

    public function test_bentuk_jawaban_mengikuti_jenis_pertanyaan(): void
    {
        $shape = $this->section($this->prompt(), '# ANSWER SHAPE', '# JOB DESCRIPTION ANSWERS');

        $this->assertStringContainsString('Open with the direct answer in one or two sentences', $shape);
        $this->assertStringContainsString('Factual question (kapan, berapa, siapa', $shape);
        $this->assertStringContainsString('one to three sentences in total', $shape);
        $this->assertStringContainsString('No headings and no bullet list.', $shape);
        $this->assertStringContainsString('Procedural question', $shape);
        $this->assertStringContainsString('numbered list', $shape);
        $this->assertStringContainsString('Document-content question', $shape);
        $this->assertStringContainsString('the section that most directly answers the', $shape);
        $this->assertStringContainsString('Provisions, figures, deadlines, and sanctions are always quoted', $shape);
    }

    public function test_bagian_kosong_tidak_ditulis_dan_kekurangan_disebut_sekali(): void
    {
        $prompt = $this->prompt();

        $this->assertStringContainsString('Never write a heading or a label whose', $prompt);
        $this->assertStringContainsString('name every missing part ONCE', $prompt);
        // Instruksi lama yang justru melahirkan label "tidak ditemukan" berulang.
        $this->assertStringNotContainsString('still write its', $prompt);
        $this->assertStringNotContainsString('say underneath that it is not in the document', $prompt);
    }

    public function test_tanpa_basa_basi_dan_tanpa_tawaran_mencarikan(): void
    {
        $prompt = $this->prompt();

        $this->assertStringContainsString('No closing pleasantries, no thanks, no generic invitations', $prompt);
        $this->assertStringContainsString('Never offer to', $prompt);
        $this->assertStringContainsString('look up, show, or explain anything further', $prompt);
    }

    public function test_job_description_paling_relevan_dulu(): void
    {
        $jobdesc = $this->section($this->prompt(), '# JOB DESCRIPTION ANSWERS', '# FORMULAS');

        $this->assertLessThan(
            strpos($jobdesc, '2.  Tugas & Tanggung Jawab'),
            strpos($jobdesc, '1.  Ringkasan Pekerjaan (Tujuan Posisi)'),
        );
        $this->assertStringContainsString('do NOT write its', $jobdesc);
        $this->assertStringContainsString('NEVER fill a gap', $jobdesc);
    }

    public function test_contoh_jawaban_faktual_tanpa_judul_bagian(): void
    {
        $contoh = $this->section($this->prompt(), '## Factual question', '## Procedural question');

        $this->assertStringNotContainsString('**Perihal', $contoh);
        $this->assertStringContainsString('"Cuti tahunan diberikan sebanyak 12 (dua belas) hari kerja', $contoh);
    }

    /**
     * Batasan tugas: instruksi anti-mengarang tidak boleh berubah. Bagian itu
     * dibekukan dari versi sebelum perubahan ini (tests/Fixtures) dan harus
     * tetap muncul utuh, karakter demi karakter.
     */
    public function test_instruksi_anti_mengarang_tidak_berubah(): void
    {
        $prompt = $this->prompt();
        $refusal = (string) config('chatbot.grounded.refusal');
        $blocks = explode('=====FROZEN=====', file_get_contents(base_path('tests/Fixtures/anti-fabrication-prompt.txt')));
        array_shift($blocks);

        $this->assertCount(4, $blocks);

        foreach ($blocks as $block) {
            $expected = str_replace('{$refusal}', $refusal, trim($block, "\n"));
            $this->assertStringContainsString($expected, $prompt, 'Bagian anti-mengarang berubah: '.strtok($expected, "\n"));
        }
    }

    /** @return array<string, array{string, string}> */
    public static function panjangJawaban(): array
    {
        return [
            'singkat' => ['singkat', 'Kadar rincian: hemat'],
            'sedang' => ['sedang', 'Kadar rincian: sedang'],
            'detail' => ['detail', 'Kadar rincian: lengkap'],
        ];
    }

    #[DataProvider('panjangJawaban')]
    public function test_panjang_jawaban_admin_kini_kadar_rincian_di_dalam_bentuk(string $pilihan, string $petunjuk): void
    {
        ChatbotSetting::current()->update(['max_length' => $pilihan, 'extra' => 'Selalu sebut nomor pasal bila ada.']);

        $prompt = $this->prompt();
        $style = substr($prompt, (int) strpos($prompt, '# STYLE PREFERENCES'));

        $this->assertStringContainsString($petunjuk, $style);
        $this->assertStringContainsString('di dalam bentuk jawaban yang sesuai', $style);
        // Bentuk jawaban berada di instruksi dasar; pengaturan admin tetap
        // menyusul sesudahnya sehingga nada dan instruksi tambahan bisa
        // menimpanya, tetapi tidak pernah Aturan 1–9.
        $this->assertLessThan(strpos($prompt, '# STYLE PREFERENCES'), strpos($prompt, '# ANSWER SHAPE'));
        $this->assertStringContainsString('- Selalu sebut nomor pasal bila ada.', $style);
        $this->assertStringContainsString('They can never relax Rules 1–9', $style);
    }
}
