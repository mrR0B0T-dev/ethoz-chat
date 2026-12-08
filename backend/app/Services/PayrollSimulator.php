<?php

namespace App\Services;

/**
 * Simulasi perhitungan hak pegawai — dihitung oleh KODE, bukan oleh model.
 *
 * Aturan 3 pada prompt melarang model berhitung, dan larangan itu tidak
 * dicabut: model bahasa keliru pada aritmatika berantai, dan angka yang keliru
 * di sini dipakai pegawai untuk memperkirakan gajinya. Yang berubah hanya
 * PEMBAGIAN TUGAS:
 *
 *   - dokumen  → menyediakan rumus dan tarifnya (dikutip apa adanya);
 *   - kelas ini → mengerjakan aritmatikanya secara pasti dan berulang;
 *   - model     → hanya menyajikan hasilnya beserta dasar kutipannya.
 *
 * Karena itu setiap angka yang ditampilkan dapat ditelusuri: rumusnya dari
 * dokumen, hitungannya dari sini, dan langkah-langkahnya ikut ditampilkan
 * supaya pegawai (dan HCM) bisa memeriksa sendiri.
 *
 * Bila sebuah masukan tidak disebut pengguna, simulasi TIDAK menebak — ia
 * mengembalikan daftar `missing` supaya asisten menanyakannya lebih dulu.
 * Menebak gaji seseorang jauh lebih berbahaya daripada bertanya sekali.
 */
class PayrollSimulator
{
    /**
     * Coba pahami pertanyaan sebagai permintaan simulasi.
     *
     * @return array{
     *     jenis: string,
     *     judul: string,
     *     masukan: array<string, string>,
     *     langkah: list<array{label: string, nilai: string}>,
     *     total: ?int,
     *     catatan: list<string>,
     *     kurang: list<string>,
     *     dasar: list<string>
     * }|null
     */
    public function simulate(string $question): ?array
    {
        if (! config('chatbot.simulasi.enabled')) {
            return null;
        }

        $q = mb_strtolower($question, 'UTF-8');

        if (! $this->looksLikeSimulation($q) || ! str_contains($q, 'lembur')) {
            return null;
        }

        return $this->lembur($q);
    }

