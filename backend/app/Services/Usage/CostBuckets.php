<?php

namespace App\Services\Usage;

/**
 * Ember geometris biaya per pertanyaan — sebaran untuk p95 dan pertanyaan
 * termahal tanpa memindai seluruh chatbot_usage_turns.
 *
 * Ember 0 = [0, US$0,0000001); ember berikutnya masing-masing 25% lebih lebar
 * dari sebelumnya, sampai US$10.000 (ember terakhir terbuka ke atas). Batasnya
 * string desimal yang dihitung bcmath, dan pengelompokan memakai bccomp —
 * persis sama dengan perbandingan DECIMAL di basis data, sehingga hitungan
 * ember dan kueri rentang biaya tidak pernah selisih satu baris.
 */
final class CostBuckets
{
    private const FIRST = '0.0000001000';

    private const RATIO = '1.25';

    private const LAST = '10000';

    /** @var list<string>|null batas bawah setiap ember */
    private static ?array $bounds = null;

    /** @return list<string> */
    public static function bounds(): array
    {
        if (self::$bounds !== null) {
            return self::$bounds;
        }

        $bounds = [Money::zero()];

        for ($b = self::FIRST; bccomp($b, self::LAST, Money::SCALE) <= 0; $b = Money::round(bcmul($b, self::RATIO, 14), Money::SCALE)) {
            $bounds[] = $b;
        }

        return self::$bounds = $bounds;
    }

    /** Ember sebuah biaya: indeks batas bawah terbesar yang ≤ biayanya. */
    public static function of(string $cost): int
    {
        $bounds = self::bounds();
        $low = 0;
        $high = count($bounds) - 1;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);

            if (bccomp($bounds[$mid], $cost, Money::SCALE) <= 0) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return $low;
    }

    public static function lower(int $bucket): string
    {
        return self::bounds()[$bucket];
    }

    /** Batas atas (eksklusif), atau null untuk ember terakhir. */
    public static function upper(int $bucket): ?string
    {
        return self::bounds()[$bucket + 1] ?? null;
    }
}
