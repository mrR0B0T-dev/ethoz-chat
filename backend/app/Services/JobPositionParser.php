<?php

namespace App\Services;

use App\Models\ChatbotJobPosition;
use App\Models\ChatbotKnowledge;

/**
 * Membaca baris berlabel di kepala satu blok job description menjadi kolom.
 *
 * Bentuk yang dibaca (berkas teks terstruktur, satu blok per jabatan):
 *
 *     JOB DESCRIPTION — GROUP HEAD FINANCE AND ACCOUNTING — Rini H. Maharani
 *     Nama jabatan: Group Head Finance And Accounting
 *     Pemilik jabatan: Rini H. Maharani (Group Head Finance & Accounting)
 *     Unit kerja: Finance & Accounting
 *     Atasan langsung: Abdul Basit (Senior Executive Vice President)
 *     Nomor dokumen: Form/BDP/011-00
 *
 * Bentuk lama (kepala halaman hasil ekstraksi PDF) juga dikenali:
 *
 *     Nama Jabatan : Auditor No. Dok : Form/BDP/011-00
 *
 * Yang TIDAK boleh terjadi: menebak. Blok yang bukan job description — daftar
 * isi berkas, pedoman, memo — harus mengembalikan null, bukan baris dengan
 * kolom kosong. Satu baris jabatan palsu akan ikut terhitung pada pertanyaan
 * "ada berapa posisi Group Head?" dan jawabannya salah tanpa terlihat salah.
 */
class JobPositionParser
{
    /**
     * Ejaan label yang diterima, per kolom. Yang pertama cocok menang, jadi
     * ejaan yang lebih spesifik ditaruh lebih dulu.
     *
     * Daftar ini sengaja menjadi satu-satunya tempat ejaan baru ditambahkan —
     * logika pembacaannya tidak perlu ikut berubah.
     *
     * @var array<string, list<string>>
     */
    public const LABELS = [
        'nama_jabatan' => ['Nama jabatan', 'Nama Posisi', 'Jabatan'],
        'pemilik' => ['Pemilik jabatan', 'Pemegang jabatan', 'Pejabat'],
        'unit_kerja' => ['Unit kerja', 'Unit Organisasi', 'Unit'],
        'atasan_langsung' => ['Atasan langsung', 'Atasan'],
        'kode' => ['Nomor dokumen', 'No. Dok', 'No Dok', 'Kode dokumen', 'Kode'],
    ];

    /**
     * Baris judul blok: "JOB DESCRIPTION — <NAMA JABATAN> — <PEMILIK>".
     * Bagian pemilik opsional — sebagian blok tidak mencantumkannya.
     *
     * Pemisahnya HANYA tanda pisah (— atau –) yang diapit spasi; tanda hubung
     * biasa dibiarkan karena bisa bagian dari nama ("Houskeeping - Landscape").
     */
    private const TITLE = '/^JOB DESCRIPTION\s+[—–]\s+(.+?)(?:\s+[—–]\s+(.+?))?\s*$/u';

    /** Kode bergaya daftar isi di awal blok, mis. "B1v2-001. Auditor — ...". */
    private const INDEX_CODE = '/^\s*([A-Z]\d+[A-Za-z]\d+-\d+)\s*\./u';

    /** Tanda kutip yang mungkin membungkus nilai, lurus maupun melengkung. */
    private const QUOTES = ["\u{0022}", "\u{0027}", "\u{201C}", "\u{201D}", "\u{2018}", "\u{2019}"];

    /**
     * Baca satu blok. Mengembalikan kolom terstruktur, atau null bila blok ini
     * jelas bukan job description.
     *
     * @return array{kode:?string, nama_jabatan:string, pemilik:?string, unit_kerja:?string, atasan_langsung:?string}|null
     */
    public function parse(string $block): ?array
    {
        $block = trim($block);

        if ($block === '') {
            return null;
        }

        [$titleName, $titleOwner] = $this->fromTitle($block);

        // Baris berlabel lebih dipercaya daripada baris judul: judul ditulis
        // huruf besar semua, sedangkan baris berlabel mengikuti dokumen.
        $nama = $this->legacyName($block) ?? $this->labelled($block, 'nama_jabatan') ?? $titleName;

        // Tanpa nama jabatan, tidak ada yang bisa dipertanggungjawabkan.
        if ($nama === null) {
            return null;
        }

        $pemilik = $this->labelled($block, 'pemilik') ?? $titleOwner;

        return [
            'kode' => $this->code($block),
            'nama_jabatan' => $nama,
            // "(Group Head Finance & Accounting)" di belakang nama hanyalah
            // pengulangan jabatannya — yang dicari di kolom ini orangnya.
            'pemilik' => $pemilik === null ? null : $this->withoutRole($pemilik),
            'unit_kerja' => $this->labelled($block, 'unit_kerja'),
            // Disimpan APA ADANYA, lengkap dengan "(DH Corporate Finance)":
            // keterangan dalam kurung itulah jabatan atasannya, dan dari situ
            // JobPositionQuery menelusuri garis pelaporan.
            'atasan_langsung' => $this->labelled($block, 'atasan_langsung'),
        ];
    }

