<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use App\Models\ChatbotUsagePeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SATU-SATUNYA perubahan riwayat yang diizinkan buku besar: memindahkan baris
 * "Belum Terpetakan" ke tenant yang kini dipetakan untuk unit kerjanya.
 *
 * Hanya baris di tenant "Belum Terpetakan" yang disentuh, dan hanya bila
 * ejaan unit_kerja_raw-nya SEKARANG punya alias. Baris pindah ke jalur tenant
 * itu saat backfill dijalankan (jalurnya saat panggilan tidak pernah
 * tercatat) dan ditandai backfilled_at, sehingga tidak bisa dipindah lagi.
 *
 * Bulan yang sudah ditutup dilewati: angkanya sudah dilaporkan. Buka kembali
 * periodenya lebih dulu bila memang perlu dikoreksi.
 *
 * Ringkasan ikut disesuaikan: total periode digeser persis sebesar biaya yang
 * pindah, ringkasan per pertanyaan dipindah tenantnya, dan ringkasan harian
 * hari-hari yang terdampak dibangun ulang.
 */
class UsageBackfill
{
    public function __construct(
        protected TenantResolver $tenants,
        protected UsageRollup $rollup,
    ) {}

    /** @return array{moved: int, cost: string, skipped_closed: int, values: array<string, array{tenant: string, rows: int}>, days: list<string>} */
    public function run(bool $dryRun = false, ?User $actor = null): array
    {
        $unmapped = $this->tenants->unmappedId();
        $tz = UsageFilter::tz();
        $closed = array_flip(ChatbotUsagePeriod::closedPeriodes());
        $today = CarbonImmutable::today($tz)->toDateString();

        $result = ['moved' => 0, 'cost' => Money::zero(), 'skipped_closed' => 0, 'values' => [], 'days' => []];
        $days = [];

        $values = DB::table('chatbot_usage_ledger')
            ->where('tenant_id', $unmapped)
            ->whereNotNull('unit_kerja_raw')
            ->distinct()
            ->pluck('unit_kerja_raw');

        foreach ($values as $value) {
            $target = $this->tenants->tenantFor($value);

            if ($target === null || $target === $unmapped) {
                continue;
            }

            $path = (string) $this->tenants->path($target);
            $nama = (string) ChatbotTenant::query()->whereKey($target)->value('nama');
            $moved = 0;

            DB::table('chatbot_usage_ledger')
                ->where('tenant_id', $unmapped)
                ->where('unit_kerja_raw', $value)
                ->select(['id', 'turn_id', 'created_at', 'cost_usd', 'tenant_path'])
                ->chunkById(2000, function ($rows) use (&$result, &$days, &$moved, $closed, $tz, $target, $path, $unmapped, $dryRun) {
                    $ids = [];
                    $turns = [];
                    $deltas = [];   // periode => [biaya, panggilan, jalur lama]

                    foreach ($rows as $row) {
                        $local = CarbonImmutable::parse((string) $row->created_at, 'UTC')->timezone($tz);
                        $periode = $local->format('Y-m');

                        if (isset($closed[$periode])) {
                            $result['skipped_closed']++;

                            continue;
                        }

                        $cost = Money::of($row->cost_usd);
                        $ids[] = (int) $row->id;
                        $turns[$row->turn_id] = true;
                        $days[$local->toDateString()] = true;
                        $deltas[$periode] ??= ['cost' => Money::zero(), 'calls' => 0, 'old' => (string) $row->tenant_path];
                        $deltas[$periode]['cost'] = Money::add($deltas[$periode]['cost'], $cost);
                        $deltas[$periode]['calls']++;
                        $result['cost'] = Money::add($result['cost'], $cost);
                    }

                    $moved += count($ids);

                    if ($dryRun || $ids === []) {
                        return;
                    }

                    DB::transaction(function () use ($ids, $turns, $deltas, $target, $path, $unmapped) {
                        DB::table('chatbot_usage_ledger')->whereIn('id', $ids)->update([
                            'tenant_id' => $target,
                            'tenant_path' => $path,
                            'backfilled_at' => now(),
                        ]);

                        DB::table('chatbot_usage_turns')
                            ->whereIn('turn_id', array_keys($turns))
                            ->where('tenant_id', $unmapped)
                            ->update(['tenant_id' => $target, 'tenant_path' => $path]);

                        foreach ($deltas as $periode => $delta) {
                            $this->shift($periode, $delta['old'], $unmapped, $path, $target, $delta['cost'], $delta['calls']);
                        }
                    });
                });

            if ($moved > 0) {
                $result['values'][$value] = ['tenant' => $nama, 'rows' => $moved];
                $result['moved'] += $moved;
            }
        }

        // Hari ini dibaca langsung dari buku besar; hari lampau yang sudah
        // diringkas dibangun ulang.
        $rolled = DB::table('chatbot_usage_rollup_days')->whereIn('tanggal', array_keys($days))->pluck('tanggal')
            ->map(fn ($d) => substr((string) $d, 0, 10))->all();

        if (! $dryRun) {
            foreach ($rolled as $day) {
                if ($day < $today) {
                    $this->rollup->day(CarbonImmutable::createFromFormat('!Y-m-d', $day, $tz));
                }
            }

            UsageAudit::log($actor, 'backfill', 'belum-terpetakan', [
                'baris' => $result['moved'], 'biaya_usd' => $result['cost'], 'dilewati_periode_tertutup' => $result['skipped_closed'],
            ]);
        }

        $result['days'] = array_keys($days);

        return $result;
    }

