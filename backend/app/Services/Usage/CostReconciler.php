<?php

namespace App\Services\Usage;

use App\Models\ChatbotUsageReconciliation;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cocokkan TOTAL buku besar dengan angka Anthropic sendiri.
 *
 * Laporan Anthropic tidak mengenal unit kerja — yang dicocokkan hanya total
 * sebulan; atribusi tetap dari buku besar. Jendelanya bulan kalender UTC,
 * karena laporan biaya Anthropic berbasis hari UTC (bukan WIB seperti dasbor).
 *
 * Sumbernya:
 *   - otomatis: GET /v1/organizations/cost_report dengan kunci Admin API
 *     (ANTHROPIC_ADMIN_KEY) — bukan kunci Messages API, dan tidak pernah
 *     keluar dari server;
 *   - manual: total faktur bulanan yang diisi admin bila kunci Admin belum ada.
 *
 * Nilai `amount` dari Anthropic adalah string desimal dalam SEN dan dibaca
 * dengan bcmath — tidak pernah lewat float.
 */
class CostReconciler
{
    public function configured(): bool
    {
        return filled(config('services.anthropic.admin_key'));
    }

    /** Ambil total Anthropic sebulan dan simpan bersama total buku besarnya. */
    public function fetch(string $periode): ChatbotUsageReconciliation
    {
        if (! $this->configured()) {
            throw new DomainException('ANTHROPIC_ADMIN_KEY belum dikonfigurasi.');
        }

        [$start, $end] = $this->window($periode);
        $workspace = config('services.anthropic.reconcile_workspace_id');
        $cents = '0';
        $byModel = [];
        $page = null;
        $pages = 0;

        do {
            $response = Http::withHeaders([
                'x-api-key' => (string) config('services.anthropic.admin_key'),
                'anthropic-version' => '2023-06-01',
            ])->timeout(30)->get($this->url($start, $end, $workspace !== null, $page));

            if ($response->failed()) {
                throw new RuntimeException(sprintf(
                    'Laporan biaya Anthropic menolak permintaan (%d %s).',
                    $response->status(),
                    (string) ($response->json('error.message') ?? $response->json('error.type') ?? ''),
                ));
            }

            foreach ((array) $response->json('data') as $bucket) {
                foreach ((array) ($bucket['results'] ?? []) as $result) {
                    if ($workspace !== null && ($result['workspace_id'] ?? null) !== ($workspace === 'default' ? null : $workspace)) {
                        continue;
                    }

                    if (($result['currency'] ?? 'USD') !== 'USD') {
                        throw new RuntimeException('Laporan biaya Anthropic memakai mata uang selain USD.');
                    }

                    $amount = $this->decimal($result['amount'] ?? '0');
                    $cents = bcadd($cents, $amount, 10);
                    $model = (string) ($result['model'] ?? 'lainnya');
                    $byModel[$model] = bcadd($byModel[$model] ?? '0', $amount, 10);
                }
            }

            $page = $response->json('has_more') ? $response->json('next_page') : null;
        } while (is_string($page) && $page !== '' && ++$pages < 50);

        ksort($byModel);

        return $this->store($periode, ChatbotUsageReconciliation::ADMIN_API, Money::div($cents, '100'), [
            'per_model_usd' => array_map(fn ($c) => Money::div($c, '100'), $byModel),
            'workspace' => $workspace,
        ]);
    }

    /** Total faktur bulanan yang diisi admin (USD). */
    public function manual(string $periode, string $totalUsd, ?User $actor, ?string $note = null): ChatbotUsageReconciliation
    {
        $row = $this->store($periode, ChatbotUsageReconciliation::MANUAL, Money::of($this->decimal($totalUsd)), [], $actor, $note);

        UsageAudit::log($actor, 'faktur_manual', $periode, ['total_usd' => $row->anthropic_total_usd, 'catatan' => $note]);

        return $row;
    }

    /** Hitung ulang total buku besar untuk rekonsiliasi yang sudah ada (bulan berjalan). */
    public function refreshLedger(string $periode): void
    {
        [$start, $end] = $this->window($periode);

        ChatbotUsageReconciliation::query()->where('periode', $periode)
            ->update(['ledger_total_usd' => $this->ledgerTotal($start, $end)]);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} awal dan akhir bulan dalam UTC */
    public function window(string $periode): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periode)) {
            throw new DomainException('Periode harus berbentuk YYYY-MM.');
        }

        $start = CarbonImmutable::createFromFormat('!Y-m', $periode, 'UTC');

        return [$start, $start->addMonth()];
    }

    protected function store(string $periode, string $source, string $anthropicUsd, array $details, ?User $actor = null, ?string $note = null): ChatbotUsageReconciliation
    {
        [$start, $end] = $this->window($periode);

        return ChatbotUsageReconciliation::query()->updateOrCreate(['periode' => $periode, 'source' => $source], [
            'anthropic_total_usd' => $anthropicUsd,
            'ledger_total_usd' => $this->ledgerTotal($start, $end),
            'window_start' => $start,
            'window_end' => $end,
            'details' => $details,
            'note' => $note,
            'entered_by' => $actor?->getKey(),
            'fetched_at' => now(),
        ]);
    }

    /** Jumlah DECIMAL dari basis data, tanpa melewati float di MySQL. */
    protected function ledgerTotal(CarbonImmutable $start, CarbonImmutable $end): string
    {
        return Money::of(DB::table('chatbot_usage_ledger')
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $end->format('Y-m-d H:i:s'))
            ->selectRaw('SUM(cost_usd) as total')
            ->value('total'));
    }

    /**
     * group_by[] ditulis sendiri: pembangun kueri PHP menulis group_by[0],
     * bentuk yang tidak dijanjikan API.
     */
    protected function url(CarbonImmutable $start, CarbonImmutable $end, bool $byWorkspace, ?string $page): string
    {
        $query = http_build_query(array_filter([
            'starting_at' => $start->format('Y-m-d\TH:i:s\Z'),
            'ending_at' => $end->format('Y-m-d\TH:i:s\Z'),
            'bucket_width' => '1d',
            'limit' => 31,
            'page' => $page,
        ], fn ($v) => $v !== null));

        $query .= '&group_by[]=description'.($byWorkspace ? '&group_by[]=workspace_id' : '');

        return rtrim((string) config('services.anthropic.admin_base_url'), '/').'/v1/organizations/cost_report?'.$query;
    }

    /** Angka dari API harus string desimal; selain itu ditolak, bukan ditebak. */
    protected function decimal(mixed $value): string
    {
        $value = is_int($value) ? (string) $value : $value;

        if (! is_string($value) || ! preg_match('/^-?\d+(\.\d+)?$/', trim($value))) {
            throw new RuntimeException('Jumlah biaya dari Anthropic tidak berbentuk angka desimal: '.json_encode($value));
        }

        return trim($value);
    }
}
