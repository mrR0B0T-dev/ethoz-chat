<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use App\Models\ChatbotUsagePeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Tutup dan buka kembali satu bulan.
 *
 * Menutup membekukan angka per tenant bulan itu — langsung, subtree, bagian
 * biaya platform, pertanyaan, token — beserta struktur organisasinya dan kurs
 * USD→IDR-nya. Bulan yang ditutup ditampilkan dari snapshot ini, jadi angka
 * yang sudah dilaporkan tidak bergeser oleh backfill, perubahan kurs, maupun
 * perubahan struktur sesudahnya.
 *
 * Membuka kembali menghapus snapshot (angka kembali dihitung langsung) dan
 * dicatat di jejak audit bersama total yang dibuang.
 */
class PeriodCloser
{
    public function __construct(
        protected UsageReport $report,
        protected FxRates $fx,
    ) {}

    public function close(string $periode, ?User $actor): ChatbotUsagePeriod
    {
        $this->assertPeriode($periode);

        if ($periode >= CarbonImmutable::now(UsageFilter::tz())->format('Y-m')) {
            throw new DomainException('Hanya bulan yang sudah berakhir yang bisa ditutup.');
        }

        if (ChatbotUsagePeriod::query()->where('periode', $periode)->where('status', ChatbotUsagePeriod::CLOSED)->exists()) {
            throw new DomainException('Periode ini sudah ditutup.');
        }

        $rate = $this->fx->all()[$periode] ?? null;

        if ($rate === null) {
            throw new DomainException('Isi kurs USD→IDR bulan ini dulu — periode yang ditutup tidak boleh memakai kurs sementara.');
        }

        // Selalu dihitung dengan alokasi, supaya kedua tampilan tersedia.
        $figures = $this->report->tenantFigures(UsageFilter::month($periode, 'dialokasikan'));
        $tenants = ChatbotTenant::query()->whereIn('id', array_keys($figures['nodes']))->get()->keyBy('id');
        $platform = app(TenantResolver::class)->platformId();

        $period = DB::transaction(function () use ($periode, $rate, $figures, $tenants, $actor, $platform) {
            $period = ChatbotUsagePeriod::query()->updateOrCreate(['periode' => $periode], [
                'status' => ChatbotUsagePeriod::CLOSED,
                'usd_to_idr' => $rate,
                'total_cost_usd' => Money::sum($figures['scope']['direct']),
                'platform_cost_usd' => Money::sum($figures['nodes'][$platform]['direct'] ?? []),
                'closed_at' => now(),
                'closed_by' => $actor?->getKey(),
            ]);

            $period->lines()->delete();

            foreach (array_chunk($figures['nodes'], 200, preserve_keys: true) as $chunk) {
                $lines = [];

                foreach ($chunk as $id => $n) {
                    $tenant = $tenants[$id] ?? null;

                    if ($tenant === null) {
                        continue;
                    }

                    $lines[] = [
                        'period_id' => $period->id,
                        'tenant_id' => $id,
                        'kode' => $tenant->kode,
                        'nama' => $tenant->nama,
                        'tipe' => $tenant->tipe,
                        'parent_id' => $tenant->parent_id,
                        'path' => $tenant->path,
                        'direct_cost_usd' => Money::sum($n['direct']),
                        'subtree_cost_usd' => Money::sum($n['subtree']),
                        'allocated_usd' => Money::sum($n['alloc']),
                        'allocated_subtree_usd' => Money::sum($n['alloc_subtree']),
                        'cache_savings_usd' => Money::sum($n['savings']),
                        'calls' => $n['calls'],
                        'subtree_calls' => $n['subtree_calls'],
                        'questions' => $n['questions'],
                        'subtree_questions' => $n['subtree_questions'],
                        'input_tokens' => $n['input'],
                        'output_tokens' => $n['output'],
                        'cache_write_tokens' => $n['cache_write'],
                        'cache_read_tokens' => $n['cache_read'],
                    ];
                }

                if ($lines !== []) {
                    DB::table('chatbot_usage_period_lines')->insert($lines);
                }
            }

            return $period;
        });

        UsageAudit::log($actor, 'tutup_periode', $periode, [
            'total_usd' => $period->total_cost_usd,
            'kurs' => $rate,
            'tenant' => count($figures['nodes']),
        ]);

        return $period->fresh();
    }

    public function reopen(string $periode, ?User $actor, ?string $reason = null): ChatbotUsagePeriod
    {
        $this->assertPeriode($periode);

        $period = ChatbotUsagePeriod::query()->where('periode', $periode)->where('status', ChatbotUsagePeriod::CLOSED)->first();

        if ($period === null) {
            throw new DomainException('Periode ini tidak sedang ditutup.');
        }

        $before = [
            'total_usd' => $period->total_cost_usd,
            'kurs' => $period->usd_to_idr,
            'ditutup' => $period->closed_at?->toIso8601String(),
            'alasan' => $reason,
        ];

        DB::transaction(function () use ($period, $actor) {
            $period->lines()->delete();
            $period->update([
                'status' => ChatbotUsagePeriod::OPEN,
                'reopened_at' => now(),
                'reopened_by' => $actor?->getKey(),
            ]);
        });

        UsageAudit::log($actor, 'buka_periode', $periode, $before);

        return $period->fresh();
    }

    private function assertPeriode(string $periode): void
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periode)) {
            throw new DomainException('Periode harus berbentuk YYYY-MM.');
        }
    }
}