    /**
     * Baca satu entri pengetahuan lalu simpan hasilnya.
     *
     * Dipakai tiga pemanggil — pemecah berkas saat unggah, perintah pengisian
     * ulang, dan penyuntingan entri dari konsol — supaya aturannya satu.
     * Entri yang bukan jabatan membuat barisnya DIHAPUS, bukan ditinggal
     * basi: isi entri bisa saja diganti admin menjadi dokumen lain.
     */
    public function syncFor(ChatbotKnowledge $entry): ?ChatbotJobPosition
    {
        $fields = $this->parse((string) $entry->content);

        if ($fields === null) {
            ChatbotJobPosition::where('knowledge_id', $entry->id)->delete();

            return null;
        }

        return ChatbotJobPosition::updateOrCreate(['knowledge_id' => $entry->id], $fields);
    }

    /**
     * Nilai sebuah label, atau null.
     *
     * Toleransi yang disengaja: huruf besar-kecil bebas, spasi di mana saja
     * sekitar label dan titik dua, dan akhiran baris Windows.
     */
    protected function labelled(string $block, string $field): ?string
    {
        foreach (self::LABELS[$field] ?? [] as $label) {
            $pattern = '/^[ \t]*'.preg_quote($label, '/').'[ \t]*:[ \t]*(.*?)[ \t]*\r?$/miu';

            if (preg_match($pattern, $block, $m)) {
                $value = $this->clean($m[1]);

                if ($value !== null) {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * Nama jabatan pada kepala halaman format lama.
     *
     * Di sana nomor dokumen menempel pada baris yang sama ("Nama Jabatan :
     * Auditor No. Dok : Form/BDP/011-00"), jadi pembacaan berlabel biasa akan
     * menyeretnya ikut menjadi bagian nama.
     */
    protected function legacyName(string $block): ?string
    {
        return preg_match(DocumentBlocks::LEGACY_HEADER, $block, $m)
            ? $this->clean($m[1])
            : null;
    }

    /**
     * Nama jabatan dan pemilik dari baris judul blok.
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected function fromTitle(string $block): array
    {
        $first = trim(preg_split('/\r?\n/', $block, 2)[0] ?? '');

        if (! preg_match(self::TITLE, $first, $m)) {
            return [null, null];
        }

        return [$this->clean($m[1]), $this->clean($m[2] ?? '')];
    }

    /** Kode dokumen: gaya daftar isi di awal blok, atau baris berlabel. */
    protected function code(string $block): ?string
    {
        if (preg_match(self::INDEX_CODE, $block, $m)) {
            return $this->clean($m[1]);
        }

        return $this->labelled($block, 'kode');
    }

    /** Buang "(...)" di ujung nilai — satu tingkat kurung bersarang ikut terbaca. */
    protected function withoutRole(string $value): string
    {
        $stripped = trim((string) preg_replace('/\s*\((?:[^()]|\([^()]*\))*\)\s*$/u', '', $value));

        // Nilai yang seluruhnya berupa kurung dibiarkan utuh — lebih baik
        // menampilkan apa adanya daripada mengosongkan kolom.
        return $stripped === '' ? $value : $stripped;
    }

    /** Rapikan satu nilai: buang spasi dan tanda kutip pembungkus. */
    protected function clean(string $value): ?string
    {
        $value = trim($value);
        $value = trim($value, implode('', self::QUOTES));
        $value = trim($value);

        if ($value === '' || preg_match('/^(n\/a|tidak ada|belum ada)$/iu', $value)) {
            return null;
        }

        /*
         | Isian kosong pada formulir — "Jabatan : ..", "Unit Kerja : ____" —
         | bukan nilai. Tanpa penjagaan ini, formulir tanda tangan di dalam
         | PEDOMAN PELAKSANAAN Tata Kelola ikut tercatat sebagai satu jabatan
         | bernama ".." dan menggeser SETIAP penghitungan setelahnya, tanpa
         | ada yang terlihat salah.
         */
        if (! preg_match('/\p{L}|\p{N}/u', $value)) {
            return null;
        }

        return $value;
    }
}
