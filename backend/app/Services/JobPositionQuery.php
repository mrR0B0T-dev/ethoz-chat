<?php

namespace App\Services;

use App\Models\ChatbotJobPosition;
use Illuminate\Support\Collection;

/**
 * Pertanyaan tentang jabatan yang TIDAK bisa dijawab pencarian teks.
 *
 * Pencarian FULLTEXT mengambil lima entri paling cocok; "siapa saja pejabat di
 * unit Finance?" jawabannya tersebar di 21 entri, dan "ada berapa posisi Group
 * Head?" tidak ada di entri mana pun — itu hasil hitungan. Di sinilah
 * pertanyaan semacam itu dijawab dengan SQL biasa.
 *
 * ── Kenapa pencocokannya tidak bisa sama persis ──────────────────────────
 *
 * Dokumen menulis jabatan atasan dalam bentuk SINGKATAN, di dalam kurung, di
 * belakang nama orangnya:
 *
 *     Nama jabatan    : Department Head Corporate Finance
 *     Atasan langsung : Rini H. Maharani (Group Head Finance & Accounting)
 *                        └ orangnya       └ jabatannya, disingkat & pakai "&"
 *
 * Sedangkan jabatan itu sendiri tercatat sebagai "Group Head Finance And
 * Accounting". Membandingkan apa adanya tidak akan pernah cocok: "DH" vs
 * "Department Head", "&" vs "And". Karena itu kedua sisi dinormalkan lebih
 * dulu — lihat normalize().
 *
 * ── Ukuran ───────────────────────────────────────────────────────────────
 *
 * Tabelnya ratusan baris pendek (±426), jadi pencocokan yang tidak bisa
 * dinyatakan sebagai SQL dikerjakan di PHP atas seluruh tabel. Itu masih
 * jauh lebih murah daripada satu panggilan model; bila kelak tumbuh menjadi
 * puluhan ribu baris, kolom ternormalisasi perlu disimpan di tabelnya.
 */
class JobPositionQuery
{
    /**
     * Singkatan jabatan yang dipakai dokumen pada baris "Atasan langsung".
     * Ditulis sebagai kata utuh, jadi "DH Corporate Finance" mengembang dan
     * "DHARMA" tidak ikut berubah.
     *
     * @var array<string, string>
     */
    public const ABBREVIATIONS = [
        'gh' => 'group head',
        'dh' => 'department head',
        'sh' => 'section head',
        'sevp' => 'senior executive vice president',
        'dir' => 'direktur',

        // Ejaan lain untuk kata yang SAMA, sebagaimana tertulis di dokumen:
        // "Dept. Head. Outsourcing Business" dan "Departement Head Corporate
        // Secretary" (salah ketik pada dokumen sumber) menunjuk jabatan yang
        // juga ditulis "DH ..." di tempat lain.
        'dept' => 'department',
        'departement' => 'department',
    ];

    /** Jabatan pada satu unit kerja. */
    public function byUnit(string $unit): Collection
    {
        if ($this->normalize($unit) === '') {
            return collect();
        }

        return $this->summaries(
            $this->rows()->filter(fn ($p) => $this->sameName((string) $p->unit_kerja, $unit))
        );
    }

    /**
     * Jabatan menurut namanya.
     *
     * Dicocokkan bertingkat: yang persis sama lebih dulu; bila tidak ada,
     * barulah nama yang MEMUAT seluruh kata yang ditanyakan ikut — "staff
     * tax" membawa "Staff Tax (PPh)" dan "Staff Tax (PPN)", sedangkan
     * "tax" sendirian tidak membawa seluruh jabatan yang kebetulan
     * menyebut pajak.
     */
    public function byName(string $namaJabatan): Collection
    {
        $wanted = $this->normalize($namaJabatan);

        if ($wanted === '') {
            return collect();
        }

        $exact = $this->rows()->filter(fn ($p) => $this->sameName((string) $p->nama_jabatan, $namaJabatan));

        if ($exact->isNotEmpty()) {
            return $this->summaries($exact);
        }

        $tokens = explode(' ', $wanted);

        return $this->summaries(
            $this->rows()
                ->filter(function ($p) use ($tokens) {
                    $name = ' '.$this->normalize((string) $p->nama_jabatan).' ';

                    foreach ($tokens as $token) {
                        if (! str_contains($name, ' '.$token.' ')) {
                            return false;
                        }
                    }

                    return true;
                })
                // Nama terpendek lebih dulu: paling dekat dengan yang ditanya.
                ->sortBy(fn ($p) => mb_strlen((string) $p->nama_jabatan))
        );
    }

