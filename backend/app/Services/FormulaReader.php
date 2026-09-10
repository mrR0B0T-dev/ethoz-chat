<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Facades\Log;

/**
 * Membaca rumus Word (OfficeMath / OMML) menjadi SATU baris teks yang tidak ambigu.
 *
 * Rumus potongan gaji di dokumen HC ditulis memakai Equation Word, bukan teks
 * biasa. Bentuk tampilannya bertingkat — pembilang di atas garis, penyebut di
 * bawahnya, seluruhnya dikurung "{ [ ... ] }" — dan bentuk itulah yang selama
 * ini hilang seluruhnya sebelum sampai ke bot:
 *
 *   - Pembaca terstruktur PhpWord memang mengenali <m:oMath>, tetapi pustaka
 *     matematikanya hanya menangani pecahan dan teks. Begitu menemui <m:d>
 *     (kurung) ia melempar NotImplementedException — dan karena lemparan itu
 *     terjadi di dalam IOFactory::load(), yang gagal BUKAN cuma rumusnya
 *     melainkan SELURUH dokumen: tabel, daftar, kop, semuanya.
 *   - Jalur cadangan (XML mentah) hanya memungut isi <w:t>. Naskah rumus ada
 *     di dalam <m:t>, jadi ia terlewat tanpa jejak.
 *
 * Akibatnya dokumen tetap terunggah dan tampak "berhasil", tetapi rumusnya
 * tidak pernah ada di dalam basis pengetahuan — dan bot menjawab "tidak
 * ditemukan" untuk ketentuan yang sebenarnya tertulis.
 *
 * Kelas ini menambal keduanya sekaligus di satu tempat: setiap <m:oMath>
 * diterjemahkan lebih dulu menjadi teks datar dan DITULIS BALIK ke dalam XML
 * sebagai <w:t> biasa. Sesudah itu kedua jalur pembacaan melihat rumus sebagai
 * teks — PhpWord tidak lagi punya alasan melempar, dan pemungut <w:t> ikut
 * kebagian.
 *
 * Soal bentuk keluarannya: pecahan SELALU dikurung, "(pembilang / penyebut)".
 * Garis pecahan menyatakan batas operandnya secara visual, dan batas itu hilang
 * begitu ditulis satu baris. Tanpa kurung, "Tunjangan Transport / 22 - 2 x n"
 * bisa dibaca sebagai empat rumus berbeda; angka potongan gaji yang keliru
 * karena salah baca batas operand adalah persis kesalahan yang paling mahal di
 * sini. Kurungnya sedikit berlebih, dan itu memang disengaja.
 */
class FormulaReader
{
    /** Berapa rumus berhasil dibaca pada pemanggilan rewrite() terakhir. */
    protected int $count = 0;

    /**
     * Bagian arsip .docx yang boleh memuat rumus.
     *
     * Kop dan kaki ikut karena sebagian memo menaruh rumus tarif di kop
     * halaman lanjutan, dan catatan kaki karena keterangan simbol ("n =
     * jumlah keterlambatan") kerap ditulis di sana.
     */
    public const PARTS = '#^word/(document|header\d*|footer\d*|footnotes|endnotes)\.xml$#';

    public function count(): int
    {
        return $this->count;
    }

    /** Apakah XML ini memuat rumus sama sekali — pemeriksaan murah sebelum diurai. */
    public function has(string $xml): bool
    {
        return str_contains($xml, '<m:oMath');
    }

