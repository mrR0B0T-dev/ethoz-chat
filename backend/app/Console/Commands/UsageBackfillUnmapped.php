<?php

namespace App\Console\Commands;

use App\Services\Usage\Money;
use App\Services\Usage\UsageBackfill;
use Illuminate\Console\Command;

/**
 * Pindahkan riwayat "Belum Terpetakan" yang unit kerjanya kini punya alias.
 *
 * Satu-satunya perubahan riwayat yang diizinkan buku besar — lihat
 * App\Services\Usage\UsageBackfill. Aman diulang: baris yang sudah pindah
 * tidak lagi berada di "Belum Terpetakan".
 */
class UsageBackfillUnmapped extends Command
{
    protected $signature = 'chatbot:usage-backfill
        {--dry-run : Hanya hitung panggilan AI yang akan dipindahkan, tanpa memindahkannya}';

    protected $description = 'Pindahkan riwayat biaya "Belum Terpetakan" ke unit yang kini sudah dipetakan';

    public function handle(UsageBackfill $backfill): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $backfill->run($dryRun);

        foreach ($result['values'] as $value => $info) {
            $this->line(sprintf('  "%s" → %s: %d panggilan AI', $value, $info['tenant'], $info['rows']));
        }

        if ($result['skipped_closed'] > 0) {
            $this->warn("{$result['skipped_closed']} panggilan AI di bulan yang sudah ditutup tidak ikut dipindahkan. Buka kembali periodenya bila memang perlu dikoreksi.");
        }

        $this->info(sprintf(
            '%s%d panggilan AI (US$%s).',
            $dryRun ? 'Mode --dry-run — akan dipindahkan: ' : 'Dipindahkan: ',
            $result['moved'],
            Money::format($result['cost'], 4),
        ));

        return self::SUCCESS;
    }
}
