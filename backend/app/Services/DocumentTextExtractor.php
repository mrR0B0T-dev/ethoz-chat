<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use PhpOffice\PhpWord\Element\ListItem;
use PhpOffice\PhpWord\Element\ListItemRun;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use Smalot\PdfParser\Config as PdfParserConfig;
use Smalot\PdfParser\Parser as PdfParser;

/**
 * Mengubah dokumen unggahan menjadi teks datar yang siap dipakai AI.
 *
 * Menangani tiga hal yang dulu hilang:
 *  - tabel Word (dulu dilewati diam-diam karena Table memakai getRows(),
 *    bukan getElements());
 *  - paragraf dengan beberapa gaya huruf (dulu pecah menjadi satu baris per
 *    potongan, sehingga "Kepada : Seluruh Unit Kerja" tercerai-berai);
 *  - teks yang berada di dalam gambar / PDF hasil pindai (lewat OCR).
 */
class DocumentTextExtractor
{
    /** Alasan sebagian isi tidak terbaca — dibaca controller untuk pesan ke admin. */
    protected ?string $notice = null;

    /** Apakah sebagian teks berasal dari OCR — ikut dilaporkan ke admin. */
    protected bool $usedOcr = false;

    /** Berapa rumus Equation Word yang berhasil dibaca — dilaporkan ke admin. */
    protected int $formulas = 0;

    public function __construct(protected OcrService $ocr, protected FormulaReader $formulaReader) {}

    /** Format yang bisa diproses, dipakai juga untuk aturan validasi unggahan. */
    public static function supportedExtensions(): array
    {
        return ['pdf', 'docx', 'txt', 'md', 'csv', 'png', 'jpg', 'jpeg', 'webp', 'bmp', 'tif', 'tiff'];
    }

    public function notice(): ?string
    {
        return $this->notice;
    }

    public function usedOcr(): bool
    {
        return $this->usedOcr;
    }

    public function formulas(): int
    {
        return $this->formulas;
    }

    public function extract(string $path, string $ext): string
    {
        $this->notice = null;
        $this->usedOcr = false;
        $this->formulas = 0;

        $text = match (strtolower($ext)) {
            'pdf' => $this->pdf($path),
            'docx' => $this->docx($path),
            'txt', 'md', 'csv' => $this->plain($path),
            'png', 'jpg', 'jpeg', 'webp', 'bmp', 'tif', 'tiff' => $this->picture($path),
            default => '',
        };

        $text = $this->tidy($text);

        $this->warnAboutFlattenedFractions($text);

        return $text;
    }

    /**
     * Peringatkan admin bila ada pecahan yang tampaknya runtuh menjadi
     * baris-baris terpisah.
     *
     * Rumus pada PDF dan hasil pindai tidak punya struktur yang bisa dibaca:
     * yang tersisa hanya posisi di halaman, dan garis pecahannya adalah GAMBAR,
     * bukan karakter — jadi pembilang dan penyebutnya sampai ke sini sebagai
     * dua baris yang berdiri sendiri, tanpa apa pun yang menyatakan hubungannya.
     *
     * Menebak hubungan itu memang mungkin. Tidak dilakukan dengan sengaja:
     * tebakan yang meleset menghasilkan rumus potongan gaji yang TAMPAK sah,
     * dan pegawai memakainya untuk memperkirakan gajinya. Yang ditegakkan di
     * sini adalah kegagalan yang kelihatan — admin diberi tahu bagian mana yang
     * perlu diperiksa, beserta cara memperbaikinya.
     */
    protected function warnAboutFlattenedFractions(string $text): void
    {
        // Dokumen yang rumusnya sudah terbaca utuh tidak perlu diperingatkan.
        if ($this->formulas > 0 || $text === '') {
            return;
        }

        $lines = explode(PHP_EOL, $text);
        $count = count($lines);

        for ($i = 1; $i < $count - 1; $i++) {
            $penyebut = trim($lines[$i]);

            // Baris yang ISINYA HANYA bilangan atau pengurangan bilangan —
            // bentuk khas penyebut yang kehilangan garis pecahannya ("22",
            // "22 - 2", "173"). Di dalam kalimat, angka tidak pernah berdiri
            // sendirian seperti ini.
            if (preg_match('/^\d{1,4}(?:\s*[-−–]\s*\d{1,4})?$/u', $penyebut) !== 1) {
                continue;
            }

            $atas = trim($lines[$i - 1]);
            $bawah = trim($lines[$i + 1]);

            // Pembilangnya harus berupa naskah (bukan baris tabel, bukan angka
            // lain), dan di sekitarnya harus ada tanda kali atau persen —
            // tanpa itu, dua baris berurutan ini kemungkinan besar memang
            // daftar biasa.
            if (preg_match('/\p{L}{3,}/u', $atas) !== 1 || str_contains($atas, '|')) {
                continue;
            }

            if (preg_match('/[x×%]/iu', $atas.' '.$bawah) !== 1) {
                continue;
            }

            $this->notice = trim(($this->notice ? $this->notice.' ' : '')
                .'Dokumen ini tampaknya memuat rumus bergaris pecahan. Pada berkas PDF dan hasil '
                .'pindai, garis pecahan berupa gambar sehingga pembilang dan penyebutnya terbaca '
                .'sebagai baris terpisah — rumusnya TIDAK dapat dipastikan dan jangan dipakai apa '
                .'adanya. Perbaiki barisnya di kotak isi di bawah (tulis satu baris, mis. '
                .'"(Tunjangan Transport / (22 - 2)) x (n - 2) x 50%"), atau unggah versi .docx '
                .'yang rumusnya dibuat dengan Equation Word supaya terbaca utuh.');

            Log::info('Ekstraksi: pecahan terdeteksi runtuh menjadi baris terpisah.', [
                'pembilang' => mb_substr($atas, 0, 60),
                'penyebut' => $penyebut,
            ]);

            return;
        }
    }