    /** Jabatan yang atasan langsungnya adalah jabatan ini. */
    public function subordinatesOf(string $namaJabatan): Collection
    {
        if ($this->normalize($namaJabatan) === '') {
            return collect();
        }

        return $this->summaries(
            $this->rows()->filter(function ($p) use ($namaJabatan) {
                foreach ($this->supervisorPositions($p->atasan_langsung) as $supervisor) {
                    if ($this->sameName($supervisor, $namaJabatan)) {
                        return true;
                    }
                }

                return false;
            })
        );
    }

    /**
     * Atasan langsung sebuah jabatan, APA ADANYA seperti tertulis di dokumen
     * ("Abdul Basit (Senior Executive Vice President)").
     *
     * Nama jabatan yang sama bisa dipakai beberapa unit sekaligus — "Staff
     * Finance" ada 14 — dan atasannya bisa berbeda-beda. Yang dikembalikan
     * adalah atasan pada entri pertama; pemanggil yang butuh gambaran utuh
     * memakai byName() lalu membaca kolom atasan_langsung tiap barisnya.
     */
    public function supervisorOf(string $namaJabatan): ?string
    {
        if ($this->normalize($namaJabatan) === '') {
            return null;
        }

        $match = $this->rows()
            ->first(fn ($p) => $p->atasan_langsung !== null
                && $this->sameName((string) $p->nama_jabatan, $namaJabatan));

        return $match?->atasan_langsung;
    }

    /**
     * Jumlah jabatan per unit kerja, terbanyak lebih dulu.
     *
     * @return Collection<int, array{unit_kerja:?string, count:int}>
     */
    public function countByUnit(): Collection
    {
        return ChatbotJobPosition::query()
            ->selectRaw('unit_kerja')
            ->selectRaw('COUNT(*) as jumlah')
            ->groupBy('unit_kerja')
            ->orderByDesc('jumlah')
            ->orderBy('unit_kerja')
            ->get()
            ->map(fn ($row) => [
                'unit_kerja' => $row->unit_kerja,
                'count' => (int) $row->jumlah,
            ]);
    }

    /**
     * Jabatan-jabatan atasan dari sebuah baris "Atasan langsung".
     *
     * Bentuk lazimnya "Nama Orang (Jabatan)", dan yang menelusuri garis
     * pelaporan adalah bagian dalam kurung. Dua hal membuatnya tidak sesepele
     * mengambil kurung terakhir:
     *
     *   - kurung bisa BERSARANG — "(SH Finance-1 (Account Payable))" harus
     *     terbaca utuh, bukan terpotong di kurung dalam;
     *   - satu orang bisa disebut dengan DUA jabatan sekaligus — "Yandra
     *     Nelfri (Deputy GH Building Management) (GH Building Management)".
     *     Keduanya sah sebagai atasan, jadi keduanya dikembalikan.
     *
     * Nilai tanpa kurung dipakai apa adanya: sebagian dokumen menulis
     * jabatannya langsung tanpa nama orang.
     *
     * @return list<string>
     */
    protected function supervisorPositions(?string $atasan): array
    {
        if ($atasan === null || trim($atasan) === '') {
            return [];
        }

        $groups = $this->parentheticals($atasan);

        return $groups === [] ? [trim($atasan)] : $groups;
    }