    /**
     * Ganti setiap <m:oMath> di dalam XML Word dengan teks datar.
     *
     * Hasilnya tetap XML Word yang sah: rumus dibungkus <w:r><w:t> supaya
     * pembaca terstruktur MAUPUN pemungut <w:t> sama-sama menemukannya, dan
     * keduanya menaruhnya persis di posisi semula — di dalam sel tabel yang
     * benar, di bawah butir daftar yang benar.
     */
    public function rewrite(string $xml): string
    {
        $this->count = 0;

        if (! $this->has($xml)) {
            return $xml;
        }

        $out = '';
        $at = 0;

        foreach ($this->blocks($xml) as [$start, $end]) {
            $teks = $this->linearize(substr($xml, $start, $end - $start));

            $out .= substr($xml, $at, $start - $at);

            if ($teks !== '') {
                $this->count++;
                $out .= '<w:r><w:t xml:space="preserve">'
                    .htmlspecialchars($teks, ENT_QUOTES | ENT_XML1, 'UTF-8')
                    .'</w:t></w:r>';
            }

            $at = $end;
        }

        $out .= substr($xml, $at);

        // Pembungkus rumus-satu-paragraf beserta propertinya. Isinya sudah
        // menjadi <w:r> biasa, jadi pembungkusnya tinggal dilepas agar
        // paragrafnya terbaca wajar.
        //
        // Bentuk berpasangan dibereskan LEBIH DULU, dan tag pembukanya menolak
        // akhiran "/" lewat (?<!/): tanpa itu, <m:oMathParaPr> yang berisi
        // <m:jc m:val="center"/> berhenti pada "/>" milik anaknya dan
        // meninggalkan </m:oMathParaPr> yatim di tengah naskah.
        foreach ([
            '#<m:oMathParaPr\b[^>]*(?<!/)>.*?</m:oMathParaPr>#s',
            '#<m:oMathParaPr\b[^>]*/>#',
            '#</?m:oMathPara(?:\s[^>]*)?/?>#',
        ] as $buang) {
            $out = preg_replace($buang, '', $out) ?? $out;
        }

        return $out;
    }

    /**
     * Batas setiap blok <m:oMath> … </m:oMath>, sadar sarang.
     *
     * Pencocokan tak-rakus biasa akan berhenti pada </m:oMath> pertama; bila
     * suatu saat ada rumus di dalam rumus (kotak teks di dalam persamaan),
     * separuh rumus luar akan tertinggal sebagai XML mentah di tengah naskah.
     *
     * @return list<array{0:int, 1:int}>
     */
    protected function blocks(string $xml): array
    {
        if (! preg_match_all('#<(/?)m:oMath(?:\s[^>]*)?(/?)>#', $xml, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [];
        }

        $blocks = [];
        $depth = 0;
        $start = 0;

        foreach ($tags as $tag) {
            [$teks, $offset] = $tag[0];

            // <m:oMath/> kosong: tidak membuka apa pun.
            if ($tag[2][0] === '/') {
                continue;
            }

            if ($tag[1][0] === '/') {
                if ($depth > 0 && --$depth === 0) {
                    $blocks[] = [$start, $offset + strlen($teks)];
                }

                continue;
            }

            if ($depth++ === 0) {
                $start = $offset;
            }
        }

        return $blocks;
    }

    /** Linearkan satu blok <m:oMath> menjadi satu baris teks. */
    public function linearize(string $omml): string
    {
        $doc = $this->parse($omml);

        if ($doc === null) {
            // XML rumusnya sendiri rusak. Naskahnya masih jauh lebih berguna
            // daripada tidak ada apa-apa — asalkan jangan pura-pura utuh.
            return $this->bareText($omml);
        }

        return $this->tidy($this->render($doc->documentElement));
    }

    /**
     * Urai satu blok rumus.
     *
     * Awalan m:/w: dideklarasikan di akar dokumen, bukan di dalam blok, jadi
     * blok yang dipotong dari tengah dokumen selalu "tidak sah" bila diurai
     * apa adanya. Deklarasinya dipasang di pembungkus.
     */
    protected function parse(string $omml): ?DOMDocument
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<ethoz-rumus'
            .' xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"'
            .' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            .' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">'
            .$omml
            .'</ethoz-rumus>';

        $doc = new DOMDocument;

        $sebelumnya = libxml_use_internal_errors(true);

        try {
            $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOENT);
        } catch (\Throwable $e) {
            $ok = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($sebelumnya);
        }

