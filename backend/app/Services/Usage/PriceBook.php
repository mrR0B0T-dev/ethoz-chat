<?php

namespace App\Services\Usage;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tarif yang berlaku untuk sebuah model pada sebuah waktu, dan biaya
 * panggilan menurut tarif itu.
 *
 * Biaya dihitung SEKALI, saat baris buku besar ditulis, lalu disimpan
 * bersama price_id-nya. Perubahan tarif tidak pernah menghitung ulang
 * riwayat: versi baru hanya berlaku untuk panggilan sejak effective_from.
 *
 * Semua hitungan bcmath. Token × tarif (6 desimal) eksak; pembagian per
 * sejuta token menambah 6 desimal, lalu dibulatkan sekali ke 10 desimal.
 */
class PriceBook
{
    public const CACHE_KEY = 'chatbot.usage.prices';

    /** @var list<array<string, mixed>>|null */
    private ?array $rows = null;

    /**
     * Versi tarif terbaru dengan effective_from ≤ $at.
     *
     * ID bertanggal ("claude-haiku-4-5-20251001") memakai tarif baris tanpa
     * tanggalnya bila tidak punya baris sendiri — keduanya model yang sama.
     *
     * @return array{id: int, model: string, effective_from: string, base: array<string, string>, tier: ?array<string, string>, threshold: ?int}|null
     */
    public function find(string $model, CarbonInterface $at): ?array
    {
        $moment = $at->copy()->utc()->format('Y-m-d H:i:s');

        foreach (array_unique([$model, $this->undated($model)]) as $name) {
            $found = null;

            foreach ($this->rows() as $row) {
                if ($row['model'] === $name && $row['effective_from'] <= $moment
                    && ($found === null || $row['effective_from'] > $found['effective_from'])) {
                    $found = $row;
                }
            }

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    public function undated(string $model): string
    {
        return (string) preg_replace('/-\d{8}$/', '', $model);
    }

    /**
     * Biaya satu panggilan dan penghematan cache-nya.
     *
     * Penghematan = token cache (tulis + baca) dihargai tarif input penuh,
     * dikurangi harga yang benar-benar dibayar untuknya. Bisa negatif: tulis
     * cache lebih mahal dari input biasa, dan rugi bila tidak pernah dibaca.
     *
     * Di atas ambang jenjang (panjang prompt termasuk cache), SEMUA kategori
     * memakai tarif jenjang — begitulah harga resmi Haiku 5.5.
     *
     * @param  array{base: array<string, string>, tier: ?array<string, string>, threshold: ?int}  $price
     * @return array{cost: string, savings: string, tier: bool}
     */
    public function cost(array $price, TokenUsage $usage): array
    {
        $tier = $price['tier'] !== null && $price['threshold'] !== null && $usage->promptTokens() > $price['threshold'];
        $r = $tier ? $price['tier'] : $price['base'];

        $parts = [
            [$usage->input, $r['input']],
            [$usage->output, $r['output']],
            [$usage->cacheWrite5m, $r['write_5m']],
            [$usage->cacheWrite1h, $r['write_1h']],
            [$usage->cacheRead, $r['read']],
        ];

        $micro = '0';

        foreach ($parts as [$tokens, $rate]) {
            $micro = bcadd($micro, bcmul((string) $tokens, $rate, 6), 6);
        }

        $cachedTokens = $usage->cacheWrite() + $usage->cacheRead;
        $atFullPrice = bcmul((string) $cachedTokens, $r['input'], 6);
        $paidForCache = bcadd(
            bcadd(bcmul((string) $usage->cacheWrite5m, $r['write_5m'], 6), bcmul((string) $usage->cacheWrite1h, $r['write_1h'], 6), 6),
            bcmul((string) $usage->cacheRead, $r['read'], 6),
            6,
        );

        return [
            'cost' => Money::div($micro, '1000000'),
            'savings' => Money::div(bcsub($atFullPrice, $paidForCache, 6), '1000000'),
            'tier' => $tier,
        ];
    }

    public static function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @return list<array<string, mixed>> */
    protected function rows(): array
    {
        return $this->rows ??= Cache::remember(self::CACHE_KEY, 600, fn () => DB::table('chatbot_model_prices')
            ->orderBy('model')->orderBy('effective_from')
            ->get()
            ->map(function ($p) {
                $base = $this->rates($p, '');

                return [
                    'id' => (int) $p->id,
                    'model' => (string) $p->model,
                    'effective_from' => substr((string) $p->effective_from, 0, 19),
                    'base' => $base,
                    'tier' => $p->tier_threshold_tokens === null ? null : $this->rates($p, 'tier_', $base),
                    'threshold' => $p->tier_threshold_tokens === null ? null : (int) $p->tier_threshold_tokens,
                ];
            })
            ->all());
    }

    /**
     * Satu set tarif. Kolom jenjang yang dibiarkan kosong memakai tarif
     * dasarnya ($fallback).
     *
     * @param  array<string, string>|null  $fallback
     * @return array{input: string, output: string, write_5m: string, write_1h: string, read: string}
     */
    private function rates(object $p, string $prefix, ?array $fallback = null): array
    {
        $columns = [
            'input' => 'input_per_mtok',
            'output' => 'output_per_mtok',
            'write_5m' => 'cache_write_5m_per_mtok',
            'write_1h' => 'cache_write_1h_per_mtok',
            'read' => 'cache_read_per_mtok',
        ];

        $rates = [];

        foreach ($columns as $key => $column) {
            $value = $p->{$prefix.$column} ?? null;
            $rates[$key] = $value === null ? ($fallback[$key] ?? Money::zero(6)) : Money::of($value, 6);
        }

        return $rates;
    }
}
