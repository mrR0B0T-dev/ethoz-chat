<?php

namespace Tests\Feature;

use App\Jobs\ExtractDocumentText;
use App\Models\ChatbotKnowledge;
use App\Models\User;
use App\Services\ChatbotService;
use App\Services\DocumentTextExtractor;
use App\Services\FormulaReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use Tests\TestCase;

/**
 * Rumus Equation Word (OMML) di dalam dokumen HC.
 *
 * Rumus potongan gaji ditulis bertingkat — pembilang di atas garis, penyebut
 * di bawahnya, seluruhnya dikurung "{ [ … ] }". Sebelum FormulaReader ada, dua
 * hal terjadi dan keduanya berakhir sama: rumusnya tidak pernah sampai ke bot.
 *
 *   - <m:oMath> sebagai anak langsung <w:p> membuat IOFactory::load() melempar,
 *     sehingga SELURUH dokumen batal terbaca — bukan rumusnya saja;
 *   - <m:oMath> di dalam <m:oMathPara> (bentuk baku rumus satu paragraf) luput
 *     dari pemeriksaan PhpWord, jadi hilang tanpa pesan apa pun.
 *
 * Berkas uji di sini dibangun memakai penulis PhpWord lalu XML-nya disisipi
 * OMML — bukan XML rakitan tangan — supaya paket .docx-nya sah persis seperti
 * keluaran Word.
 */
class FormulaExtractionTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    protected array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    protected function extractor(): DocumentTextExtractor
    {
        return app(DocumentTextExtractor::class);
    }

    // ── Berkas uji ───────────────────────────────────────────────

    /**
     * Rumus potongan gaji seperti pada PERATURAN DISIPLIN & SANKSI PEGAWAI:
     *
     *     { [ (pembilang / penyebut) x ( n – 2 ) ] } x 50%
     */
    protected function omml(string $pembilang, string $penyebut): string
    {
        return '<m:oMath>'
            .'<m:d><m:dPr><m:begChr m:val="{"/><m:endChr m:val="}"/>'
            .'<m:ctrlPr><w:rPr><w:i/></w:rPr></m:ctrlPr></m:dPr><m:e>'
            .'<m:d><m:dPr><m:begChr m:val="["/><m:endChr m:val="]"/></m:dPr><m:e>'
            .'<m:f><m:fPr><m:ctrlPr/></m:fPr>'
            .'<m:num><m:r><m:t>'.$pembilang.'</m:t></m:r></m:num>'
            .'<m:den><m:r><m:t>'.$penyebut.'</m:t></m:r></m:den>'
            .'</m:f>'
            .'<m:r><m:t xml:space="preserve"> x </m:t></m:r>'
            .'<m:d><m:e><m:r><m:t>n</m:t></m:r><m:r><m:t xml:space="preserve"> – 2</m:t></m:r></m:e></m:d>'
            .'</m:e></m:d>'
            .'</m:e></m:d>'
            .'<m:r><m:t xml:space="preserve">  x  50%</m:t></m:r>'
            .'</m:oMath>';
    }

    /** Bungkus rumus sebagai paragraf tersendiri — bentuk baku rumus terpampang. */
    protected function display(string $omml): string
    {
        return '<m:oMathPara><m:oMathParaPr><m:jc m:val="center"/></m:oMathParaPr>'
            .$omml.'</m:oMathPara>';
    }

    /**
     * Bangun .docx sah, lalu ganti tiap paragraf penanda "@@nama@@" dengan OMML.
     *
     * @param  callable(Section): void  $isi
     * @param  array<string, string>  $rumus  penanda => XML OMML
     */
    protected function docx(callable $isi, array $rumus = []): string
    {
        Settings::setOutputEscapingEnabled(true);

        $word = new PhpWord;
        $isi($word->addSection());

        $path = tempnam(sys_get_temp_dir(), 'rumus').'.docx';
        IOFactory::createWriter($word, 'Word2007')->save($path);
        $this->temp[] = $path;

        if ($rumus === []) {
            return $path;
        }

        $zip = new \ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');

        foreach ($rumus as $penanda => $omml) {
            // Ganti SATU <w:r> utuh, supaya OMML menjadi saudara <w:r> di dalam
            // <w:p> — posisi yang dipakai Word sungguhan.
            $xml = (string) preg_replace(
                '#<w:r>(?:(?!</w:r>).)*?'.preg_quote($penanda, '#').'.*?</w:r>#s',
                $omml,
                $xml,
                1,
            );
        }

        $this->assertStringNotContainsString('@@', $xml, 'Penanda rumus gagal disisipi.');

        $zip->addFromString('word/document.xml', $xml);
        $zip->close();

        return $path;
    }

    // ── Rumus terbaca utuh ───────────────────────────────────────

    public function test_rumus_pecahan_terbaca_utuh_beserta_tingkat_butirnya(): void
    {
        $path = $this->docx(function ($s) {
            $s->addListItem('Potongan Gaji jika Terlambat Datang', 0);
            $s->addListItem('Pegawai Tetap', 1);
            $s->addTable()->addRow()->addCell()->addText('@@TETAP@@');
            $s->addListItem('Pegawai Kontrak', 1);
            $s->addTable()->addRow()->addCell()->addText('@@KONTRAK@@');
            $s->addText('Keterangan: n = Jumlah keterlambatan dalam waktu 1 bulan');
        }, [
            '@@TETAP@@' => $this->display($this->omml('Tunjangan Transport', '22 - 2')),
            '@@KONTRAK@@' => $this->display($this->omml('Gaji x 25%', '22 - 2')),
        ]);

        $extractor = $this->extractor();
        $text = $extractor->extract($path, 'docx');

        // Pecahan dikurung penuh: batas operand yang dulu dinyatakan garis
        // pecahan kini dinyatakan kurung.
        $this->assertStringContainsString(
            '{[(Tunjangan Transport / (22 - 2)) x (n – 2)]} x 50%',
            $text,
        );

        // Pembilang majemuk ikut dikurung — tanpa itu, "Gaji x 25% / 22 - 2"
        // membaca penyebutnya sebagai 25%/22 saja.
        $this->assertStringContainsString(
            '{[((Gaji x 25%) / (22 - 2)) x (n – 2)]} x 50%',
            $text,
        );

        $this->assertSame(2, $extractor->formulas());

        // Tiap rumus harus tetap berada DI BAWAH kelas pegawainya. Rumus yang
        // benar di bawah judul yang salah lebih berbahaya daripada rumus hilang.
        $this->assertMatchesRegularExpression(
            '/Pegawai Tetap.*Tunjangan Transport.*Pegawai Kontrak.*Gaji x 25%/s',
            $text,
        );

        // Tanpa keterangan simbolnya, rumus tidak bisa dipakai siapa pun.
        $this->assertStringContainsString('Keterangan: n = Jumlah keterlambatan', $text);
    }

    /**
     * Satu rumus tidak boleh membatalkan dokumennya.
     *
     * Ini kegagalan yang paling mahal: admin melihat "gagal diekstrak" untuk
     * dokumen yang 99% isinya teks biasa, dan seluruh ketentuan di dalamnya
     * ikut lenyap dari basis pengetahuan.
     */
    public function test_satu_rumus_tidak_membatalkan_seluruh_dokumen(): void
    {
        $path = $this->docx(function ($s) {
            $s->addText('PERATURAN DISIPLIN & SANKSI PEGAWAI');
            $s->addListItem('Pegawai Tetap', 0);
            $s->addText('@@EQ@@');
            $s->addText('Keterangan: n = Jumlah keterlambatan dalam waktu 1 bulan');
        }, ['@@EQ@@' => $this->omml('Tunjangan Transport', '22 - 2')]);

        // Pembaca PhpWord apa adanya memang menyerah pada berkas ini.
        try {
            IOFactory::load($path);
            $this->fail('PhpWord tak lagi gagal — tambalan ini boleh disederhanakan.');
        } catch (\Throwable) {
            // Diharapkan: inilah alasan rumus diterjemahkan lebih dulu.
        }

        $text = $this->extractor()->extract($path, 'docx');

        $this->assertStringContainsString('PERATURAN DISIPLIN & SANKSI PEGAWAI', $text);
        $this->assertStringContainsString('1. Pegawai Tetap', $text);
        $this->assertStringContainsString('{[(Tunjangan Transport / (22 - 2)) x (n – 2)]} x 50%', $text);
        $this->assertStringContainsString('Keterangan: n = Jumlah keterlambatan', $text);
    }

    /**
     * Bentuk <m:oMathPara> justru TIDAK menggagalkan PhpWord — ia luput dari
     * pemeriksaannya, lalu hilang tanpa suara. Dokumen tampak berhasil dan
     * rumusnya sekadar tidak ada.
     */
    public function test_rumus_dalam_omath_para_tidak_hilang_diam_diam(): void
    {
        $path = $this->docx(
            fn ($s) => $s->addText('@@EQ@@'),
            ['@@EQ@@' => $this->display($this->omml('Tunjangan Transport', '22'))],
        );

        // Terbukti: PhpWord membacanya tanpa galat, tetapi tanpa rumus juga.
        $lolos = IOFactory::load($path);
        $terbaca = '';
        foreach ($lolos->getSections() as $section) {
            foreach ($section->getElements() as $el) {
                $terbaca .= method_exists($el, 'getText') && is_string($el->getText())
                    ? $el->getText()
                    : '';
            }
        }
        $this->assertStringNotContainsString('Tunjangan Transport', $terbaca);

        $extractor = $this->extractor();

        $this->assertStringContainsString(
            '{[(Tunjangan Transport / 22) x (n – 2)]} x 50%',
            $extractor->extract($path, 'docx'),
        );
        $this->assertSame(1, $extractor->formulas());
    }

    /** Dokumen ber-XML tidak sah tetap lewat jalur cadangan — rumus ikut. */
    public function test_rumus_terbaca_lewat_jalur_cadangan_xml_mentah(): void
    {
        $xml = '<?xml version="1.0"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            .' xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"><w:body>'
            .'<w:p><w:r><w:t>Pegawai Kontrak</w:t></w:r></w:p>'
            .'<w:p>'.$this->display($this->omml('Gaji x 25%', '22 - 2')).'</w:p>'
            .'</w:body></w:document>';

        // Tanpa [Content_Types].xml pembacaan terstruktur pasti gagal — persis
        // seperti sebagian dokumen HC di lapangan.
        $path = tempnam(sys_get_temp_dir(), 'mentah').'.docx';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();
        $this->temp[] = $path;

        $text = $this->extractor()->extract($path, 'docx');

        $this->assertStringContainsString('Pegawai Kontrak', $text);
        $this->assertStringContainsString('{[((Gaji x 25%) / (22 - 2)) x (n – 2)]} x 50%', $text);

        // Tidak boleh ada sisa penanda XML yang bocor ke naskah.
        $this->assertStringNotContainsString('m:oMath', $text);
        $this->assertStringNotContainsString('m:t', $text);
    }

    // ── Kotak pembingkai vs tabel sungguhan ──────────────────────

    public function test_kotak_bersel_tunggal_tidak_ditulis_sebagai_tabel(): void
    {
        $path = $this->docx(
            fn ($s) => $s->addTable()->addRow()->addCell()->addText('@@EQ@@'),
            ['@@EQ@@' => $this->display($this->omml('Tunjangan Transport', '22'))],
        );

        $text = $this->extractor()->extract($path, 'docx');

        // Kotak pembingkai Word bukan tabel: menuliskannya "| … |" menambah
        // kolom yang tidak ada dan memecah rumus saat dikutip.
        $this->assertStringNotContainsString('[Tabel]', $text);
        $this->assertStringNotContainsString('|', $text);
        $this->assertStringContainsString('{[(Tunjangan Transport / 22) x (n – 2)]} x 50%', $text);
    }

    public function test_tabel_sungguhan_tetap_ditulis_sebagai_tabel(): void
    {
        $path = $this->docx(function ($s) {
            $t = $s->addTable();
            $r1 = $t->addRow();
            $r1->addCell()->addText('Golongan');
            $r1->addCell()->addText('Tarif');
            $r2 = $t->addRow();
            $r2->addCell()->addText('I');
            $r2->addCell()->addText('25%');
        });

        $text = $this->extractor()->extract($path, 'docx');

        $this->assertStringContainsString('[Tabel]', $text);
        $this->assertStringContainsString('| Golongan | Tarif |', $text);
        $this->assertStringContainsString('| I | 25% |', $text);
    }

    // ── Laporan ke konsol admin ──────────────────────────────────

    public function test_jumlah_rumus_dilaporkan_ke_konsol_admin(): void
    {
        Storage::fake('local');

        $path = $this->docx(function ($s) {
            $s->addText('@@A@@');
            $s->addText('@@B@@');
        }, [
            '@@A@@' => $this->display($this->omml('Tunjangan Transport', '22 - 2')),
            '@@B@@' => $this->display($this->omml('Gaji x 25%', '22 - 2')),
        ]);

        Storage::disk('local')->put('chatbot-documents/aturan.docx', file_get_contents($path));

        $entry = ChatbotKnowledge::create([
            'title' => 'Peraturan Disiplin',
            'content' => '',
            'scope' => 'all',
            'source' => 'document',
            'file_name' => 'aturan.docx',
            'char_count' => 0,
            'is_active' => true,
            'status' => ChatbotKnowledge::STATUS_QUEUED,
        ]);

        (new ExtractDocumentText(
            $entry->id, 'local', 'chatbot-documents/aturan.docx', 'docx', 'aturan.docx',
        ))->handle($this->extractor());

        $entry->refresh();

        $this->assertSame(ChatbotKnowledge::STATUS_DONE, $entry->status);
        $this->assertStringContainsString('2 rumus', (string) $entry->status_message);
        $this->assertStringContainsString('Tunjangan Transport / (22 - 2)', (string) $entry->content);
    }

    /**
     * PDF dan hasil pindai tidak menyimpan struktur rumus: garis pecahannya
     * GAMBAR, bukan karakter. Yang benar di situ bukan menebak hubungan
     * pembilang–penyebut, melainkan mengatakannya terus terang.
     */
    public function test_pecahan_yang_runtuh_di_berkas_datar_diperingatkan(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pindai').'.txt';
        file_put_contents($path, implode(PHP_EOL, [
            'Potongan Gaji Pegawai Tetap',
            'Tunjangan Transport',
            '22 - 2',
            'x ( n – 2 )',
            'x 50%',
        ]));
        $this->temp[] = $path;

        $extractor = $this->extractor();
        $extractor->extract($path, 'txt');

        $this->assertStringContainsString('rumus bergaris pecahan', (string) $extractor->notice());
        $this->assertStringContainsString('.docx', (string) $extractor->notice());
    }

    public function test_dokumen_biasa_tidak_ikut_diperingatkan(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'biasa').'.txt';
        file_put_contents($path, implode(PHP_EOL, [
            'Cuti tahunan diberikan sebanyak 12 hari kerja.',
            'Pengajuan paling lambat 3 hari kerja sebelumnya.',
            'Masa kerja minimal 12 bulan.',
        ]));
        $this->temp[] = $path;

        $extractor = $this->extractor();
        $extractor->extract($path, 'txt');

        $this->assertNull($extractor->notice());
    }

    // ── FormulaReader sendiri ────────────────────────────────────

    public function test_pecahan_sederhana_dan_pembilang_majemuk(): void
    {
        $reader = new FormulaReader;

        $frac = fn (string $n, string $d) => '<m:oMath><m:f>'
            .'<m:num><m:r><m:t>'.$n.'</m:t></m:r></m:num>'
            .'<m:den><m:r><m:t>'.$d.'</m:t></m:r></m:den></m:f></m:oMath>';

        // Operand tanpa operator tidak perlu kurung tambahan.
        $this->assertSame('(Tunjangan Transport / 22)', $reader->linearize($frac('Tunjangan Transport', '22')));
        $this->assertSame('(1 / 173)', $reader->linearize($frac('1', '173')));

        // Operand ber-operator wajib dikurung.
        $this->assertSame('((Gaji x 25%) / (22 - 2))', $reader->linearize($frac('Gaji x 25%', '22 - 2')));

        // Tanda hubung rapat bukan operator: "Non-Staff" tidak dipecah.
        $this->assertSame('(Non-Staff / 22)', $reader->linearize($frac('Non-Staff', '22')));
    }

    public function test_konstruksi_asing_luruh_menjadi_naskah_bukan_hilang(): void
    {
        $reader = new FormulaReader;

        // m:borderBox tidak punya padanan satu baris; isinya tetap harus terbaca.
        $omml = '<m:oMath><m:borderBox><m:e><m:r><m:t>Gaji Pokok</m:t></m:r></m:e></m:borderBox>'
            .'<m:r><m:t xml:space="preserve"> + </m:t></m:r>'
            .'<m:sSup><m:e><m:r><m:t>y</m:t></m:r></m:e><m:sup><m:r><m:t>2</m:t></m:r></m:sup></m:sSup>'
            .'</m:oMath>';

        $this->assertSame('Gaji Pokok + y^(2)', $reader->linearize($omml));
    }

    public function test_xml_rumus_yang_rusak_masih_menyisakan_naskahnya(): void
    {
        $reader = new FormulaReader;

        // "&" tanpa escape — XML tidak sah, tetapi naskahnya masih berguna.
        $this->assertSame(
            'Gaji & Tunjangan',
            $reader->linearize('<m:oMath><m:r><m:t>Gaji & Tunjangan</m:t></m:r></m:oMath>'),
        );
    }

    public function test_pemisah_kurung_tidak_memakai_pipa(): void
    {
        $reader = new FormulaReader;

        // "|" adalah pemisah sel tabel pada teks hasil ekstraksi. Bila rumus
        // memakainya sebagai pemisah bawaan, satu rumus di dalam sel akan
        // memecah barisnya menjadi kolom-kolom palsu.
        $omml = '<m:oMath><m:d>'
            .'<m:e><m:r><m:t>a</m:t></m:r></m:e>'
            .'<m:e><m:r><m:t>b</m:t></m:r></m:e>'
            .'</m:d></m:oMath>';

        $hasil = $reader->linearize($omml);

        $this->assertSame('(a, b)', $hasil);
        $this->assertStringNotContainsString('|', $hasil);
    }

    public function test_rumus_tanpa_isi_tidak_dihitung(): void
    {
        $reader = new FormulaReader;

        $reader->rewrite('<w:p><m:oMath><m:r><m:t></m:t></m:r></m:oMath></w:p>');

        $this->assertSame(0, $reader->count());
    }

    // ── Dari dokumen sampai jawaban ──────────────────────────────

    /**
     * Rumus yang terbaca tidak ada gunanya bila pencarian tidak pernah
     * menemukannya. Pertanyaan pegawai memakai kata "terlambat"; dokumennya
     * menulis "keterlambatan".
     */
    public function test_rumus_ikut_ke_prompt_saat_pegawai_bertanya_soal_keterlambatan(): void
    {
        $path = $this->docx(function ($s) {
            $s->addListItem('Pegawai Tetap', 0);
            $s->addTable()->addRow()->addCell()->addText('@@TETAP@@');
            $s->addListItem('Pegawai Kontrak', 0);
            $s->addTable()->addRow()->addCell()->addText('@@KONTRAK@@');
            $s->addText('Keterangan: n = Jumlah keterlambatan dalam waktu 1 bulan');
        }, [
            '@@TETAP@@' => $this->display($this->omml('Tunjangan Transport', '22 - 2')),
            '@@KONTRAK@@' => $this->display($this->omml('Gaji x 25%', '22 - 2')),
        ]);

        ChatbotKnowledge::create([
            'title' => 'Potongan Gaji Keterlambatan',
            'content' => $this->extractor()->extract($path, 'docx'),
            'scope' => 'all',
        ]);

        $prompt = app(ChatbotService::class)->buildSystemPrompt(
            User::factory()->create(['role' => 'staff']),
            'Berapa potongan gaji kalau saya terlambat masuk?',
        );

        // Kedua kelas pegawai ikut: menampilkan satu saja membuat separuh
        // pembaca menerima rumus yang bukan miliknya.
        $this->assertStringContainsString('{[(Tunjangan Transport / (22 - 2)) x (n – 2)]} x 50%', $prompt);
        $this->assertStringContainsString('{[((Gaji x 25%) / (22 - 2)) x (n – 2)]} x 50%', $prompt);

        // Keterangan simbol harus ikut, kalau tidak "n" tinggal ditebak.
        $this->assertStringContainsString('Keterangan: n = Jumlah keterlambatan', $prompt);

        // Rumus dan kelas pegawainya tidak boleh terpisah potongan.
        $this->assertMatchesRegularExpression(
            '/Pegawai Tetap.*Tunjangan Transport.*Pegawai Kontrak.*Gaji x 25%/s',
            $prompt,
        );
    }

    public function test_prompt_mengajarkan_cara_menampilkan_rumus(): void
    {
        $prompt = app(ChatbotService::class)->buildSystemPrompt(
            User::factory()->create(['role' => 'staff']),
        );

        $this->assertStringContainsString('# FORMULAS', $prompt);

        // Larangan yang paling menentukan: rumus tidak boleh dihitung sendiri
        // dan tidak boleh ditulis ulang.
        $this->assertStringContainsString('Never evaluate a formula', $prompt);
        $this->assertStringContainsString('Keterangan', $prompt);
        $this->assertStringContainsString('Pegawai Kontrak', $prompt);
    }
}