        return $ok && $doc->documentElement !== null ? $doc : null;
    }

    /** Cadangan terakhir: pungut isi <m:t> apa adanya. */
    protected function bareText(string $omml): string
    {
        if (! preg_match_all('#<m:t(?:\s[^>]*)?>(.*?)</m:t>#s', $omml, $m)) {
            return '';
        }

        Log::info('Rumus: XML persamaan tidak bisa diurai, naskahnya dipungut apa adanya.');

        return $this->tidy(html_entity_decode(
            implode('', $m[1]),
            ENT_QUOTES | ENT_XML1 | ENT_HTML5,
            'UTF-8',
        ));
    }

    // ── Penerjemah pohon OMML ────────────────────────────────────

    /**
     * Terjemahkan satu simpul beserta anaknya.
     *
     * Simpul yang TIDAK dikenali sengaja diteruskan ke anak-anaknya, bukan
     * dibuang: rumus dengan satu konstruksi asing tetap terbaca sebagai naskah,
     * hanya kehilangan hiasannya. Itu jauh lebih baik daripada rumus hilang —
     * kegagalan yang persis membawa kita ke sini.
     */
    protected function render(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return (string) $node->nodeValue;
        }

        if (! $node instanceof DOMElement) {
            return '';
        }

        $nama = $node->localName;

        // *Pr = properti tampilan (rPr, fPr, dPr, ctrlPr, …), bukan naskah.
        // Isinya tidak pernah dibaca manusia dan kerap memuat teks kendali.
        if (str_ends_with((string) $nama, 'Pr')) {
            return '';
        }

        return match ($nama) {
            't' => $node->textContent,
            'f' => $this->fraction($node),
            'd' => $this->delimiter($node),
            'rad' => $this->radical($node),
            'sSup' => $this->script($node, sup: 'sup'),
            'sSub' => $this->script($node, sub: 'sub'),
            'sSubSup' => $this->script($node, sub: 'sub', sup: 'sup'),
            'sPre' => $this->preScript($node),
            'limUpp' => $this->script($node, sup: 'lim'),
            'limLow' => $this->script($node, sub: 'lim'),
            'nary' => $this->nary($node),
            'func' => $this->func($node),
            'm' => $this->matrix($node),
            'eqArr' => $this->join($this->parts($node, 'e'), '; '),
            default => $this->children($node),
        };
    }

    /** Gabungkan seluruh anak apa adanya. */
    protected function children(DOMNode $node): string
    {
        $out = '';

        foreach ($node->childNodes as $anak) {
            $out .= $this->render($anak);
        }

        return $out;
    }

    /**
     * Pecahan: SELALU dikurung, dan tiap sisinya dikurung bila ia sendiri
     * masih memuat operator.
     *
     * "(Gaji x 25%) / (22 - 2)" tidak bisa salah dibaca; tanpa kurung dalam,
     * "Gaji x 25% / 22 - 2" membaca penyebutnya sebagai 25%/22 saja.
     */
    protected function fraction(DOMElement $node): string
    {
        $pembilang = $this->group($this->part($node, 'num'));
        $penyebut = $this->group($this->part($node, 'den'));

        if ($pembilang === '' || $penyebut === '') {
            return trim($pembilang.' '.$penyebut);
        }

        return '('.$pembilang.' / '.$penyebut.')';
    }

    /**
     * Kurung "{ [ … ] }".
     *
     * Karakter kurungnya diambil apa adanya dari dokumen — bentuk kurung pada
     * rumus tarif membedakan tingkat pengelompokan, jadi menyeragamkannya
     * menjadi "(" akan menghapus keterangan yang justru dimaksudkan penulis.
     */
    protected function delimiter(DOMElement $node): string
    {
        $isi = $this->parts($node, 'e');

        if ($isi === []) {
            return '';
        }

        // Pemisah bawaan menurut ECMA-376 adalah "|". Di sini dipakai koma:
        // "|" adalah pemisah sel pada tabel hasil ekstraksi, dan satu rumus
        // di dalam sel akan memecah barisnya menjadi kolom-kolom palsu.
        $awal = $this->chr($node, 'begChr', '(');
        $akhir = $this->chr($node, 'endChr', ')');
        $pisah = $this->chr($node, 'sepChr', ', ');

        return $awal.$this->join($isi, $pisah).$akhir;
    }

    /** Akar: "√(x)", atau pangkat pecahan bila derajatnya ditulis. */
    protected function radical(DOMElement $node): string
    {
        $isi = $this->group($this->part($node, 'e'));
        $derajat = trim($this->part($node, 'deg'));

        if ($isi === '') {
            return '';
        }

        return $derajat === '' ? '√'.$this->wrap($isi) : $this->wrap($isi).'^(1/'.$derajat.')';
    }

    /** Pangkat dan indeks: x^(2), a_(i), a_(i)^(2). */
    protected function script(DOMElement $node, ?string $sub = null, ?string $sup = null): string
    {
        $out = $this->group($this->part($node, 'e'));

        if ($sub !== null && ($teks = trim($this->part($node, $sub))) !== '') {
            $out .= '_'.$this->wrap($teks);
        }

        if ($sup !== null && ($teks = trim($this->part($node, $sup))) !== '') {
            $out .= '^'.$this->wrap($teks);
        }

        return $out;
    }

    /** Pangkat/indeks yang ditulis di DEPAN basis (jarang, mis. notasi isotop). */
    protected function preScript(DOMElement $node): string
    {
        $depan = '';

        if (($teks = trim($this->part($node, 'sub'))) !== '') {
            $depan .= '_'.$this->wrap($teks);
        }

        if (($teks = trim($this->part($node, 'sup'))) !== '') {
            $depan .= '^'.$this->wrap($teks);
        }

        return $depan.$this->group($this->part($node, 'e'));
    }

    /** Operator besar: ∑, ∏, ∫ beserta batas bawah/atasnya. */
    protected function nary(DOMElement $node): string
    {
        $out = $this->chr($node, 'chr', '∑');

        if (($teks = trim($this->part($node, 'sub'))) !== '') {
            $out .= '_'.$this->wrap($teks);
        }

        if (($teks = trim($this->part($node, 'sup'))) !== '') {
            $out .= '^'.$this->wrap($teks);
        }

        $isi = trim($this->part($node, 'e'));

        return $isi === '' ? $out : $out.' '.$this->group($isi);
    }

    /** Fungsi bernama: sin, log, maks. */
    protected function func(DOMElement $node): string
    {
        $nama = trim($this->part($node, 'fName'));
        $arg = trim($this->part($node, 'e'));

        if ($nama === '') {
            return $arg;
        }

        return $arg === '' ? $nama : $nama.$this->wrap($arg);
    }

    /** Matriks: baris dipisah "; ", kolom dipisah ", ". */
    protected function matrix(DOMElement $node): string
    {
        $baris = [];

        foreach ($this->elements($node, 'mr') as $mr) {
            $baris[] = $this->join($this->parts($mr, 'e'), ', ');
        }

        $baris = array_values(array_filter($baris, fn (string $b) => trim($b) !== ''));

        return $baris === [] ? '' : '['.implode('; ', $baris).']';
    }

    // ── Alat bantu ───────────────────────────────────────────────

    /** @return list<DOMElement> Anak LANGSUNG dengan nama lokal tertentu. */
    protected function elements(DOMElement $node, string $nama): array
    {
        $out = [];

        foreach ($node->childNodes as $anak) {
            if ($anak instanceof DOMElement && $anak->localName === $nama) {
                $out[] = $anak;
            }
        }

        return $out;
    }

    /** Isi anak pertama bernama $nama, sudah diterjemahkan. */
    protected function part(DOMElement $node, string $nama): string
    {
        $anak = $this->elements($node, $nama);

        return $anak === [] ? '' : $this->children($anak[0]);
    }

    /** @return list<string> Isi SETIAP anak bernama $nama. */
    protected function parts(DOMElement $node, string $nama): array
    {
        return array_map(fn (DOMElement $e) => $this->children($e), $this->elements($node, $nama));
    }

    /**
     * Karakter dari properti, mis. <m:begChr m:val="{"/>.
     *
     * Atribut yang ADA tetapi kosong berarti "tanpa kurung" dan itu berbeda
     * dari atribut yang tidak ditulis sama sekali (pakai bawaan) — karena itu
     * keberadaannya diperiksa, bukan sekadar nilainya.
     */
    protected function chr(DOMElement $node, string $nama, string $bawaan): string
    {
        foreach ($node->getElementsByTagNameNS(
            'http://schemas.openxmlformats.org/officeDocument/2006/math',
            $nama,
        ) as $chr) {
            if ($chr instanceof DOMElement && $chr->hasAttribute('m:val')) {
                return $chr->getAttribute('m:val');
            }

            return $bawaan;
        }

        return $bawaan;
    }

    /** @param  list<string>  $bagian */
    protected function join(array $bagian, string $pemisah): string
    {
        $bagian = array_values(array_filter(array_map('trim', $bagian), fn (string $b) => $b !== ''));

        return implode($pemisah, $bagian);
    }

    /** Beri kurung, kecuali isinya memang sudah satu satuan utuh. */
    protected function group(string $teks): string
    {
        $teks = trim($this->tidy($teks));

        if ($teks === '' || ! $this->compound($teks) || $this->bracketed($teks)) {
            return $teks;
        }

        return '('.$teks.')';
    }

    /** Kurung tanpa syarat — untuk pangkat, akar, dan argumen fungsi. */
    protected function wrap(string $teks): string
    {
        $teks = trim($teks);

        return $teks === '' || $this->bracketed($teks) ? $teks : '('.$teks.')';
    }

    /**
     * Apakah teks ini memuat operator, sehingga batasnya perlu ditegaskan?
     *
     * Yang dicari operator BERSPASI: "22 - 2" majemuk, tetapi "n-2" yang
     * ditulis rapat maupun nama jabatan "Non-Staff" tidak. Huruf "x" dihitung
     * sebagai kali karena begitulah dokumen HC menuliskannya ("Gaji x 25%").
     */
    protected function compound(string $teks): bool
    {
        return preg_match('/(?:^|\s)(?:[+\-−–—*×÷:\/]|[xX])(?:\s|$)/u', $teks) === 1;
    }

    /** Apakah teks sudah terbungkus sepasang kurung dari ujung ke ujung? */
    protected function bracketed(string $teks): bool
    {
        $pasangan = ['(' => ')', '[' => ']', '{' => '}'];
        $awal = mb_substr($teks, 0, 1);

        if (! isset($pasangan[$awal]) || mb_substr($teks, -1) !== $pasangan[$awal]) {
            return false;
        }

        // "(a) x (b)" juga diawali "(" dan diakhiri ")" tetapi TIDAK terbungkus:
        // kurung pembukanya sudah tertutup di tengah.
        $dalam = 0;
        $panjang = mb_strlen($teks);

        for ($i = 0; $i < $panjang; $i++) {
            $c = mb_substr($teks, $i, 1);

            if (isset($pasangan[$c])) {
                $dalam++;
            } elseif (in_array($c, $pasangan, true)) {
                if (--$dalam === 0 && $i < $panjang - 1) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Rapatkan spasi berlebih; rumus selalu satu baris. */
    protected function tidy(string $teks): string
    {
        $teks = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $teks);
        $teks = preg_replace('/\x{00A0}/u', ' ', $teks) ?? $teks;
        $teks = preg_replace('/ {2,}/u', ' ', $teks) ?? $teks;

        // Spasi tepat di dalam kurung hanya menambah panjang, tidak menambah arti.
        $teks = preg_replace('/([(\[{]) +/u', '$1', $teks) ?? $teks;
        $teks = preg_replace('/ +([)\]}])/u', '$1', $teks) ?? $teks;

        return trim($teks);
    }
}
