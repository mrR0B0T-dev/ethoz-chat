<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ringkasan harian dari buku besar.
 *
 * day() aman diulang untuk tanggal mana pun yang sudah lewat: isinya dihapus
 * lalu dihitung ulang dari buku besar dalam SATU transaksi, bersama tandanya
 * di chatbot_usage_rollup_days. Dasbor tidak pernah melihat hari yang setengah
 * jadi — hari itu terbaca dari ringkasan seluruhnya, atau dari buku besar
 * seluruhnya.
 *
 * Hari ini tidak pernah diringkas: datanya masih bertambah, dan dasbor
 * membacanya langsung dari buku besar.
 */
class UsageRollup
{
    /** Giliran yang dimulai sebelum tengah malam masih bisa berlanjut sesudahnya. */
    private const TURN_LOOKBACK_HOURS = 6;

    public function __construct(protected TenantResolver $tenants) {}

    /** @return array{tanggal: string, rows: int, calls: int, cost: string, turns: int} */
    public function day(CarbonImmutable $day): array
    {
        $tz = UsageFilter::tz();
        $start = $day->setTimezone($tz)->startOfDay();

        if ($start->gte(CarbonImmutable::today($tz))) {
            throw new InvalidArgumentException('Hanya hari yang sudah lewat yang bisa diringkas.');
        }

        $tanggal = $start->toDateString();
        $from = $start->utc()->format('Y-m-d H:i:s');
        $to = $start->addDay()->utc()->format('Y-m-d H:i:s');
        $unmapped = $this->tenants->unmappedId();
        $now = now()->utc()->format('Y-m-d H:i:s');

        return DB::transaction(function () use ($tanggal, $from, $to, $unmapped, $now, $start) {
            DB::table('chatbot_usage_daily')->where('tanggal', $tanggal)->delete();

            // Ejaan unit kerja hanya disimpan untuk "Belum Terpetakan"; id-nya
            // ditulis langsung (bukan ?) supaya ekspresi SELECT dan GROUP BY
            // identik di mata ONLY_FULL_GROUP_BY MySQL.
            $raw = "CASE WHEN tenant_id = {$unmapped} THEN unit_kerja_raw ELSE NULL END";

            $select = DB::table('chatbot_usage_ledger')
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $to)
                ->selectRaw('? as tanggal', [$tanggal])
                ->addSelect('tenant_id', 'tenant_path')
                ->selectRaw("{$raw} as unit_kerja_raw")
                ->addSelect('model', 'purpose')
                ->selectRaw('COUNT(*) as calls')
                ->selectRaw('SUM(CASE WHEN is_error = 1 THEN 1 ELSE 0 END) as error_calls')
                ->selectRaw('COUNT(DISTINCT turn_id) as turns')
                ->selectRaw('SUM(CASE WHEN price_id IS NULL THEN 1 ELSE 0 END) as unpriced_calls')
                ->selectRaw('SUM(input_tokens), SUM(output_tokens), SUM(cache_write_tokens), SUM(cache_write_5m_tokens),'
                    .' SUM(cache_write_1h_tokens), SUM(cache_read_tokens), SUM(cost_usd), SUM(cache_savings_usd)')
                ->selectRaw('? as built_at', [$now])
                ->groupBy('tenant_id', 'tenant_path')
                ->groupByRaw($raw)
                ->groupBy('model', 'purpose');

            DB::table('chatbot_usage_daily')->insertUsing([
                'tanggal', 'tenant_id', 'tenant_path', 'unit_kerja_raw', 'model', 'purpose',
                'calls', 'error_calls', 'turns', 'unpriced_calls',
                'input_tokens', 'output_tokens', 'cache_write_tokens', 'cache_write_5m_tokens', 'cache_write_1h_tokens', 'cache_read_tokens',
                'cost_usd', 'cache_savings_usd', 'built_at',
            ], $select);

            $summary = DB::table('chatbot_usage_daily')->where('tanggal', $tanggal)
                ->selectRaw('COUNT(*) as n, SUM(calls) as calls, SUM(cost_usd) as cost')->first();

            DB::table('chatbot_usage_rollup_days')->upsert([[
                'tanggal' => $tanggal,
                'rows' => (int) $summary->n,
                'calls' => (int) $summary->calls,
                'cost_usd' => Money::of($summary->cost),
                'built_at' => $now,
            ]], ['tanggal'], ['rows', 'calls', 'cost_usd', 'built_at']);

            $turns = $this->turns($start, $tanggal);
            $this->questions($tanggal);

            return [
                'tanggal' => $tanggal,
                'rows' => (int) $summary->n,
                'calls' => (int) $summary->calls,
                'cost' => Money::of($summary->cost),
                'turns' => $turns,
            ];
        });
    }

    /**
     * Bangun ulang ringkasan per pertanyaan untuk pertanyaan yang DIMULAI
     * pada hari itu, dari seluruh panggilannya (termasuk yang melewati tengah
     * malam). Biasanya ringkasan ini sudah benar karena diperbarui setiap
     * panggilan; membangunnya ulang dari buku besar membuatnya bisa diaudit.
     */
    protected function turns(CarbonImmutable $start, string $tanggal): int
    {
        $from = $start->utc()->format('Y-m-d H:i:s');
        $to = $start->addDay()->utc()->format('Y-m-d H:i:s');
        $lookback = $start->subHours(self::TURN_LOOKBACK_HOURS)->utc()->format('Y-m-d H:i:s');

        $ids = DB::table('chatbot_usage_ledger')
            ->where('created_at', '>=', $lookback)
            ->where('created_at', '<', $to)
            ->groupBy('turn_id')
            ->havingRaw('MIN(created_at) >= ?', [$from])
            ->pluck('turn_id')
            ->all();

        // Baris hari ini dihapus semua, lalu dibangun lagi untuk giliran yang
        // memang dimulai hari ini. Baris giliran yang sama dengan tanggal lain
        // (mis. tersimpan saat zona waktu berbeda) ikut diganti per potongan.
        DB::table('chatbot_usage_turns')->where('tanggal', $tanggal)->delete();

        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('chatbot_usage_turns')->whereIn('turn_id', $chunk)->delete();

            DB::table('chatbot_usage_turns')->insertUsing([
                'turn_id', 'tanggal', 'tenant_id', 'tenant_path', 'user_id', 'calls', 'error_calls',
                'input_tokens', 'output_tokens', 'cache_write_tokens', 'cache_read_tokens', 'cost_usd',
                'started_at', 'last_call_at',
            ], DB::table('chatbot_usage_ledger')
                ->whereIn('turn_id', $chunk)
                ->groupBy('turn_id')
                ->select('turn_id')
                ->selectRaw('? as tanggal', [$tanggal])
                // Satu pertanyaan = satu pegawai = satu tenant; MAX hanya
                // memenuhi aturan GROUP BY.
                ->selectRaw('MAX(tenant_id), MAX(tenant_path), MAX(user_id), COUNT(*),'
                    .' SUM(CASE WHEN is_error = 1 THEN 1 ELSE 0 END), SUM(input_tokens), SUM(output_tokens),'
                    .' SUM(cache_write_tokens), SUM(cache_read_tokens), SUM(cost_usd), MIN(created_at), MAX(created_at)'));
        }

        return count($ids);
    }

    /**
     * Ringkasan pertanyaan pegawai hari itu per tenant: jumlah, biaya, dan
     * sebaran biayanya per ember (CostBuckets). Panggilan latar (Platform /
     * Sistem) bukan pertanyaan pegawai, jadi tidak ikut.
     */
    protected function questions(string $tanggal): void
    {
        DB::table('chatbot_usage_daily_questions')->where('tanggal', $tanggal)->delete();

        $groups = [];

        DB::table('chatbot_usage_turns')
            ->where('tanggal', $tanggal)
            ->where('tenant_id', '<>', $this->tenants->platformId())
            ->select(['id', 'tenant_id', 'tenant_path', 'cost_usd'])
            ->chunkById(5000, function ($rows) use (&$groups) {
                foreach ($rows as $row) {
                    $cost = Money::of($row->cost_usd);
                    $bucket = CostBuckets::of($cost);
                    $group = &$groups[$row->tenant_id.'|'.$row->tenant_path];
                    $group ??= ['tenant_id' => (int) $row->tenant_id, 'tenant_path' => (string) $row->tenant_path, 'questions' => 0, 'cost' => Money::zero(), 'histogram' => []];
                    $group['questions']++;
                    $group['cost'] = Money::add($group['cost'], $cost);
                    $group['histogram'][$bucket] = ($group['histogram'][$bucket] ?? 0) + 1;
                    unset($group);
                }
            });

        foreach (array_chunk(array_values($groups), 500) as $chunk) {
            DB::table('chatbot_usage_daily_questions')->insert(array_map(fn (array $g) => [
                'tanggal' => $tanggal,
                'tenant_id' => $g['tenant_id'],
                'tenant_path' => $g['tenant_path'],
                'questions' => $g['questions'],
                'cost_usd' => $g['cost'],
                'histogram' => json_encode($g['histogram'], JSON_FORCE_OBJECT),
            ], $chunk));
        }
    }

    /**
     * Bandingkan total periode berjalan (yang dibaca pemeriksaan anggaran)
     * dengan buku besar.
     *
     * Total periode diperbarui SETIAP panggilan; selisih berarti ada pembaruan
     * yang gagal (tercatat di log). $repair menimpa totalnya dengan hasil
     * hitung ulang — jalankan saat sepi, karena panggilan yang sedang berjalan
     * selama perbaikan bisa terhitung dua kali atau terlewat.
     *
     * @return list<array{tenant_id: int, kolom: string, tercatat: string, seharusnya: string}>
     */
    public function verifyTotals(string $periode, bool $repair = false): array
    {
        $tz = UsageFilter::tz();
        $start = CarbonImmutable::createFromFormat('!Y-m', $periode, $tz);
        $expected = [];

        $groups = DB::table('chatbot_usage_ledger')
            ->where('created_at', '>=', $start->utc()->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $start->addMonth()->utc()->format('Y-m-d H:i:s'))
            ->groupBy('tenant_id', 'tenant_path')
            ->selectRaw('tenant_id, tenant_path, COUNT(*) as calls, SUM(cost_usd) as cost')
            ->get();

        foreach ($groups as $g) {
            $cost = Money::of($g->cost);
            $own = &$expected[(int) $g->tenant_id];
            $own ??= ['direct' => Money::zero(), 'subtree' => Money::zero(), 'calls' => 0];
            $own['direct'] = Money::add($own['direct'], $cost);
            $own['calls'] += (int) $g->calls;
            unset($own);

            foreach (ChatbotTenant::idsFromPath((string) $g->tenant_path) as $ancestor) {
                if ($this->tenants->path($ancestor) === null) {
                    continue;
                }

                $node = &$expected[$ancestor];
                $node ??= ['direct' => Money::zero(), 'subtree' => Money::zero(), 'calls' => 0];
                $node['subtree'] = Money::add($node['subtree'], $cost);
                unset($node);
            }
        }

        $recorded = DB::table('chatbot_usage_period_totals')->where('periode', $periode)->get()->keyBy('tenant_id');
        $drift = [];

        foreach (array_unique([...array_keys($expected), ...$recorded->keys()->map(fn ($k) => (int) $k)->all()]) as $tenantId) {
            $want = $expected[$tenantId] ?? ['direct' => Money::zero(), 'subtree' => Money::zero(), 'calls' => 0];
            $have = $recorded[$tenantId] ?? null;

            foreach (['direct' => 'direct_cost_usd', 'subtree' => 'subtree_cost_usd'] as $key => $column) {
                $value = Money::of($have?->{$column});

                // SQLite (pengujian) menjumlahkan DECIMAL sebagai REAL; selisih di
                // bawah 1e-8 USD bukan selisih sungguhan.
                if (Money::cmp(ltrim(Money::sub($value, $want[$key]), '-'), '0.00000001') > 0) {
                    $drift[] = ['tenant_id' => $tenantId, 'kolom' => $column, 'tercatat' => $value, 'seharusnya' => $want[$key]];
                }
            }
        }

        if ($repair && $drift !== []) {
            DB::transaction(function () use ($periode, $expected) {
                DB::table('chatbot_usage_period_totals')->where('periode', $periode)->delete();
                $now = now();

                foreach (array_chunk(array_keys($expected), 500) as $chunk) {
                    DB::table('chatbot_usage_period_totals')->insert(array_map(fn (int $id) => [
                        'tenant_id' => $id,
                        'periode' => $periode,
                        'direct_cost_usd' => $expected[$id]['direct'],
                        'subtree_cost_usd' => $expected[$id]['subtree'],
                        'direct_calls' => $expected[$id]['calls'],
                        'updated_at' => $now,
                    ], $chunk));
                }
            });
        }

        return $drift;
    }
}
