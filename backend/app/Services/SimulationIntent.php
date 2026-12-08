<?php

namespace App\Services;

/**
 * Mengenali pertanyaan yang meminta salah satu dari lima simulasi perhitungan,
 * lalu menyediakan kosakata aturan dasarnya untuk pencarian.
 *
 * Model hanya bisa menghitung dari aturan yang ikut ditemukan. "Sisa cuti saya
 * tahun ini berapa?" tidak memuat satu pun kata dari aturannya ("Jumlah Hari
 * Cuti … Staff/Section Head: 15 Hari Kerja … cuti bersama"), dan kata "sisa"
 * yang langka justru mengangkat potongan lain — model lalu menjawab bahwa hak
 * cutinya "tidak tercantum", padahal tertulis jelas.
 *
 * Dua syarat sekaligus supaya pencarian biasa tidak terganggu: pertanyaan
 * menyebut TOPIK sebuah simulasi, DAN memuat kata hitung. "Bagaimana kalau
 * lupa absen?" menyebut topik potongan absensi tetapi tidak meminta angka —
 * pencariannya tidak diubah.
 *
 * Topik, kata hitung, dan kosakata tambahannya ada di
 * config('chatbot.simulasi.pencarian') supaya bisa disesuaikan dengan bunyi
 * dokumen tanpa mengubah kode.
 */
class SimulationIntent
{
    /**
     * Jenis simulasi yang diminta pertanyaan ini.
     *
     * @return list<string>
     */
    public function detect(string $question): array
    {
        $q = ' '.mb_strtolower($question, 'UTF-8').' ';

        if (! $this->asksForFigure($q)) {
            return [];
        }

        $found = [];

        foreach ((array) config('chatbot.simulasi.pencarian.jenis') as $type => $rule) {
            foreach ((array) ($rule['topik'] ?? []) as $topic) {
                if (str_contains($q, mb_strtolower((string) $topic, 'UTF-8'))) {
                    $found[] = (string) $type;

                    break;
                }
            }
        }

        return $found;
    }

    /** Kosakata aturan dasar untuk ditambahkan ke kueri pencarian; '' bila bukan simulasi. */
    public function searchTerms(string $question): string
    {
        $terms = [];

        foreach ($this->detect($question) as $type) {
            $terms[] = (string) config("chatbot.simulasi.pencarian.jenis.{$type}.kata");
        }

        return trim(implode(' ', $terms));
    }

    /**
     * Ada kata hitung sebagai kata utuh — boleh berakhiran -nya/-kah/-lah
     * ("sisanya", "berapakah"), tetapi bukan sebagai awalan kata lain:
     * "kenapa" tidak boleh terbaca sebagai "kena".
     */
    protected function asksForFigure(string $q): bool
    {
        foreach ((array) config('chatbot.simulasi.pencarian.kata_hitung') as $word) {
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower((string) $word, 'UTF-8'), '/')
                .'(?:nya|kah|lah)?(?![\p{L}\p{N}])/u';

            if (preg_match($pattern, $q)) {
                return true;
            }
        }

        return false;
    }
}
