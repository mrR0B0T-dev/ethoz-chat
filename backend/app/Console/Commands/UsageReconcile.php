<?php

namespace App\Console\Commands;

use App\Services\Usage\CostReconciler;
use App\Services\Usage\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Bandingkan total buku besar dengan laporan biaya Anthropic.
 *
 * Tanpa opsi: bulan lalu dan bulan berjalan (UTC) — dijadwalkan setiap hari.
 * Tanpa ANTHROPIC_ADMIN_KEY perintah ini hanya menghitung ulang total buku
 * besar untuk faktur yang diisi manual.
 */
class UsageReconcile extends Command
{
    protected $signature = 'chatbot:usage-reconcile
        {--periode=* : Bulan (YYYY-MM); boleh diulang}';

    protected $description = 'Cocokkan total biaya catatan Ethoz Chat dengan laporan biaya Anthropic';

    public function handle(CostReconciler $reconciler): int
    {
        $now = CarbonImmutable::now('UTC');
        $periodes = $this->option('periode') ?: [$now->subMonthNoOverflow()->format('Y-m'), $now->format('Y-m')];
        $failed = false;

        foreach ($periodes as $periode) {
            if (! $reconciler->configured()) {
                $reconciler->refreshLedger($periode);
                $this->line("{$periode}: ANTHROPIC_ADMIN_KEY belum dikonfigurasi — total catatan Ethoz Chat untuk dicocokkan dengan tagihan manual sudah diperbarui.");

                continue;
            }

            try {
                $row = $reconciler->fetch($periode);
            } catch (\Throwable $e) {
                $this->error("{$periode}: {$e->getMessage()}");
                $failed = true;

                continue;
            }

            $anthropic = Money::of($row->anthropic_total_usd);
            $ledger = Money::of($row->ledger_total_usd);

            $this->info(sprintf(
                '%s: Anthropic US$%s · catatan Ethoz Chat US$%s · selisih %s',
                $periode,
                Money::format($anthropic, 4),
                Money::format($ledger, 4),
                ($pct = Money::pct(Money::sub($ledger, $anthropic), $anthropic, 2)) === null ? '—' : Money::format($pct, 2).'%',
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