    /** Geser total periode dari rantai lama ke rantai baru, persis sebesar $cost. */
    protected function shift(string $periode, string $oldPath, int $oldTenant, string $newPath, int $newTenant, string $cost, int $calls): void
    {
        $now = now();
        $existing = fn (string $path) => array_values(array_filter(
            ChatbotTenant::idsFromPath($path),
            fn (int $id) => $this->tenants->path($id) !== null,
        ));
        $old = $existing($oldPath);
        $new = $existing($newPath);

        DB::table('chatbot_usage_period_totals')->insertOrIgnore(array_map(fn (int $id) => [
            'tenant_id' => $id, 'periode' => $periode, 'direct_cost_usd' => Money::zero(),
            'subtree_cost_usd' => Money::zero(), 'direct_calls' => 0, 'updated_at' => $now,
        ], array_values(array_unique([...$old, ...$new]))));

        $apply = function (array $ids, string $sign) use ($periode, $cost, $now) {
            if ($ids === []) {
                return;
            }

            $marks = implode(',', array_fill(0, count($ids), '?'));
            DB::update(
                "UPDATE chatbot_usage_period_totals SET subtree_cost_usd = subtree_cost_usd {$sign} CAST(? AS DECIMAL(20,10)), updated_at = ?"
                ." WHERE periode = ? AND tenant_id IN ({$marks})",
                [$cost, $now, $periode, ...$ids],
            );
        };

        $apply($old, '-');
        $apply($new, '+');

        DB::update(
            'UPDATE chatbot_usage_period_totals SET direct_cost_usd = direct_cost_usd - CAST(? AS DECIMAL(20,10)),'
            .' direct_calls = CASE WHEN direct_calls >= ? THEN direct_calls - ? ELSE 0 END WHERE periode = ? AND tenant_id = ?',
            [$cost, $calls, $calls, $periode, $oldTenant],
        );
        DB::update(
            'UPDATE chatbot_usage_period_totals SET direct_cost_usd = direct_cost_usd + CAST(? AS DECIMAL(20,10)),'
            .' direct_calls = direct_calls + ? WHERE periode = ? AND tenant_id = ?',
            [$cost, $calls, $periode, $newTenant],
        );
    }
}