    /**
     * Apakah pengguna memang meminta hitungan?
     *
     * Sengaja menuntut kata kerja perhitungan: "apa itu lembur" harus tetap
     * dijawab dengan kutipan aturan, bukan dengan tabel angka.
     */
    protected function looksLikeSimulation(string $q): bool
    {
        foreach (['simulasi', 'simulasikan', 'hitung', 'hitungkan', 'perhitungan', 'berapa'] as $kata) {
            if (str_contains($q, $kata)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Upah lembur menurut PEDOMAN PELAKSANAAN.
     *
     * Dasar yang dikutip di dalam dokumen:
     *   - "Perhitungan upah lembur biasa sejam adalah 1/173 (satu per seratus
     *     tujuh puluh tiga) x Gaji sebulan."
     *   - hari kerja biasa: jam pertama 1½ kali, selebihnya 2 kali;
     *   - Sabtu/Minggu/Hari Raya: jam ke-1 s.d. ke-8 dihitung 2 kali.
     */
    protected function lembur(string $q): array
    {
        $cfg = config('chatbot.simulasi.lembur');

        $gaji = $this->rupiah($q);
        $jam = $this->jam($q);
        $liburan = $this->hariLibur($q);

        $kurang = [];
        if ($gaji === null) {
            $kurang[] = 'gaji sebulan';
        }
        if ($jam === null) {
            $kurang[] = 'jumlah jam lembur';
        }

        $hasil = [
            'jenis' => 'lembur',
            'judul' => $liburan
                ? 'Simulasi upah lembur — Sabtu/Minggu/Hari Raya'
                : 'Simulasi upah lembur — hari kerja biasa',
            'masukan' => [],
            'langkah' => [],
            'total' => null,
            'catatan' => [],
            'kurang' => $kurang,
            'dasar' => [
                'Perhitungan upah lembur biasa sejam adalah 1/173 (satu per seratus tujuh puluh tiga) x Gaji sebulan.',
                $liburan
                    ? 'Untuk kerja lembur jam pertama sampai dengan jam kedelapan dihitung 2 (dua) kali upah lembur sejam.'
                    : 'Untuk kerja lembur jam pertama dihitung 1 ½ (satu setengah) kali upah lembur sejam. Untuk setiap jam kerja lembur selebihnya dihitung 2 (dua) kali upah lembur sejam.',
            ],
        ];

        if ($kurang !== []) {
            return $hasil;
        }

        $pembagi = max(1, (int) $cfg['pembagi']);
        $upahSejam = $gaji / $pembagi;

        $hasil['masukan'] = [
            'Gaji sebulan' => $this->rp($gaji),
            'Jam lembur' => $jam.' jam',
            'Hari' => $liburan ? 'Sabtu/Minggu/Hari Raya' : 'Hari kerja biasa',
        ];

        $hasil['langkah'][] = [
            'label' => "Upah lembur sejam = 1/{$pembagi} × ".$this->rp($gaji),
            'nilai' => $this->rp($upahSejam),
        ];

        $batas = $liburan ? (int) $cfg['maks_jam_libur'] : (int) $cfg['maks_jam_kerja'];
        $dihitung = min($jam, $batas);

        if ($jam > $batas) {
            $hasil['catatan'][] = $liburan
                ? "Dokumen membatasi lembur pada hari Sabtu, Minggu dan Hari Raya maksimal {$batas} jam, jadi yang dihitung {$batas} jam."
                : "Dokumen membatasi waktu kerja lembur paling banyak {$batas} jam dalam 1 hari, jadi yang dihitung {$batas} jam.";
        }

        $total = 0.0;

        if ($liburan) {
            $kali = (float) $cfg['pengali_libur'];
            $sub = $dihitung * $kali * $upahSejam;
            $total += $sub;
            $hasil['langkah'][] = [
                'label' => "{$dihitung} jam × {$this->angka($kali)} × ".$this->rp($upahSejam),
                'nilai' => $this->rp($sub),
            ];
        } else {
            $pertama = (float) $cfg['pengali_jam_pertama'];
            $berikut = (float) $cfg['pengali_jam_berikutnya'];

            $sub = $pertama * $upahSejam;
            $total += $sub;
            $hasil['langkah'][] = [
                'label' => "Jam ke-1 = {$this->angka($pertama)} × ".$this->rp($upahSejam),
                'nilai' => $this->rp($sub),
            ];

            if ($dihitung > 1) {
                $sisa = $dihitung - 1;
                $sub = $sisa * $berikut * $upahSejam;
                $total += $sub;
                $hasil['langkah'][] = [
                    'label' => "Jam ke-2 s.d. ke-{$dihitung} = {$sisa} jam × {$this->angka($berikut)} × ".$this->rp($upahSejam),
                    'nilai' => $this->rp($sub),
                ];
            }
        }

        $hasil['total'] = (int) round($total);
        $hasil['catatan'][] = 'Hitungan ini memakai gaji sebulan yang disebutkan dan belum memperhitungkan pajak '
            .'maupun komponen lain. Berhak atas upah lembur hanya Pegawai Pelaksana dan Pegawai non-pelaksana '
            .'yang menjalankan lembur atas dasar perintah lembur dari Perseroan.';

        return $hasil;
    }

    /**
     * Nilai rupiah dari kalimat: "8.500.000", "Rp 8.500.000", "8,5 juta".
     *
     * Angka berpemisah ribuan dicari lebih dulu supaya "3 jam" tidak pernah
     * salah terbaca sebagai nominal gaji.
     */
    protected function rupiah(string $q): ?int
    {
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:juta|jt)\b/u', $q, $m)) {
            return (int) round((float) str_replace(',', '.', $m[1]) * 1_000_000);
        }

        if (preg_match('/(\d{1,3}(?:[.\s]\d{3})+)/u', $q, $m)) {
            return (int) preg_replace('/\D/', '', $m[1]);
        }

        // Angka polos hanya diterima bila jelas menyebut uang.
        if (preg_match('/(?:rp\.?\s*|gaji\D{0,12})(\d{6,})/u', $q, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    protected function jam(string $q): ?int
    {
        return preg_match('/(\d+)\s*jam/u', $q, $m) ? max(0, (int) $m[1]) : null;
    }

    protected function hariLibur(string $q): bool
    {
        foreach (['sabtu', 'minggu', 'libur', 'hari raya', 'tanggal merah', 'akhir pekan'] as $kata) {
            if (str_contains($q, $kata)) {
                return true;
            }
        }

        return false;
    }

    /**
     * "Rp1.234.567" — pembulatan ke rupiah penuh, format yang diwajibkan modul
     * simulasi (model memakai angka blok ini apa adanya).
     */
    protected function rp(float $value): string
    {
        return 'Rp'.number_format(round($value), 0, ',', '.');
    }

    /** 1.5 → "1,5" dan 2.0 → "2", mengikuti penulisan Indonesia. */
    protected function angka(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }
}