    /**
     * Isi setiap kurung TINGKAT TERATAS, kurung di dalamnya dibiarkan utuh.
     *
     * Ditelusuri karakter demi karakter, bukan dengan regex: pola rakus
     * menyatukan dua kurung terpisah menjadi satu ("Deputy GH Building
     * Management) (GH Building Management"), dan pola tidak-rakus memotong
     * kurung bersarang di tempat yang salah. Kurung selalu ASCII, jadi
     * penelusuran per bita aman untuk teks UTF-8.
     *
     * @return list<string>
     */
    protected function parentheticals(string $value): array
    {
        $out = [];
        $depth = 0;
        $start = 0;

        for ($i = 0, $len = strlen($value); $i < $len; $i++) {
            if ($value[$i] === '(') {
                if ($depth === 0) {
                    $start = $i + 1;
                }
                $depth++;

                continue;
            }

            if ($value[$i] === ')' && $depth > 0 && --$depth === 0) {
                $piece = trim(substr($value, $start, $i - $start));

                if ($piece !== '') {
                    $out[] = $piece;
                }
            }
        }

        return $out;
    }

    /**
     * Dua nama menunjuk hal yang sama?
     *
     * Dibandingkan dengan DAN tanpa keterangan dalam kurung di ujungnya,
     * karena dokumen tidak konsisten menuliskannya: jabatannya tercatat
     * "Senior Executive Vice President (SEVP)" sedangkan baris atasan pada
     * bawahannya menulis "Senior Executive Vice President" saja.
     */
    protected function sameName(string $a, string $b): bool
    {
        return array_intersect($this->nameVariants($a), $this->nameVariants($b)) !== [];
    }

    /**
     * Bentuk banding sebuah nama: utuh, dan tanpa keterangan dalam kurung.
     *
     * @return list<string>
     */
    protected function nameVariants(string $name): array
    {
        $full = $this->normalize($name);

        if ($full === '') {
            return [];
        }

        $bare = $this->normalize(
            (string) preg_replace('/\s*\((?:[^()]|\([^()]*\))*\)\s*$/u', '', $name)
        );

        return $bare === '' || $bare === $full ? [$full] : [$full, $bare];
    }

    /**
     * Bentuk baku sebuah nama untuk dibandingkan: huruf kecil, tanpa tanda
     * baca, "&" menjadi "and", dan singkatan jabatan dikembangkan.
     */
    protected function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = str_replace('&', ' and ', $value);
        $value = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);

        $tokens = array_values(array_filter(explode(' ', $value), fn ($t) => $t !== ''));

        foreach ($tokens as $i => $token) {
            if (isset(self::ABBREVIATIONS[$token])) {
                $tokens[$i] = self::ABBREVIATIONS[$token];

                continue;
            }

            /*
             | Tunggal/jamak disamakan: dokumen menulis jabatan yang sama
             | sebagai "Section Head Building Operations" di satu tempat dan
             | "SH Building Operation" di tempat lain.
             |
             | Pemenggalannya kasar dan sengaja: karena diterapkan pada KEDUA
             | sisi perbandingan, bentuk yang dihasilkan tidak perlu benar
             | secara tata bahasa — cukup sama untuk kata yang sama.
             */
            if (mb_strlen($token) >= 5 && str_ends_with($token, 's')) {
                $tokens[$i] = mb_substr($token, 0, -1);
            }
        }

        return implode(' ', $tokens);
    }

    /**
     * Seluruh baris jabatan.
     *
     * Dimuat ulang pada setiap pemanggilan, bukan disimpan di properti:
     * pemecah berkas membaca tabel ini tepat setelah menulisinya, dan hasil
     * yang basi di sana jauh lebih mahal daripada satu kueri ratusan baris
     * pendek yang memang murah.
     *
     * @return Collection<int, ChatbotJobPosition>
     */
    protected function rows(): Collection
    {
        return ChatbotJobPosition::query()->orderBy('id')->get();
    }

    /**
     * @param  Collection<int, ChatbotJobPosition>  $rows
     * @return Collection<int, array{nama_jabatan:string, pemilik:?string, unit_kerja:?string, atasan_langsung:?string, knowledge_id:int}>
     */
    protected function summaries(Collection $rows): Collection
    {
        return $rows->map(fn (ChatbotJobPosition $p) => $p->toSummary())->values();
    }
}
