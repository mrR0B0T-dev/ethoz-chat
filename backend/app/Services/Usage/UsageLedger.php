<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Penulis buku besar pemakaian: satu baris per panggilan Messages API.
 *
 * Urutannya disengaja:
 *   1. Baris buku besar ditulis sendirian (tanpa transaksi). Ia sumber
 *      kebenaran — gagal memperbarui ringkasan tidak boleh ikut
 *      membatalkannya, karena baris yang hilang tidak bisa dihitung ulang.
 *   2. Ringkasan berjalan diperbarui: chatbot_usage_turns (per pertanyaan)
 *      dan chatbot_usage_period_totals (per tenant per bulan, langsung dan
 *      subtree). Keduanya turunan — chatbot:usage-rollup bisa membangunnya
 *      ulang dari buku besar.
 *   3. Ambang anggaran diperiksa (BudgetAlerts).
 *
 * Tidak ada pengecualian yang lolos keluar dari record(): kegagalan apa pun
 * dicatat di log dan jawaban pegawai tetap berjalan. AnthropicClient
 * membungkusnya sekali lagi.
 *
 * Jangan panggil AnthropicClient di dalam transaksi basis data: baris buku
 * besar akan ikut hilang bila transaksinya dibatalkan.
 */
class UsageLedger
{
    /** @var array<string, true> model tanpa tarif yang sudah diperingatkan di proses ini */
    private static array $warnedUnpriced = [];

    public function __construct(
        protected TenantResolver $tenants,
        protected PriceBook $prices,
        protected BudgetAlerts $alerts,
    ) {}

    /** @return int|null id baris buku besar, atau null bila gagal ditulis */
    public function record(CallContext $context, CallResult $result): ?int
    {
        try {
            $tenant = $this->tenants->resolve($context->user);
            $price = $this->prices->find($result->model, $result->startedAt);
            $money = $price === null
                ? ['cost' => Money::zero(), 'savings' => Money::zero()]
                : $this->prices->cost($price, $result->usage);

            $row = [
                'turn_id' => $context->turnId,
                'purpose' => $context->purpose->value,
                'model' => mb_substr($result->model !== '' ? $result->model : 'tidak-diketahui', 0, 100),
                'is_downgraded' => $result->downgraded,
                'user_id' => $context->user?->getKey(),
                'conversation_id' => $context->conversationId,
                'message_id' => $context->messageId,
                'tenant_id' => $tenant->id,
                'tenant_path' => $tenant->path,
                'unit_kerja_raw' => $tenant->unitKerjaRaw,
                'input_tokens' => $result->usage->input,
                'output_tokens' => $result->usage->output,
                'cache_write_tokens' => $result->usage->cacheWrite(),
                'cache_write_5m_tokens' => $result->usage->cacheWrite5m,
                'cache_write_1h_tokens' => $result->usage->cacheWrite1h,
                'cache_read_tokens' => $result->usage->cacheRead,
                'cost_usd' => $money['cost'],
                'cache_savings_usd' => $money['savings'],
                'price_id' => $price['id'] ?? null,
                'latency_ms' => $result->latencyMs,
                'is_error' => $result->isError,
                'http_status' => $result->httpStatus,
                'error_type' => $result->errorType === null ? null : mb_substr($result->errorType, 0, 60),
                'request_id' => $result->requestId === null ? null : mb_substr($result->requestId, 0, 100),
                'created_at' => $result->startedAt->utc()->format('Y-m-d H:i:s'),
            ];

            $id = (int) DB::table('chatbot_usage_ledger')->insertGetId($row);
        } catch (\Throwable $e) {
            Log::error('Biaya: panggilan Anthropic gagal masuk catatan biaya.', [
                'error' => $e->getMessage(),
                'turn_id' => $context->turnId,
                'purpose' => $context->purpose->value,
                'model' => $result->model,
            ]);

            return null;
        }

        if ($price === null && ! isset(self::$warnedUnpriced[$row['model']])) {
            self::$warnedUnpriced[$row['model']] = true;
            Log::warning('Biaya: model tanpa tarif, panggilannya dicatat dengan biaya 0.', ['model' => $row['model']]);
        }

        $this->aggregate($row);

        return $id;
    }

