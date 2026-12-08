<?php

namespace App\Console\Commands;

use App\Services\Usage\BudgetAlerts;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\Money;
use App\Services\Usage\UsageFilter;
use App\Services\Usage\UsageRollup;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Bangun ringkasan harian biaya dari buku besar — aman diulang untuk rentang
 * mana pun. Tanpa opsi: kemarin (dijadwalkan setiap malam, lihat
 * routes/console.php).
 *
 * Hari ini tidak pernah diringkas — dasbor membacanya dari buku besar.
 */
class UsageRollupCommand extends Command
{
    protected $signature = 'chatbot:usage-rollup
        {--from= : Tanggal awal (YYYY-MM-DD, WIB)}
        {--to= : Tanggal akhir (YYYY-MM-DD, WIB); paling lambat kemarin}
        {--verify-totals : Bandingkan total periode dengan catatan biaya}
        {--repair-totals : Timpa total periode yang menyimpang (jalankan saat sepi)}';

    protected $description = 'Bangun ringkasan harian biaya Ethoz Chat dari catatan biaya';

    public function handle(UsageRollup $rollup, BudgetAlerts $alerts): int
    {
        $tz = UsageFilter::tz();
        $yesterday = CarbonImmutable::today($tz)->subDay();

        $from = $this->date('from') ?? $yesterday;
        $to = $this->date('to') ?? ($this->option('from') ? $yesterday : $from);

        if ($to->gt($yesterday)) {
            $to = $yesterday;
        }

        if ($from->gt($to)) {
            $this->error('Rentang kosong: --from harus sebelum --to, dan paling lambat kemarin.');

            return self::FAILURE;
        }

        $months = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $r = $rollup->day($day);
            $months[$day->format('Y-m')] = true;
            $this->line(sprintf('  %s: %d panggilan AI, %d pertanyaan, US$%s', $r['tanggal'], $r['calls'], $r['turns'], Money::format($r['cost'], 4)));
        }

        // Bulan berjalan selalu diperiksa: dialah yang dibaca pemeriksaan anggaran.
        $current = BudgetGuard::periode(now());
        $check = $this->option('verify-totals') || $this->option('repair-totals') ? array_keys($months + [$current => true]) : [$current];

        foreach ($check as $periode) {
            $drift = $rollup->verifyTotals($periode, (bool) $this->option('repair-totals'));

            if ($drift === []) {
                continue;
            }

            Log::warning('Biaya: total periode menyimpang dari catatan biaya.', ['periode' => $periode, 'selisih' => count($drift)]);
            $this->warn(sprintf(
                '%s: %d total periode menyimpang dari catatan biaya%s.',
                $periode,
                count($drift),
                $this->option('repair-totals') ? ' — sudah diperbaiki' : ' — jalankan dengan --repair-totals saat sepi',
            ));
        }

        $retried = $alerts->retryPending($current);

        if ($retried > 0) {
            $this->line("Peringatan anggaran yang tertunda terkirim: {$retried}.");
        }

        $this->info('Ringkasan selesai.');

        return self::SUCCESS;
    }

    private function date(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, UsageFilter::tz());
    }
}
