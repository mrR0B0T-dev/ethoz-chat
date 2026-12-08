<?php

namespace App\Services\Usage;

use InvalidArgumentException;

/**
 * Aritmetika uang dengan bcmath — tidak pernah float.
 *
 * Nilai uang selalu string desimal ("0.0123456789"). Pembulatan half-up
 * (menjauhi nol) dan dilakukan di SATU tempat, round(), supaya hasil yang
 * sama selalu keluar dari hitungan yang sama.
 *
 * Satu-satunya titik float yang disentuh adalah of(): SQLite (basis data
 * pengujian) mengembalikan kolom DECIMAL sebagai REAL. MySQL mengembalikannya
 * sebagai string, jadi di produksi tidak ada konversi float sama sekali.
 */
final class Money
{
    /** Skala kolom cost_usd — DECIMAL(20,10). */
    public const SCALE = 10;

    public static function of(mixed $value, int $scale = self::SCALE): string
    {
        if ($value === null || $value === '') {
            return self::zero($scale);
        }

        if (is_float($value)) {
            $value = number_format($value, $scale, '.', '');
        }

        $value = trim((string) $value);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            if (is_numeric($value)) {   // notasi ilmiah "1.0E-5" dari SQLite
                return self::of((float) $value, $scale);
            }

            throw new InvalidArgumentException("Bukan angka uang: \"{$value}\".");
        }

        return self::round($value, $scale);
    }

    public static function zero(int $scale = self::SCALE): string
    {
        return bcadd('0', '0', $scale);
    }

    public static function add(string $a, string $b, int $scale = self::SCALE): string
    {
        return bcadd($a, $b, $scale);
    }

    public static function sub(string $a, string $b, int $scale = self::SCALE): string
    {
        return bcsub($a, $b, $scale);
    }

    /** @param iterable<string> $values */
    public static function sum(iterable $values, int $scale = self::SCALE): string
    {
        $total = self::zero($scale);

        foreach ($values as $value) {
            $total = bcadd($total, $value, $scale);
        }

        return $total;
    }

    public static function mul(string $a, string $b, int $scale = self::SCALE): string
    {
        return self::round(bcmul($a, $b, $scale + 6), $scale);
    }

    public static function div(string $a, string $b, int $scale = self::SCALE): string
    {
        if (bccomp($b, '0', 20) === 0) {
            throw new InvalidArgumentException('Pembagian uang dengan nol.');
        }

        return self::round(bcdiv($a, $b, $scale + 6), $scale);
    }

    /** Persentase $part terhadap $whole, atau null bila $whole nol. */
    public static function pct(string $part, string $whole, int $scale = 4): ?string
    {
        if (bccomp($whole, '0', 20) === 0) {
            return null;
        }

        return self::round(bcdiv(bcmul($part, '100', 20), $whole, $scale + 6), $scale);
    }

    /** Bulatkan half-up ke $scale digit desimal. */
    public static function round(string $value, int $scale): string
    {
        $negative = str_starts_with($value, '-');
        $abs = $negative ? substr($value, 1) : $value;
        $half = $scale > 0 ? '0.'.str_repeat('0', $scale).'5' : '0.5';

        // bcadd memotong (bukan membulatkan) ke $scale — dengan setengah
        // satuan terkecil ditambahkan lebih dulu, potongan itu = half-up.
        $rounded = bcadd($abs, $half, $scale);

        return $negative && bccomp($rounded, '0', $scale) !== 0 ? '-'.$rounded : $rounded;
    }

    public static function cmp(string $a, string $b, int $scale = self::SCALE): int
    {
        return bccomp($a, $b, $scale);
    }

    public static function isZero(string $value): bool
    {
        return bccomp($value, '0', self::SCALE) === 0;
    }

    /**
     * Angka untuk dibaca manusia, format Indonesia: titik pemisah ribuan,
     * koma pemisah desimal ("1.234.567,89").
     */
    public static function format(string $value, int $decimals = 2): string
    {
        $rounded = self::round($value, $decimals);
        $negative = str_starts_with($rounded, '-');
        [$int, $frac] = array_pad(explode('.', ltrim($rounded, '-'), 2), 2, '');

        $grouped = strrev(implode('.', str_split(strrev($int), 3)));

        return ($negative ? '-' : '').$grouped.($decimals > 0 ? ','.$frac : '');
    }
}
