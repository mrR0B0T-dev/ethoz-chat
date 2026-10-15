<?php

namespace App\Services;

/**
 * Penanda sumber di ujung jawaban model: "[SUMBER: 12, 87]".
 *
 * ── Kenapa ada ───────────────────────────────────────────────────────────
 *
 * Daftar sumber dulu berisi SEMUA entri hasil pencarian — yang DICARI, bukan
 * yang DIPAKAI. "Bagaimana kalau lupa absen?" menemukan job description Staff
 * HRIS (tugasnya memang menyebut absensi berkali-kali) di samping pedoman yang
 * benar-benar mengaturnya; model mengutip pedomannya, tetapi pegawai melihat
 * "Sumber: JOB DESCRIPTION — STAFF HRIS …" di urutan pertama, dan pedoman yang
 * dikutip tergeser ke balik elipsis. Sumber yang bukan sumber tidak bisa
 * dipakai memeriksa jawaban.
 *
 * Hanya model yang tahu kutipan mana yang ia pakai. Maka setiap <DOKUMEN>
 * diberi nomor (atribut `sumber`), dan model menutup jawabannya dengan satu
 * baris penanda berisi nomor-nomor yang benar-benar ia kutip.
 *
 * ── Aturan pembacaan ─────────────────────────────────────────────────────
 *
 *   - Penanda tidak pernah sampai ke pegawai: dipotong dari teks di SEMUA
 *     jalur — JSON, aliran, aliran yang putus — lihat SourceMarkerStream.
 *   - Toleran: "sumber" huruf kecil, spasi berlebih, kurung tutup hilang,
 *     nomor dipisah koma atau spasi, bahkan id utuh "doc_12_c03".
 *   - Nomor yang tidak ada di antara dokumen yang dikirim diabaikan.
 *   - [SUMBER: -] berarti TIDAK ada dokumen yang dipakai → daftar kosong.
 *   - Penanda tidak ada / tidak terbaca / tidak menyisakan nomor yang sah →
 *     kembali ke perilaku lama (seluruh hasil pencarian) daripada tanpa
 *     sumber sama sekali.
 */
final class SourceMarker
{
    /**
     * Awal penanda yang sudah pasti: "[" + "sumber" lalu titik dua, angka,
     * "#", atau tanda strip. Syarat karakter sesudah "sumber" itulah yang
     * membuat kutipan seperti "[Sumber Daya Manusia]" tetap tampil utuh.
     */
    public const OPENING = '/^\[[ \t]*sumber[ \t]*(?::|[0-9#\-–—])/iu';

    /**
     * Teks yang MASIH MUNGKIN menjadi awal penanda: "[", "[s", … "[sumber ".
     * Ditahan sampai potongan berikutnya memutuskannya.
     */
    public const PARTIAL_OPENING = '/^\[[ \t]*(?:s(?:u(?:m(?:b(?:e(?:r[ \t]*)?)?)?)?)?)?$/i';

    /**
     * Potong semua penanda dari sebuah jawaban utuh.
     *
     * Memakai penyaring yang sama dengan jalur aliran, sehingga jawaban JSON
     * dan jawaban yang mengalir dibersihkan dengan aturan yang persis sama.
     *
     * @return array{text: string, markers: list<array{text: string, closed: bool}>}
     */
    public static function strip(string $raw): array
    {
        $stream = new SourceMarkerStream;
        $text = $stream->push($raw).$stream->finish();

        return ['text' => $text, 'markers' => $stream->markers()];
    }

    /**
     * Baca isi satu penanda.
     *
     * @return array{none: bool, ids: list<int>}|null  null bila tidak terbaca
     */
    public static function parse(string $marker): ?array
    {
        if (! preg_match('/^\[[ \t]*sumber[ \t]*:?(.*?)\]?\s*$/isu', trim($marker), $m)) {
            return null;
        }

        $body = trim($m[1]);

        if (preg_match('/^(?:-|–|—|tidak ada)$/iu', $body)) {
            return ['none' => true, 'ids' => []];
        }

        $ids = [];

        foreach (preg_split('/[\s,;]+/u', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            // "12", "#12", atau id utuh yang tersalin dari tag: "doc_12_c03".
            if (preg_match('/^#?(\d+)$/', $token, $t) || preg_match('/^doc_(\d+)(?:_|$)/i', $token, $t)) {
                $ids[] = (int) $t[1];
            }
        }

        return $ids === [] ? null : ['none' => false, 'ids' => array_values(array_unique($ids))];
    }

    /**
     * Sumber yang ditampilkan untuk satu jawaban.
     *
     * Yang dibaca penanda TERAKHIR — model diminta menaruhnya di baris akhir.
     * Penanda yang belum ditutup pada jawaban yang terpotong (max_tokens,
     * aliran putus) tidak dipercaya: nomor terakhirnya bisa baru separuh,
     * "8" dari "87", dan kebetulan menunjuk dokumen lain.
     *
     * @param  list<array{text: string, closed: bool}>  $markers
     * @param  array<int, string>  $citations  nomor entri => judul, urutan <KONTEKS>
     * @param  list<string>  $retrieved  perilaku lama: seluruh hasil pencarian
     * @return array{sources: list<string>, declared: list<int>, status: string, fallback: bool}
     */
    public static function sources(array $markers, array $citations, array $retrieved, bool $complete = true): array
    {
        $last = $markers === [] ? null : $markers[array_key_last($markers)];

        if ($last === null) {
            return self::fallback($retrieved, 'missing');
        }

        if (! $last['closed'] && ! $complete) {
            return self::fallback($retrieved, 'truncated');
        }

        $parsed = self::parse($last['text']);

        if ($parsed === null) {
            return self::fallback($retrieved, 'unparseable');
        }

        if ($parsed['none']) {
            return ['sources' => [], 'declared' => [], 'status' => 'none', 'fallback' => false];
        }

        // Urutan pernyataan model dipertahankan. Judul yang sama dari dua
        // entri cukup sekali; daftar biasa, bukan kunci array, supaya judul
        // yang kebetulan berupa angka tidak berubah tipe.
        $titles = [];

        foreach ($parsed['ids'] as $id) {
            if (isset($citations[$id]) && ! in_array($citations[$id], $titles, true)) {
                $titles[] = $citations[$id];
            }
        }

        if ($titles === []) {
            return self::fallback($retrieved, 'unknown_ids', $parsed['ids']);
        }

        return ['sources' => $titles, 'declared' => $parsed['ids'], 'status' => 'declared', 'fallback' => false];
    }

    /**
     * @param  list<string>  $retrieved
     * @param  list<int>  $declared
     * @return array{sources: list<string>, declared: list<int>, status: string, fallback: bool}
     */
    private static function fallback(array $retrieved, string $status, array $declared = []): array
    {
        return ['sources' => array_values($retrieved), 'declared' => $declared, 'status' => $status, 'fallback' => true];
    }
}
