<?php

namespace App\Services\Usage;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Tampilan angka dan tanggal untuk pembaca Indonesia.
 *
 * Uang diformat dari string desimal (Money), tidak lewat float: "US$1.234,56",
 * "Rp1.234.567". Tanggal memakai nama bulan Indonesia dan zona tampilan
 * chatbot.timezone, karena penyimpanannya UTC.
 */
final class UsageFormat
{
    /** $precise untuk biaya kecil (per pertanyaan, per panggilan). */
    public static function money(string $amount, string $currency, bool $precise = false): string
    {
        return $currency === 'IDR'
            ? 'Rp'.Money::format($amount, $precise ? 2 : 0)
            : 'US$'.Money::format($amount, $precise ? 4 : 2);
    }

    public static function number(int|string $value): string
    {
        return Money::format((string) $value, 0);
    }

    /** Token dalam ribuan/jutaan untuk ubin: "1,2 jt", "345 rb". */
    public static function compact(int|string $value): string
    {
        $value = (string) $value;

        return match (true) {
            bccomp($value, '1000000000', 0) >= 0 => Money::format(bcdiv($value, '1000000000', 4), 1).' M',
            bccomp($value, '1000000', 0) >= 0 => Money::format(bcdiv($value, '1000000', 4), 1).' jt',
            bccomp($value, '10000', 0) >= 0 => Money::format(bcdiv($value, '1000', 4), 0).' rb',
            default => self::number($value),
        };
    }

    public static function pct(?string $value, int $decimals = 1): string
    {
        return $value === null ? '—' : Money::format($value, $decimals).'%';
    }

    /** "30 Okt 2026" */
    public static function date(CarbonInterface|string|null $value, string $format = 'j M Y'): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $date = $value instanceof CarbonInterface ? $value : CarbonImmutable::parse($value, 'UTC');

        return $date->copy()->locale('id')->translatedFormat($format);
    }

    /** Waktu UTC dari basis data → "30 Okt 2026 14.05 WIB". */
    public static function datetime(CarbonInterface|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $at = ($value instanceof CarbonInterface ? $value : CarbonImmutable::parse($value, 'UTC'))
            ->copy()->timezone((string) config('chatbot.timezone'));

        return $at->locale('id')->translatedFormat('j M Y H.i').' '.$at->format('T');
    }

    /** "2026-10" → "Oktober 2026" */
    public static function periode(string $periode): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $periode)->locale('id')->translatedFormat('F Y');
    }
}