    /** Ringkasan berjalan — masing-masing dijaga sendiri, tidak ada yang melempar. */
    protected function aggregate(array $row): void
    {
        $at = $row['created_at'];
        $local = CarbonImmutable::parse($at, 'UTC')->timezone((string) config('chatbot.timezone'));
        $periode = $local->format('Y-m');

        // Leluhur menurut jalur yang DIBEKUKAN, terbatas pada tenant yang masih
        // ada (unit yang punya riwayat tidak bisa dihapus — lihat
        // ChatbotTenant::deletionBlocker() — tetapi jangan dijadikan syarat).
        $chain = array_values(array_filter(
            ChatbotTenant::idsFromPath($row['tenant_path']),
            fn (int $id) => $this->tenants->path($id) !== null,
        ));

        try {
            $this->bumpTurn($row, $local->toDateString());
        } catch (\Throwable $e) {
            Log::error('Biaya: ringkasan per pertanyaan gagal diperbarui.', ['error' => $e->getMessage(), 'turn_id' => $row['turn_id']]);
        }

        try {
            $this->bumpPeriod($row, $periode, $chain);
        } catch (\Throwable $e) {
            Log::error('Biaya: total periode gagal diperbarui — jalankan chatbot:usage-rollup --verify-totals.', [
                'error' => $e->getMessage(), 'tenant_id' => $row['tenant_id'], 'periode' => $periode,
            ]);
        }

        try {
            $this->alerts->check($chain, $periode);
        } catch (\Throwable $e) {
            Log::error('Biaya: pemeriksaan ambang anggaran gagal.', ['error' => $e->getMessage(), 'periode' => $periode]);
        }
    }

    /**
     * Tambahkan panggilan ini ke ringkasan pertanyaannya.
     *
     * Baris dibuat oleh panggilan PERTAMA pertanyaan itu — tenant, tanggal,
     * dan pegawainya ikut dari sana — lalu setiap panggilan berikutnya
     * menambah angkanya. Penjumlahan uang dilakukan basis data dalam DECIMAL
     * (CAST), bukan dikonversi ke float.
     */
    protected function bumpTurn(array $row, string $tanggal): void
    {
        DB::table('chatbot_usage_turns')->insertOrIgnore([
            'turn_id' => $row['turn_id'],
            'tanggal' => $tanggal,
            'tenant_id' => $row['tenant_id'],
            'tenant_path' => $row['tenant_path'],
            'user_id' => $row['user_id'],
            'calls' => 0,
            'error_calls' => 0,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cache_write_tokens' => 0,
            'cache_read_tokens' => 0,
            'cost_usd' => Money::zero(),
            'started_at' => $row['created_at'],
            'last_call_at' => $row['created_at'],
        ]);

        DB::update(
            'UPDATE chatbot_usage_turns SET calls = calls + 1, error_calls = error_calls + ?,'
            .' input_tokens = input_tokens + ?, output_tokens = output_tokens + ?,'
            .' cache_write_tokens = cache_write_tokens + ?, cache_read_tokens = cache_read_tokens + ?,'
            .' cost_usd = cost_usd + CAST(? AS DECIMAL(20,10)),'
            .' last_call_at = CASE WHEN last_call_at < ? THEN ? ELSE last_call_at END'
            .' WHERE turn_id = ?',
            [
                $row['is_error'] ? 1 : 0,
                $row['input_tokens'], $row['output_tokens'], $row['cache_write_tokens'], $row['cache_read_tokens'],
                $row['cost_usd'],
                $row['created_at'], $row['created_at'],
                $row['turn_id'],
            ],
        );
    }

    /**
     * Total periode: langsung untuk tenant panggilan, subtree untuk tenant itu
     * dan seluruh leluhurnya (menurut jalur saat panggilan).
     *
     * @param  list<int>  $chain
     */
    protected function bumpPeriod(array $row, string $periode, array $chain): void
    {
        if ($chain === []) {
            return;
        }

        $now = now();

        DB::table('chatbot_usage_period_totals')->insertOrIgnore(array_map(fn (int $id) => [
            'tenant_id' => $id,
            'periode' => $periode,
            'direct_cost_usd' => Money::zero(),
            'subtree_cost_usd' => Money::zero(),
            'direct_calls' => 0,
            'updated_at' => $now,
        ], $chain));

        $marks = implode(',', array_fill(0, count($chain), '?'));

        DB::update(
            'UPDATE chatbot_usage_period_totals SET subtree_cost_usd = subtree_cost_usd + CAST(? AS DECIMAL(20,10)), updated_at = ?'
            ." WHERE periode = ? AND tenant_id IN ({$marks})",
            [$row['cost_usd'], $now, $periode, ...$chain],
        );

        DB::update(
            'UPDATE chatbot_usage_period_totals SET direct_cost_usd = direct_cost_usd + CAST(? AS DECIMAL(20,10)),'
            .' direct_calls = direct_calls + 1 WHERE periode = ? AND tenant_id = ?',
            [$row['cost_usd'], $periode, $row['tenant_id']],
        );
    }
}