    // ── PDF ──────────────────────────────────────────────────────

    /**
     * Setelan pembaca PDF yang menjaga pemakaian memori.
     *
     * Dua bawaan pustaka membuat PDF hasil pindai mematikan pekerja antrean
     * dengan "Allowed memory size exhausted" — dan itu galat fatal, jadi
     * tidak bisa ditangkap try/catch mana pun:
     *
     *  - retainImageContent = true: seluruh isi gambar ditahan di memori.
     *    Untuk mengambil TEKS, isi gambar tidak pernah dipakai (halaman hasil
     *    pindai ditangani OCR lewat perasteran tersendiri), jadi dimatikan.
     *  - decodeMemoryLimit = 0: satu aliran terkompresi boleh mengembang tanpa
     *    batas. Dibatasi agar satu objek rusak/raksasa tidak menghabiskan
     *    seluruh memori proses.
     */
    protected function pdfConfig(): PdfParserConfig
    {
        $config = new PdfParserConfig;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit((int) config('chatbot.pdf.decode_memory_limit'));

        return $config;
    }

    protected function pdf(string $path): string
    {
        $pages = [];
        $pageCount = 0;

        try {
            $pdf = (new PdfParser([], $this->pdfConfig()))->parseFile($path);
            foreach ($pdf->getPages() as $i => $page) {
                $pageCount++;
                $text = $this->tidy((string) $page->getText());
                if ($text !== '') {
                    $pages[] = '[Halaman '.($i + 1).']'.PHP_EOL.$text;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Ekstraksi: PDF gagal dibaca sebagai teks.', ['error' => $e->getMessage()]);
        }

        $text = implode(PHP_EOL.PHP_EOL, $pages);

        // Sedikit/tanpa teks => besar kemungkinan hasil pindai. Coba OCR.
        //
        // Urutannya sengaja begini: lapisan teks asli selalu lebih cepat dan
        // lebih akurat daripada OCR, jadi ia tidak pernah diganti selama ada.
        // OCR hanya menambal halaman yang memang tidak punya teks.
        if ($this->looksScanned($text, $pageCount)) {
            $ocr = $this->ocr->scannedPdf($path);

            if ($ocr !== '') {
                $this->usedOcr = true;

                // Gabungkan: sebagian PDF punya teks pada sebagian halaman saja.
                return trim($text) === '' ? $ocr : $text.PHP_EOL.PHP_EOL.$ocr;
            }

            if (trim($text) === '') {
                $this->notice = $this->ocr->unavailableReason()
                    ?? 'PDF ini tidak memuat lapisan teks dan OCR tidak menghasilkan apa pun.';
            }
        }

        return $text;
    }

    protected function looksScanned(string $text, int $pageCount): bool
    {
        if ($pageCount === 0) {
            return true;
        }

        $perPage = mb_strlen($text) / $pageCount;

        return $perPage < (int) config('chatbot.ocr.min_chars_per_page');
    }

    // ── Word (DOCX) ──────────────────────────────────────────────

    protected function docx(string $path): string
    {
        $prepared = $this->withLinearFormulas($path);

        try {
            return $this->readDocx($prepared);
        } finally {
            if ($prepared !== $path) {
                @unlink($prepared);
            }
        }
    }

    /**
     * Terjemahkan rumus Equation Word menjadi teks SEBELUM dokumen dibaca.
     *
     * Bukan sekadar melengkapi hasil: tanpa langkah ini satu rumus bisa
     * menggagalkan seluruh dokumen. Pembaca terstruktur PhpWord melempar
     * NotImplementedException begitu menemui kurung "{ }" di dalam persamaan,
     * dan lemparan itu terjadi di dalam IOFactory::load() — yang batal bukan
     * rumusnya saja, melainkan tabel, daftar, dan kop halaman sekaligus.
     *
     * Setelah ditulis balik sebagai <w:t> biasa, tidak ada lagi yang asing:
     * pembaca terstruktur berjalan normal DAN jalur cadangan (yang hanya
     * memungut <w:t>) ikut kebagian rumusnya.
     *
     * @return string Lintasan salinan yang sudah disiapkan, atau $path apa
     *                adanya bila dokumen ini memang tidak memuat rumus.
     */
    protected function withLinearFormulas(string $path): string
    {
        if (! class_exists(\ZipArchive::class)) {
            return $path;
        }

        $parts = $this->formulaParts($path);

        if ($parts === []) {
            return $path;
        }

        // tempnam() memesan namanya TANPA akhiran; akhiran .docx ditambahkan
        // karena ZipArchive dan PhpWord sama-sama melihat ekstensi. Berkas
        // pesanan aslinya dibuang supaya tidak menumpuk kosong di folder temp.
        $reserved = tempnam(sys_get_temp_dir(), 'ethoz-rumus');
        $copy = $reserved.'.docx';

        if (! @copy($path, $copy)) {
            @unlink($reserved);
            @unlink($copy);

            return $path;
        }

        @unlink($reserved);

        $zip = new \ZipArchive;

        if ($zip->open($copy) !== true) {
            @unlink($copy);

            return $path;
        }

        $total = 0;

        try {
            foreach ($parts as $name => $xml) {
                $zip->addFromString($name, $this->formulaReader->rewrite($xml));
                $total += $this->formulaReader->count();
            }
        } finally {
            $zip->close();
        }

        $this->formulas = $total;

        Log::info('Ekstraksi: rumus Equation Word diterjemahkan menjadi teks.', [
            'file' => basename($path),
            'rumus' => $total,
        ]);

        return $copy;
    }

    /**
     * Bagian arsip yang benar-benar memuat <m:oMath>, beserta isinya.
     *
     * Dibaca sekali di sini supaya dokumen tanpa rumus — mayoritasnya — tidak
     * ikut membayar biaya penyalinan arsip sama sekali.
     *
     * @return array<string, string>
     */
    protected function formulaParts(string $path): array
    {
        $zip = new \ZipArchive;

        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return [];
        }

        $parts = [];

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);

                if (! is_string($name) || ! preg_match(FormulaReader::PARTS, $name)) {
                    continue;
                }

                $xml = (string) $zip->getFromName($name);

                if ($this->formulaReader->has($xml)) {
                    $parts[$name] = $xml;
                }
            }
        } finally {
            $zip->close();
        }

        return $parts;
    }

    protected function readDocx(string $path): string
    {
        $lines = [];

        try {
            $doc = IOFactory::load($path);

            foreach ($doc->getSections() as $section) {
                // Kop & kaki halaman kerap memuat nomor dokumen dan unit kerja.
                foreach ($section->getHeaders() as $header) {
                    $this->render($header->getElements(), $lines);
                }

                $this->render($section->getElements(), $lines);

                foreach ($section->getFooters() as $footer) {
                    $this->render($footer->getElements(), $lines);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Ekstraksi: DOCX gagal dibaca.', ['error' => $e->getMessage()]);
        }

        $text = implode(PHP_EOL, $lines);

        // Sebagian DOCX di lapangan ber-XML tidak sah (mis. "&" tanpa escape)
        // sehingga pembacaan terstruktur gagal total. Daripada mengembalikan
        // kosong, ambil teksnya langsung dari XML di dalam arsip.
        if (trim($text) === '') {
            $text = $this->docxRaw($path);
        }

        // Gambar yang disisipkan di dalam dokumen (mis. bagan, tabel hasil pindai).
        $fromImages = $this->docxImages($path);
        if ($fromImages !== '') {
            $this->usedOcr = true;
            $text = trim($text) === '' ? $fromImages : $text.PHP_EOL.PHP_EOL.$fromImages;
        }

        return $text;
    }

    /**
     * Ubah pohon elemen PhpWord menjadi baris teks.
     *
     * @param  iterable<object>  $elements
     * @param  list<string>  $lines
     */
    /** Lebar satu tingkat menjorok. */
    private const INDENT = 3;

    /**
     * Kedalaman butir daftar yang baru saja dilewati, atau null bila elemen
     * terakhir bukan butir daftar. Dipakai agar tabel HANYA ikut menjorok
     * ketika ia memang milik sebuah butir — tabel kop memo yang berdiri
     * sendiri harus tetap rata kiri.
     */
    protected ?int $listDepth = null;

    /** Penghitung butir per kedalaman, untuk menyusun ulang nomornya. */
    protected array $counters = [];

    protected function indent(int $depth): string
    {
        return str_repeat(' ', $depth * self::INDENT);
    }

    /**
     * Susun penanda butir menurut kedalamannya.
     *
     * Word TIDAK menyimpan nomor butir sebagai teks — nomornya dihasilkan saat
     * dokumen ditampilkan, dari numbering.xml. Pembaca PhpWord mengembalikan
     * kedalamannya dengan benar (getDepth), tetapi jenis daftarnya kosong
     * (getListType tidak terisi), sehingga TIDAK ada cara mengetahui apakah
     * tingkat tertentu aslinya "II.", "a.", "1." atau bullet.
     *
     * Karena itu penanda disusun ulang menurut tingkat, dengan bentuk yang
     * berbeda di tiap tingkat supaya sub-butir tidak mungkin terbaca sebagai
     * butir induk:
     *
     *     1.  → tingkat 1
     *        a.  → tingkat 2
     *           1)  → tingkat 3
     *              -   → tingkat 4 dan seterusnya
     *
     * Konsekuensinya jujur disebut: penomoran aslinya (mis. "II.") tidak
     * dipertahankan, hanya urutan dan hierarkinya. Yang dicegah di sini adalah
     * kesalahan yang jauh lebih berbahaya — seluruh tingkat runtuh menjadi "-"
     * sehingga ketentuan anak terbaca sebagai ketentuan yang berdiri sendiri.
     */
    protected function marker(int $depth): string
    {
        // Kembali ke tingkat yang lebih dangkal: penghitung yang lebih dalam
        // dimulai lagi dari satu.
        foreach (array_keys($this->counters) as $d) {
            if ($d > $depth) {
                unset($this->counters[$d]);
            }
        }

        $n = ($this->counters[$depth] ?? 0) + 1;
        $this->counters[$depth] = $n;

        return match ($depth % 4) {
            0 => $n.'.',
            1 => chr(ord('a') + ($n - 1) % 26).'.',
            2 => $n.')',
            default => '-',
        };
    }

    protected function render(iterable $elements, array &$lines): void
    {
        foreach ($elements as $el) {
            if ($el instanceof Table) {
                $this->renderTable($el, $lines);

                continue;
            }

            if ($el instanceof ListItem || $el instanceof ListItemRun) {
                $text = $el instanceof ListItem
                    ? $this->inline([$el->getTextObject()])
                    : $this->inline($el->getElements());

                $depth = max(0, (int) $el->getDepth());
                // Tabel yang menyusul milik butir ini — ikut menjorok.
                $this->listDepth = $depth;

                if ($text !== '') {
                    $lines[] = $this->indent($depth).$this->marker($depth).' '.$text;
                }

                continue;
            }

            // Satu paragraf = satu baris, walau terdiri dari banyak potongan gaya.
            if ($el instanceof TextRun) {
                $this->listDepth = null;
                $text = $this->inline($el->getElements());
                if ($text !== '') {
                    $lines[] = $text;
                }

                continue;
            }

            if ($el instanceof Text) {
                $this->listDepth = null;
                $text = $this->stringify($el->getText());
                if ($text !== '') {
                    $lines[] = $text;
                }

                continue;
            }

            // Judul, kotak teks, catatan kaki, dsb.
            if (method_exists($el, 'getElements')) {
                $this->render($el->getElements(), $lines);

                continue;
            }

            if (method_exists($el, 'getText')) {
                $text = $this->stringify($el->getText());
                if ($text !== '') {
                    $lines[] = $text;
                }
            }
        }
    }

    /**
     * Tabel ditulis sebagai baris berpemisah "|" agar hubungan antar kolom
     * tetap terbaca oleh model.
     *
     * @param  list<string>  $lines
     */
    protected function renderTable(Table $table, array &$lines): void
    {
        // Diambil SEBELUM isi sel dirender: render() untuk tiap sel menemui
        // paragraf biasa dan mengosongkan $listDepth, sehingga membacanya
        // setelah itu selalu menghasilkan rata kiri.
        $pad = $this->listDepth === null ? '' : $this->indent($this->listDepth + 1);

        $rows = [];
        $isBox = true;

        foreach ($table->getRows() as $row) {
            $cells = [];

            foreach ($row->getCells() as $cell) {
                $cellLines = [];
                $this->render($cell->getElements(), $cellLines);
                // Isi sel bisa berupa beberapa paragraf — rapatkan jadi satu sel.
                $cells[] = trim(implode(' ', array_map('trim', $cellLines)));
            }

            $filled = array_values(array_filter($cells, fn (string $c) => $c !== ''));

            // Lewati baris yang seluruh selnya kosong.
            if ($filled === []) {
                continue;
            }

            $isBox = $isBox && count($filled) === 1;

            $rows[] = ['cells' => $cells, 'filled' => $filled];
        }

        if ($rows === []) {
            return;
        }

        // Tabel bersel tunggal bukan tabel, melainkan KOTAK — pembingkai yang
        // dipakai Word untuk mengurung sebuah rumus atau kutipan. Menuliskannya
        // sebagai "| … |" menambah kolom yang tidak ada dan membuat rumus di
        // dalamnya sulit dikutip utuh, jadi isinya ditulis sebagai baris biasa.
        if ($isBox) {
            foreach ($rows as $row) {
                $lines[] = $pad.$row['filled'][0];
            }
            $lines[] = '';

            return;
        }

        // Tabel pada dokumen memo hampir selalu MILIK butir di atasnya
        // (mis. rincian "Tahun Pertama / Kedua / Ketiga" di bawah butir cuti).
        // Tanpa menjorok, tabelnya terbaca sebagai ketentuan tersendiri.
        $lines[] = $pad.'[Tabel]';
        foreach ($rows as $row) {
            $lines[] = $pad.'| '.implode(' | ', $row['cells']).' |';
        }
        $lines[] = '';
    }

    /**
     * Gabungkan potongan sebaris menjadi satu string, tanpa baris baru.
     *
     * @param  iterable<object>  $elements
     */
    protected function inline(iterable $elements): string
    {
        $parts = [];

        foreach ($elements as $el) {
            if ($el instanceof TextRun || (! $el instanceof Text && method_exists($el, 'getElements'))) {
                $parts[] = $this->inline($el->getElements());

                continue;
            }

            if (method_exists($el, 'getText')) {
                $parts[] = $this->stringify($el->getText());
            }
        }

        // Potongan bersebelahan menyatu apa adanya; spasi ganda dirapikan nanti.
        return trim(preg_replace('/[ \t]{2,}/u', ' ', implode('', $parts)) ?? implode('', $parts));
    }

    /** getText() PhpWord bisa mengembalikan string, array, atau objek. */
    protected function stringify(mixed $value): string
    {
        if (is_string($value)) {
            // PhpWord mengembalikan teks apa adanya dari XML, sehingga "&" pada
            // dokumen asli terbaca sebagai "&amp;". Kembalikan ke bentuk semula
            // agar model tidak menerima entitas mentah.
            return html_entity_decode($value, ENT_QUOTES | ENT_XML1 | ENT_HTML5, 'UTF-8');
        }

        if (is_array($value)) {
            return implode(' ', array_map(fn ($v) => $this->stringify($v), $value));
        }

        if (is_object($value) && method_exists($value, 'getText')) {
            return $this->stringify($value->getText());
        }

        return '';
    }

    /**
     * Cadangan untuk DOCX yang XML-nya tidak sah: baca word/document.xml apa
     * adanya. Tidak serapi pembacaan terstruktur, tetapi jauh lebih baik
     * daripada dokumen gagal terbaca seluruhnya.
     */
    protected function docxRaw(string $path): string
    {
        if (! class_exists(\ZipArchive::class)) {
            return '';
        }

        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return '';
        }

        $parts = [];

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (! is_string($name) || ! preg_match('#^word/(document|header\d*|footer\d*)\.xml$#', $name)) {
                    continue;
                }

                $xml = (string) $zip->getFromName($name);
                if ($xml === '') {
                    continue;
                }

                $text = $this->textOfDocumentXml($xml);

                if (trim($text) !== '') {
                    $parts[] = $text;
                }
            }
        } finally {
            $zip->close();
        }

        if ($parts !== []) {
            Log::info('Ekstraksi: DOCX dibaca lewat jalur cadangan (XML mentah).', [
                'file' => basename($path),
            ]);
        }

        return implode(PHP_EOL, $parts);
    }

    /** Penanda struktur; dipilih dari rentang kendali agar tak bentrok isi. */
    private const CELL = "\x01";

    private const ROW = "\x02";

    private const PARA = "\x03";

    /**
     * Ambil teks naskah dari word/document.xml.
     *
     * Dulu isinya diambil dengan strip_tags() atas SELURUH XML. Itu tidak
     * hanya mengambil naskah: simpul teks yang bukan bagian dari isi dokumen
     * ikut terseret, dan tabel angka tercemar sampai tidak terpakai — tarif
     * potongan gaji terbaca sebagai "1714500150495Gaji x 25% 00Gaji x 25%",
     * yang tidak bisa dipakai menghitung apa pun.
     *
     * Tiga sumber cemarannya:
     *
     *   - <w:instrText> — kode field, bukan naskah. Ini asal baris daftar isi
     *     semacam "PAGEREF _Toc233290506 288".
     *   - <mc:Fallback> — salinan cadangan objek yang sama, sehingga teksnya
     *     muncul dua kali ("Gaji x 25% ... Gaji x 25%").
     *   - <w:del> — teks yang SUDAH dihapus penulisnya tetapi masih tersimpan
     *     sebagai revisi; menampilkannya sama saja mengutip aturan yang sudah
     *     dicabut.
     *
     * Sekarang yang diambil HANYA isi <w:t>, dengan batas sel/baris/paragraf
     * dipertahankan supaya tabel tetap berbentuk tabel.
     */
    protected function textOfDocumentXml(string $xml): string
    {
        foreach ([
            '#<mc:Fallback\b.*?</mc:Fallback>#s',
            '#<w:instrText\b.*?</w:instrText>#s',
            '#<w:del\b.*?</w:del>#s',
        ] as $buang) {
            $xml = preg_replace($buang, '', $xml) ?? $xml;
        }

        $xml = preg_replace('#<w:tab\b[^>]*/?>#', ' ', $xml) ?? $xml;
        $xml = preg_replace('#<w:br\b[^>]*/?>#', self::PARA, $xml) ?? $xml;

        // Setiap sel membungkus isinya dalam <w:p>. Bila akhir paragraf itu
        // dihitung sebagai akhir baris, tiap sel jatuh ke barisnya sendiri
        // dan tabel tarif kembali kehilangan bentuk — justru yang dicegah.
        $xml = preg_replace_callback(
            '#<w:tc[^>]*>.*?</w:tc>#s',
            fn (array $sel) => str_replace('</w:p>', ' ', $sel[0]),
            $xml,
        ) ?? $xml;
        $xml = str_replace(
            ['</w:tc>', '</w:tr>', '</w:p>'],
            [self::CELL, self::ROW, self::PARA],
            $xml,
        );

        $pattern = '#<w:t(?:\s[^>]*)?>(.*?)</w:t>|(['
            .self::CELL.self::ROW.self::PARA.'])#s';

        if (! preg_match_all($pattern, $xml, $matches, PREG_SET_ORDER)) {
            return '';
        }

        $buffer = '';
        foreach ($matches as $match) {
            // Grup 2 = penanda struktur, grup 1 = teks di dalam <w:t>.
            $buffer .= ($match[2] ?? '') !== '' ? $match[2] : $match[1];
        }

        $buffer = html_entity_decode($buffer, ENT_QUOTES | ENT_XML1 | ENT_HTML5, 'UTF-8');

        return $this->linesOf($buffer);
    }

    /** Susun penanda menjadi baris; baris bersel ditulis sebagai tabel pipa. */
    protected function linesOf(string $buffer): string
    {
        $lines = [];

        foreach (preg_split('#['.self::ROW.self::PARA.']#u', $buffer) ?: [] as $raw) {
            $isTable = str_contains($raw, self::CELL);

            $cells = array_map(
                fn (string $cell) => trim(preg_replace('/[ \t]+/u', ' ', $cell) ?? $cell),
                explode(self::CELL, $raw),
            );
            $cells = array_values(array_filter($cells, fn (string $cell) => $cell !== ''));

            if ($cells === []) {
                continue;
            }

            // Sel tunggal = kotak pembingkai, bukan kolom tabel (lihat
            // renderTable): rumus yang dikurung kotak ditulis sebagai baris
            // biasa supaya bisa dikutip utuh.
            $lines[] = $isTable && count($cells) > 1
                ? '| '.implode(' | ', $cells).' |'
                : implode(' ', $cells);
        }

        return implode(PHP_EOL, $lines);
    }

    /** Baca gambar yang tertanam di dalam DOCX (berkas .docx adalah arsip zip). */
    protected function docxImages(string $path): string
    {
        if (! $this->ocr->available() || ! class_exists(\ZipArchive::class)) {
            return '';
        }

        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return '';
        }

        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ethoz-docx-'.bin2hex(random_bytes(6));
        @mkdir($dir, 0700, true);

        $blocks = [];

        try {
            $found = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (! is_string($name) || ! preg_match('#^word/media/.+\.(png|jpe?g|bmp|tiff?)$#i', $name)) {
                    continue;
                }

                if (++$found > (int) config('chatbot.ocr.max_pages')) {
                    break;
                }

                $target = $dir.DIRECTORY_SEPARATOR.$found.'-'.basename($name);
                $stream = $zip->getStream($name);
                if (! $stream) {
                    continue;
                }
                file_put_contents($target, $stream);
                fclose($stream);

                $text = $this->ocr->image($target);
                if ($text !== '') {
                    $blocks[] = '[Gambar '.$found.']'.PHP_EOL.$text;
                }

                @unlink($target);
            }
        } finally {
            $zip->close();
            @rmdir($dir);
        }

        return implode(PHP_EOL.PHP_EOL, $blocks);
    }

    // ── Berkas teks & gambar ─────────────────────────────────────

    protected function plain(string $path): string
    {
        $raw = (string) file_get_contents($path);

        // Berkas dari Windows kerap ber-encoding non-UTF-8.
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $detected = mb_detect_encoding($raw, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true) ?: 'Windows-1252';
            $raw = mb_convert_encoding($raw, 'UTF-8', $detected);
        }

        // Buang BOM agar tidak ikut terbaca sebagai karakter.
        return preg_replace('/^\x{FEFF}/u', '', $raw) ?? $raw;
    }

    protected function picture(string $path): string
    {
        $text = $this->ocr->image($path);

        if ($text === '') {
            $this->notice = $this->ocr->unavailableReason()
                ?? 'Tidak ada teks yang terbaca di dalam gambar ini. Pastikan hasil pindainya '
                    .'tegak, tidak buram, dan cukup terang.';

            return '';
        }

        $this->usedOcr = true;

        return $text;
    }
    /**
     * Normalkan baris dan spasi agar prompt tidak boros token.
     *
     * Menjorok di AWAL baris sengaja dipertahankan: sejak daftar disusun
     * ulang, spasi itulah yang menyatakan tingkat sebuah ketentuan. Versi
     * sebelumnya merapatkan semua spasi sekaligus, sehingga hierarki yang
     * baru saja dipulihkan langsung hilang lagi satu langkah kemudian —
     * dan sub-butir kembali terbaca sebagai ketentuan yang berdiri sendiri.
     */
    protected function tidy(string $text): string
    {
        $text = str_replace(["
", "
", "Â "], ["
", "
", ' '], $text);

        $lines = explode("
", $text);

        foreach ($lines as $i => $line) {
            // Pisahkan menjorok di depan dari isi barisnya; hanya spasi di
            // TENGAH baris yang dirapatkan.
            if (preg_match('/^( *)(.*?) *$/u', $line, $m) === 1) {
                $lines[$i] = $m[1].(preg_replace('/[ 	]+/u', ' ', $m[2]) ?? $m[2]);
            }
        }

        $text = implode("
", $lines);
        $text = preg_replace('/
{3,}/u', "

", $text) ?? $text;

        return trim($text, "
");
    }
}
