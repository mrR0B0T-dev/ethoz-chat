<?php

namespace App\Services;

/**
 * Penyaring aliran jawaban: menahan lalu membuang penanda [SUMBER: …].
 *
 * Penanda tiba sebagai teks biasa di tengah aliran, sepotong demi sepotong.
 * Diteruskan begitu saja, "[SUMB" sudah tampil di layar pegawai sebelum
 * sisanya datang — dan memotongnya setelah itu sudah terlambat.
 *
 * Karena itu teks diteruskan seketika KECUALI mulai dari "[" yang masih
 * mungkin menjadi awal penanda: bagian itu ditahan sampai jelas.
 *
 *   - Teks tanpa "[" tidak tertahan sama sekali — efek mengalir tetap utuh.
 *   - "[...]" (penanda potongan kutipan, Aturan 2) atau "[Halaman 3]" hanya
 *     tertahan satu-dua karakter, sampai ketahuan bukan penanda.
 *   - Penanda dikenali di mana pun letaknya, bukan hanya di awal baris:
 *     model bisa saja menempelkannya di ujung kalimat terakhir.
 *
 * Semua posisi yang dipotong berupa "[", "]", atau baris baru — karakter
 * ASCII — jadi pemotongan per bita aman untuk teks UTF-8.
 */
final class SourceMarkerStream
{
    /** Sudah diterima, belum diputuskan: ditampilkan atau dibuang. */
    private string $pending = '';

    /** @var list<array{text: string, closed: bool}> */
    private array $markers = [];

    /** Terima satu potongan; kembalikan bagian yang aman ditampilkan sekarang. */
    public function push(string $piece): string
    {
        $this->pending .= $piece;

        return $this->drain(false);
    }

    /**
     * Aliran selesai — normal maupun terputus.
     *
     * Yang masih tertahan pada titik ini PASTI awal penanda, utuh atau
     * terpotong; teks biasa tidak pernah tertinggal di sini. Jadi sisanya
     * dibuang, tidak ditampilkan. Penanda yang belum sempat ditutup tetap
     * dicatat supaya masih bisa dibaca (lihat SourceMarker::sources()).
     */
    public function finish(): string
    {
        return $this->drain(true);
    }

    /** @return list<array{text: string, closed: bool}> */
    public function markers(): array
    {
        return $this->markers;
    }

    private function drain(bool $final): string
    {
        $out = '';

        while ($this->pending !== '') {
            $at = strpos($this->pending, '[');

            if ($at === false) {
                $out .= $this->pending;
                $this->pending = '';

                break;
            }

            if ($at > 0) {
                $out .= substr($this->pending, 0, $at);
                $this->pending = substr($this->pending, $at);
            }

            // Mulai titik ini $this->pending diawali "[".

            if (preg_match(SourceMarker::OPENING, $this->pending)) {
                $end = $this->markerEnd($this->pending);

                if ($end === null) {
                    // Penanda sudah dimulai tetapi belum berakhir.
                    if ($final) {
                        $this->markers[] = ['text' => $this->pending, 'closed' => false];
                        $this->pending = '';
                    }

                    break;
                }

                [$length, $closed] = $end;
                $this->markers[] = ['text' => substr($this->pending, 0, $length), 'closed' => $closed];
                $this->pending = substr($this->pending, $length);

                continue;
            }

            if (preg_match(SourceMarker::PARTIAL_OPENING, $this->pending)) {
                // Masih mungkin menjadi penanda: tunggu potongan berikutnya.
                // Bila aliran sudah berakhir, ini penanda yang terpotong —
                // dibuang, bukan ditampilkan.
                if ($final) {
                    $this->pending = '';
                }

                break;
            }

            // Bukan penanda: "[" ini teks biasa.
            $out .= '[';
            $this->pending = substr($this->pending, 1);
        }

        return $out;
    }

    /**
     * Ujung penanda: sesudah "]" pertama, atau sebelum baris baru bila
     * kurung tutupnya tidak ditulis. Baris barunya sendiri bukan bagian
     * penanda dan tetap diteruskan.
     *
     * @return array{0: int, 1: bool}|null  [panjang penanda, ditutup "]"?]
     */
    private function markerEnd(string $text): ?array
    {
        $close = strpos($text, ']');
        $newline = strpos($text, "\n");

        if ($close !== false && ($newline === false || $close < $newline)) {
            return [$close + 1, true];
        }

        if ($newline !== false) {
            return [$newline, false];
        }

        return null;
    }
}
