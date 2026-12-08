<?php

namespace App\Services\Usage;

/**
 * Untuk apa sebuah panggilan Messages API dilakukan.
 *
 * Kolom `purpose` di buku besar sengaja string, bukan ENUM basis data:
 * tujuan baru cukup ditambahkan di sini.
 */
enum UsagePurpose: string
{
    /** Jawaban untuk pegawai (putaran terakhir). */
    case Jawaban = 'jawaban';

    /** Satu putaran tool-use pada model penjawab. */
    case ToolRound = 'tool_round';

    /** Pemeringkatan ulang hasil pencarian dengan model murah. */
    case Rerank = 'rerank';

    /** Penulisan ulang pertanyaan lanjutan menjadi kueri (FollowUpResolver). */
    case Rewrite = 'rewrite';

    /** Pengelompokan celah pengetahuan terjadwal — tanpa pegawai. */
    case Clustering = 'clustering';

    case Lainnya = 'lainnya';

    /**
     * Nama yang dibaca HC di dasbor biaya — istilah yang sudah dipakai
     * produk ("penulisan ulang pertanyaan", "celah pengetahuan"), bukan
     * istilah teknis model.
     */
    public function label(): string
    {
        return match ($this) {
            self::Jawaban => 'Jawaban',
            self::ToolRound => 'Pemanggilan alat',
            self::Rerank => 'Pemeringkatan dokumen',
            self::Rewrite => 'Penulisan ulang pertanyaan',
            self::Clustering => 'Pengelompokan celah pengetahuan',
            self::Lainnya => 'Lainnya',
        };
    }

    /** Panggilan model penjawab — yang dialihkan pada anggaran mode downgrade. */
    public function answers(): bool
    {
        return $this === self::Jawaban || $this === self::ToolRound;
    }

    public static function labelFor(string $value): string
    {
        return self::tryFrom($value)?->label() ?? $value;
    }
}
