<?php

namespace App\Services;

/**
 * Pembaca dokumen KUMPULAN: satu berkas yang memuat banyak bagian mandiri,
 * dipisahkan baris "=====".
 *
 * Berkas job description perusahaan berbentuk begini — satu berkas ±1,1 juta
 * karakter berisi 142 jabatan. Disimpan sebagai SATU entri, isinya tidak
 * mungkin dikirim utuh ke model, dan pencarian potongan menyeret bagian
 * jabatan lain (lihat JobdescLocator). Pemecahan menjadi satu entri per
 * jabatan menyelesaikan keduanya.
 *
 * Fungsi di sini murni teks — tanpa basis data — supaya dipakai bersama oleh
 * pekerjaan ekstraksi, perintah pemecah entri lama, dan penemu jabatan.
 */
class DocumentBlocks
{
    /**
     * Baris pemisah: tiga "=" atau lebih, sendirian pada barisnya.
     * `\r?` menerima akhiran baris Windows; spasi di tepi diabaikan.
     */
    private const SEPARATOR = '/^[ \t]*={3,}[ \t]*\r?$/m';

    /**
     * Baris nama jabatan. Cocok untuk format baru ("Nama jabatan: Auditor")
     * maupun kepala halaman format lama ("Nama Jabatan : Auditor No. Dok …").
     */
    private const POSITION_LINE = '/^[ \t]*Nama Jabatan[ \t]*:[ \t]*(.+?)[ \t]*\r?$/miu';

    /**
     * Kepala halaman format lama, mis. "Nama Jabatan : Auditor No. Dok : Form/BDP/011-00".
     * Berhenti di "No. Dok" agar nomor formulir tidak ikut menjadi nama.
     */
    public const LEGACY_HEADER = '/Nama Jabatan\s*:\s*(.+?)\s+No\.\s*Dok/u';

    /** Batas panjang judul entri (kolom VARCHAR 255; disisakan ruang). */
    public const TITLE_MAX = 200;

    /**
     * Pecah teks pada baris pemisah. Blok kosong dibuang, sisanya di-trim.
     *
     * Teks tanpa pemisah kembali sebagai satu blok.
     *
     * @return list<string>
     */
    public static function split(string $text): array
    {
        $blocks = preg_split(self::SEPARATOR, $text) ?: [$text];

        return array_values(array_filter(
            array_map(fn ($block) => trim($block), $blocks),
            fn ($block) => $block !== '',
        ));
    }

    /** Blok ini satu job description? Penandanya baris "Nama jabatan:". */
    public static function isJobdesc(string $block): bool
    {
        return (bool) preg_match(self::POSITION_LINE, $block);
    }

    /**
     * Nama jabatan pada sebuah blok, atau null bila bukan blok jabatan.
     *
     * Format lama menaruh "No. Dok : Form/…" pada baris yang sama, jadi
     * kepala halamannya dicoba lebih dulu supaya nomor formulir tidak ikut.
     */
    public static function positionName(string $block): ?string
    {
        if (preg_match(self::LEGACY_HEADER, $block, $m) || preg_match(self::POSITION_LINE, $block, $m)) {
            $name = trim($m[1]);

            return $name === '' ? null : $name;
        }

        return null;
    }

    /**
     * Dokumen ini kumpulan job description?
     *
     * Syaratnya: minimal dua blok jabatan, dan blok jabatan menjadi mayoritas.
     * Dokumen biasa yang kebetulan memakai "=====" sebagai garis bagian (mis.
     * struktur organisasi) TIDAK dipecah — judul dari admin tetap dipakai dan
     * pencarian potongan sudah menangani bagian-bagiannya.
     *
     * @param  list<string>  $blocks
     */
    public static function isJobdescCollection(array $blocks): bool
    {
        $jobdesc = count(array_filter($blocks, fn ($block) => self::isJobdesc($block)));

        return $jobdesc >= 2 && $jobdesc * 2 >= count($blocks);
    }

    /** Judul entri dari baris pertama blok, dipangkas pada TITLE_MAX karakter. */
    public static function title(string $block): string
    {
        $first = trim(preg_split('/\r?\n/', $block, 2)[0] ?? '');

        return mb_substr($first, 0, self::TITLE_MAX);
    }

    /**
     * Nama jabatan dari JUDUL entri hasil pemecahan, atau null.
     *
     * Baris pertama tiap blok — yang menjadi judul — berpola
     * "JOB DESCRIPTION — NAMA JABATAN — Pemilik"; beberapa blok tidak
     * menuliskan pemiliknya, jadi bagian ketiga opsional. Pemisahnya hanya
     * tanda pisah (— / –) yang diapit spasi: tanda hubung biasa dibiarkan
     * karena bisa bagian nama ("Houskeeping - Landscape").
     *
     * Ini jalan pintas: judul semua entri ringan untuk dimuat, sedangkan
     * isinya tidak. Judul yang tidak berpola mengembalikan null — isinya
     * masih akan dibaca lewat positionName() bila entrinya ikut kandidat.
     */
    public static function positionFromTitle(string $title): ?string
    {
        if (! preg_match('/^JOB DESCRIPTION\s+[—–]\s+(.+?)(?:\s+[—–]\s+.*)?$/u', trim($title), $m)) {
            return null;
        }

        $name = trim($m[1]);

        return $name === '' ? null : $name;
    }
}
