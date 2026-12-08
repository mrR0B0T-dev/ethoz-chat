<?php

namespace App\Services\Usage;

use App\Models\ChatbotUsagePeriod;
use Illuminate\Support\Facades\DB;

/**
 * Kurs USD→IDR untuk menampilkan biaya dalam rupiah.
 *
 * Biaya selalu DISIMPAN dalam USD. Rupiah hanya tampilan: setiap bulan
 * dikonversi dengan kurs bulan itu sendiri. Bulan tanpa kurs memakai kurs
 * terbaru yang ada dan angkanya ditandai SEMENTARA.
 *
 * Bulan yang sudah ditutup selalu memakai kurs yang dibekukan saat ditutup —
 * mengubah tabel kurs sesudahnya tidak menggeser angka yang sudah dilaporkan.
 */
class FxRates
{
    /** @var array<string, string>|null periode => kurs */
    private ?array $rates = null;

    /** @var array<string, string>|null periode tertutup => kurs beku */
    private ?array $frozen = null;

    /** @return array{rate: ?string, provisional: bool, source: ?string} */
    public function rate(string $periode): array
    {
        $frozen = $this->frozen();

        if (isset($frozen[$periode])) {
            return ['rate' => $frozen[$periode], 'provisional' => false, 'source' => $periode];
        }

        $rates = $this->all();

        if (isset($rates[$periode])) {
            return ['rate' => $rates[$periode], 'provisional' => false, 'source' => $periode];
        }

        if ($rates === []) {
            return ['rate' => null, 'provisional' => true, 'source' => null];
        }

        $latest = array_key_last($rates);

        return ['rate' => $rates[$latest], 'provisional' => true, 'source' => $latest];
    }

    public function any(): bool
    {
        return $this->all() !== [] || $this->frozen() !== [];
    }

    /** @return array<string, string> diurutkan menurut periode */
    public function all(): array
    {
        return $this->rates ??= DB::table('chatbot_fx_rates')->orderBy('periode')->pluck('usd_to_idr', 'periode')
            ->map(fn ($rate) => Money::of($rate, 4))->all();
    }

    /** @return array<string, string> */
    protected function frozen(): array
    {
        return $this->frozen ??= DB::table('chatbot_usage_periods')
            ->where('status', ChatbotUsagePeriod::CLOSED)
            ->whereNotNull('usd_to_idr')
            ->pluck('usd_to_idr', 'periode')
            ->map(fn ($rate) => Money::of($rate, 4))->all();
    }
}
