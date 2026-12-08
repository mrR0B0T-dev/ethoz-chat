<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use App\Models\ChatbotTenantBudget;
use App\Models\ChatbotUsagePeriod;
use App\Models\ChatbotUsageReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Angka dasbor biaya.
 *
 * Sumber datanya dua, dan tidak pernah tumpang-tindih:
 *   - ringkasan (chatbot_usage_daily, chatbot_usage_daily_questions) untuk
 *     hari yang SUDAH diringkas (ditandai di chatbot_usage_rollup_days) —
 *     seluruh hari lampau dalam keadaan normal;
 *   - buku besar dan chatbot_usage_turns untuk hari yang belum diringkas,
 *     yaitu hari ini (dan kemarin bila ringkasan malamnya belum berjalan).
 * Setiap sumber dibaca SEKALI per halaman pada butir terhalus yang dibutuhkan,
 * lalu dirangkum di PHP. p95 dan pertanyaan termahal memakai sebaran biaya
 * (CostBuckets) untuk membatasi kuerinya ke satu rentang biaya yang sempit.
 * Tidak ada kueri yang memindai buku besar maupun seluruh pertanyaan sebulan,
 * jadi waktu muat tidak tumbuh bersama jumlah baris buku besar.
 *
 * Subtree mengikuti jalur yang DIBEKUKAN di setiap baris (tenant_path), bukan
 * struktur sekarang: biaya Oktober unit yang pindah group pada November tetap
 * terhitung di group lamanya. Pohon yang ditampilkan memakai struktur sekarang.
 *
 * Uang dibawa sebagai "kantong" per bulan (periode => USD) sampai saat
 * ditampilkan, karena rupiah dikonversi dengan kurs bulan masing-masing.
 *
 * Mode "dialokasikan" membagi biaya Platform / Sistem ke tenant lain
 * sebanding biaya langsung mereka pada bulan yang sama. Hanya tampilan:
 * tidak ada yang ditulis ke buku besar, dan total keseluruhannya tidak berubah.
 */
class UsageReport
{
    /** Metrik bilangan bulat yang dijumlahkan dari kedua sumber. */
    private const COUNTS = [
        'calls', 'error_calls', 'turns', 'unpriced_calls',
        'input_tokens', 'output_tokens', 'cache_write_tokens', 'cache_write_5m_tokens', 'cache_write_1h_tokens', 'cache_read_tokens',
    ];

    /** Metrik uang, USD. */
    private const MONEY = ['cost_usd', 'cache_savings_usd'];

    /**
     * Butir terhalus yang dibaca sekali per halaman; tenant, model, tujuan,
     * dan mutu data dirangkum dari sini.
     */
    private const FINE = ['periode', 'tenant_id', 'tenant_path', 'model', 'purpose', 'unit_kerja_raw'];

    private const UNIT = '0.0000000001';

    private string $currency = 'USD';

    /** @var array<string, string> bulan dengan kurs sementara => bulan kurs yang dipakai */
    private array $provisional = [];

    private bool $fxMissing = false;

    public function __construct(
        protected FxRates $fx,
        protected TenantResolver $tenants,
    ) {}

    /** @return array<string, mixed> seluruh isi dasbor */
    public function build(UsageFilter $f): array
    {
        $this->currency = $f->currency === 'IDR' && $this->fx->any() ? 'IDR' : 'USD';
        $this->provisional = [];
        $this->fxMissing = false;

        $windows = $this->windows($f);
        $fine = $this->facts($f, self::FINE, $windows, scoped: false);
        $stats = $this->questionStats($f, $windows);
        $closed = $this->closedSnapshot($f);
        $figures = $closed !== null ? $this->snapshotFigures($closed, $f) : $this->figures($f, $fine, $stats);
        $models = $this->breakdown($f, $fine, 'model');

        return [
            'currency' => $this->currency,
            'currencyFallback' => $f->currency === 'IDR' && $this->currency === 'USD',
            'closed' => $closed,
            'headline' => $this->headline($figures, $f, $stats),
            'tree' => $this->tree($figures, $f),
            'trend' => $this->trend($f, $windows),
            'models' => $models,
            'purposes' => $this->breakdown($f, $fine, 'purpose'),
            'topTurns' => $this->topTurns($f, $stats),
            'quality' => $this->quality($f, $windows, $fine, $models),
            'reconciliation' => $this->reconciliation($f),
            'period' => $this->period($f),
            // Dibaca SETELAH semua angka dikonversi.
            'fx' => [
                'provisional' => $this->provisional,
                'missing' => $this->fxMissing,
                'rates' => array_combine($f->periodes(), array_map(fn ($p) => $this->fx->rate($p), $f->periodes())),
            ],
        ];
    }

    /**
     * Angka per tenant untuk satu rentang, dalam USD — dipakai dasbor dan
     * tutup periode.
     *
     * @return array{nodes: array<int, array<string, mixed>>, scope: array<string, mixed>, meta: ?array<int, array<string, mixed>>}
     */
    public function tenantFigures(UsageFilter $f): array
    {
        $windows = $this->windows($f);

        return $this->figures($f, $this->facts($f, self::FINE, $windows, scoped: false), $this->questionStats($f, $windows));
    }

    /**
     * @param  list<array<string, mixed>>  $fine  fakta seluruh organisasi pada butir FINE
     * @param  array{groups: array<string, int>, histogram: array<int, int>, n: int}  $stats
     * @return array{nodes: array<int, array<string, mixed>>, scope: array<string, mixed>, meta: null}
     */
    protected function figures(UsageFilter $f, array $fine, array $stats): array
    {
        $groups = $this->rollUp($fine, ['periode', 'tenant_id', 'tenant_path']);
        $platform = $this->tenants->platformId();

        // Bagian biaya platform dihitung atas SELURUH organisasi, lalu baru
        // dibatasi ke subtree yang dilihat.
        $shares = $f->mode === 'dialokasikan' ? $this->allocate($groups, $platform) : [];

        $scope = $f->tenant?->id;
        $nodes = [];
        $total = $this->emptyFigures();

        foreach ($groups as $i => $g) {
            $path = (string) $g['tenant_path'];

            if ($scope !== null && ! str_contains($path, '/'.$scope.'/')) {
                continue;
            }

            $tenantId = (int) $g['tenant_id'];
            $periode = (string) $g['periode'];
            $share = $shares[$i] ?? null;

            $nodes[$tenantId] ??= $this->emptyFigures();
            $this->addGroup($nodes[$tenantId], $g, $periode, $share, direct: true);
            $this->addGroup($total, $g, $periode, $share, direct: true);

            // Biaya per pertanyaan tidak menanggung panggilan latar — kecuali
            // yang sudah dialokasikan ke tenant penerimanya.
            if ($tenantId === $platform) {
                $this->bagAdd($total['platform_cost'], $periode, $g['cost_usd']);
            } else {
                $this->bagAdd($total['question_cost'], $periode, $share === null ? $g['cost_usd'] : Money::add($g['cost_usd'], $share));
            }

            foreach ($this->chain($path, $scope) as $ancestor) {
                $nodes[$ancestor] ??= $this->emptyFigures();
                $this->addGroup($nodes[$ancestor], $g, $periode, $share, direct: false);
            }
        }

        // Pertanyaan per (tenant, jalur) — sudah dibatasi cakupan yang dilihat.
        foreach ($stats['groups'] as $key => $n) {
            [$tenantId, $path] = explode('|', $key, 2);
            $tenantId = (int) $tenantId;
            $nodes[$tenantId] ??= $this->emptyFigures();
            $nodes[$tenantId]['questions'] += $n;
            $total['questions'] += $n;

            foreach ($this->chain($path, $scope) as $ancestor) {
                $nodes[$ancestor] ??= $this->emptyFigures();
                $nodes[$ancestor]['subtree_questions'] += $n;
            }
        }

        return ['nodes' => $nodes, 'scope' => $total, 'meta' => null];
    }

    /**
     * Pertanyaan pegawai dalam rentang dan cakupan: jumlah per (tenant, jalur)
     * dan sebaran biayanya per ember. Hari yang sudah diringkas dari
     * chatbot_usage_daily_questions; hari yang belum dari chatbot_usage_turns
     * (biasanya hanya hari ini). Panggilan latar tidak termasuk.
     *
     * @return array{groups: array<string, int>, histogram: array<int, int>, n: int}
     */
    protected function questionStats(UsageFilter $f, array $windows): array
    {
        $yesterday = CarbonImmutable::today(UsageFilter::tz())->subDay();
        $scope = $f->tenant?->id;
        $groups = [];
        $histogram = [];
        $n = 0;

        if ($f->from->lte($yesterday)) {
            $rows = DB::table('chatbot_usage_daily_questions')
                ->whereBetween('tanggal', [$f->from->toDateString(), ($f->to->lt($yesterday) ? $f->to : $yesterday)->toDateString()])
                ->when($scope, fn ($q) => $q->where('tenant_path', 'like', ChatbotTenant::subtreePattern($scope)))
                ->get(['tenant_id', 'tenant_path', 'questions', 'histogram']);

            foreach ($rows as $row) {
                $key = $row->tenant_id.'|'.$row->tenant_path;
                $groups[$key] = ($groups[$key] ?? 0) + (int) $row->questions;
                $n += (int) $row->questions;

                foreach ((array) json_decode((string) $row->histogram, true) as $bucket => $count) {
                    $histogram[(int) $bucket] = ($histogram[(int) $bucket] ?? 0) + (int) $count;
                }
            }
        }

        $live = array_map(fn (CarbonImmutable $d) => $d->toDateString(), $windows['live']);

        if ($live !== []) {
            $rows = DB::table('chatbot_usage_turns')
                ->whereIn('tanggal', $live)
                ->where('tenant_id', '<>', $this->tenants->platformId())
                ->when($scope, fn ($q) => $q->where('tenant_path', 'like', ChatbotTenant::subtreePattern($scope)))
                ->get(['tenant_id', 'tenant_path', 'cost_usd']);

            foreach ($rows as $row) {
                $key = $row->tenant_id.'|'.$row->tenant_path;
                $groups[$key] = ($groups[$key] ?? 0) + 1;
                $bucket = CostBuckets::of(Money::of($row->cost_usd));
                $histogram[$bucket] = ($histogram[$bucket] ?? 0) + 1;
                $n++;
            }
        }

        ksort($histogram);

        return ['groups' => $groups, 'histogram' => $histogram, 'n' => $n];
    }

    /**
     * Hari mana dibaca dari buku besar: yang belum diringkas, ditambah hari ini.
     *
     * @return array{live: list<CarbonImmutable>, stale: list<string>}
     */
    public function windows(UsageFilter $f): array
    {
        $today = CarbonImmutable::today(UsageFilter::tz());
        $last = $f->to->lt($today) ? $f->to : $today;

        if ($last->lt($f->from)) {
            return ['live' => [], 'stale' => []];
        }

        $rolled = DB::table('chatbot_usage_rollup_days')
            ->whereBetween('tanggal', [$f->from->toDateString(), $last->toDateString()])
            ->pluck('tanggal')
            ->map(fn ($d) => substr((string) $d, 0, 10))
            ->flip();

        $live = [];
        $stale = [];

        for ($day = $f->from; $day->lte($last); $day = $day->addDay()) {
            $key = $day->toDateString();

            if ($day->lt($today) && isset($rolled[$key])) {
                continue;
            }

            $live[] = $day;

            if ($day->lt($today)) {
                $stale[] = $key;
            }
        }

        return ['live' => $live, 'stale' => $stale];
    }

    /**
     * Baris fakta yang dijumlahkan menurut $dims, dari ringkasan harian dan
     * buku besar. Dimensi yang didukung: tanggal, periode, tenant_id,
     * tenant_path, model, purpose, unit_kerja_raw.
     *
     * @param  list<string>  $dims
     * @param  array{live: list<CarbonImmutable>, stale: list<string>}  $windows
     * @param  (callable(Builder): mixed)|null  $extra  syarat tambahan untuk kedua sumber
     * @return list<array<string, mixed>>
     */
    public function facts(UsageFilter $f, array $dims, array $windows, bool $scoped = true, ?callable $extra = null): array
    {
        $out = [];
        $yesterday = CarbonImmutable::today(UsageFilter::tz())->subDay();

        // Ringkasan harian: hanya hari yang sudah diringkas yang punya baris.
        if ($f->from->lte($yesterday)) {
            $q = DB::table('chatbot_usage_daily')->whereBetween('tanggal', [
                $f->from->toDateString(),
                ($f->to->lt($yesterday) ? $f->to : $yesterday)->toDateString(),
            ]);

            foreach ($dims as $dim) {
                $expr = $dim === 'periode' ? 'SUBSTR(tanggal, 1, 7)' : $dim;
                $q->selectRaw("{$expr} as {$dim}")->groupByRaw($expr);
            }

            $q->selectRaw(implode(', ', array_map(fn ($c) => "SUM({$c}) as {$c}", [...self::COUNTS, ...self::MONEY])));
            $this->filter($q, $f, $scoped, $extra);

            foreach ($q->get() as $row) {
                $this->merge($out, $dims, (array) $row);
            }
        }

        // Buku besar: hari yang belum diringkas.
        foreach ($this->liveRuns($windows['live'], $dims) as [$start, $end, $constants]) {
            $q = DB::table('chatbot_usage_ledger')
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end);

            foreach (array_diff($dims, ['tanggal', 'periode']) as $dim) {
                if ($dim === 'unit_kerja_raw') {
                    // Seperti ringkasan harian: ejaan hanya untuk "Belum
                    // Terpetakan", supaya tenant lain tidak terpecah per ejaan.
                    $expr = 'CASE WHEN tenant_id = '.$this->tenants->unmappedId().' THEN unit_kerja_raw ELSE NULL END';
                    $q->selectRaw("{$expr} as unit_kerja_raw")->groupByRaw($expr);

                    continue;
                }

                $q->addSelect($dim)->groupBy($dim);
            }

            $q->selectRaw('COUNT(*) as calls')
                ->selectRaw('SUM(CASE WHEN is_error = 1 THEN 1 ELSE 0 END) as error_calls')
                ->selectRaw('COUNT(DISTINCT turn_id) as turns')
                ->selectRaw('SUM(CASE WHEN price_id IS NULL THEN 1 ELSE 0 END) as unpriced_calls')
                ->selectRaw(implode(', ', array_map(
                    fn ($c) => "SUM({$c}) as {$c}",
                    ['input_tokens', 'output_tokens', 'cache_write_tokens', 'cache_write_5m_tokens', 'cache_write_1h_tokens', 'cache_read_tokens', ...self::MONEY],
                )));
            $this->filter($q, $f, $scoped, $extra);

            foreach ($q->get() as $row) {
                if ((int) $row->calls > 0) {
                    $this->merge($out, $dims, $constants + (array) $row);
                }
            }
        }

        return array_values($out);
    }

    // ── Bagian dasbor ─────────────────────────────────────────────────

    /** @return array<string, mixed> */
    protected function headline(array $figures, UsageFilter $f, array $stats): array
    {
        $s = $figures['scope'];
        $dialokasikan = $f->mode === 'dialokasikan';
        $cost = $dialokasikan ? $this->bagMerge($s['direct'], $s['alloc']) : $s['direct'];
        $questions = (int) $s['questions'];
        $questionCost = $this->display($s['question_cost']);

        return [
            'cost' => $this->display($cost),
            'calls' => $s['calls'],
            'errors' => $s['errors'],
            'unpriced' => $s['unpriced'],
            'tokens' => [
                'input' => $s['input'],
                'output' => $s['output'],
                'cache_write' => $s['cache_write'],
                'cache_read' => $s['cache_read'],
                'total' => $s['input'] + $s['output'] + $s['cache_write'] + $s['cache_read'],
            ],
            'questions' => $questions,
            'avg' => $questions > 0 ? Money::div($questionCost, (string) $questions) : null,
            'p95' => $this->p95($f, $stats),
            'savings' => $this->display($s['savings']),
            'platform' => $this->display($s['platform_cost']),
        ];
    }

    /**
     * Baris tabel pohon tenant, berurutan depth-first.
     *
     * @return array{rows: list<array<string, mixed>>, total: string}
     */
    protected function tree(array $figures, UsageFilter $f): array
    {
        $nodes = $figures['nodes'];
        $dialokasikan = $f->mode === 'dialokasikan';
        $budgetPeriode = $f->budgetPeriode();

        // Tenant beranggaran tetap tampil walau belum ada biayanya.
        $budgets = ChatbotTenantBudget::query()->where('periode', $budgetPeriode)->get()->keyBy('tenant_id');

        if ($figures['meta'] === null) {
            $scope = $f->tenant?->id;

            foreach ($budgets as $tenantId => $budget) {
                $path = $this->tenants->path((int) $tenantId);

                if ($path !== null && ($scope === null || str_contains($path, '/'.$scope.'/'))) {
                    $nodes[(int) $tenantId] ??= $this->emptyFigures();
                }
            }

            $meta = ChatbotTenant::query()->whereIn('id', array_keys($nodes))->get()
                ->mapWithKeys(fn (ChatbotTenant $t) => [$t->id => [
                    'kode' => $t->kode, 'nama' => $t->nama, 'tipe' => $t->tipe, 'parent' => $t->parent_id,
                ]])->all();
        } else {
            $meta = $figures['meta'];
        }

        $consumed = DB::table('chatbot_usage_period_totals')->where('periode', $budgetPeriode)
            ->whereIn('tenant_id', $budgets->keys()->all())->pluck('subtree_cost_usd', 'tenant_id');
        $alerts = DB::table('chatbot_budget_alerts')->where('periode', $budgetPeriode)
            ->get(['tenant_id', 'threshold'])->groupBy('tenant_id');

        $grand = $this->display($dialokasikan ? $this->bagMerge($figures['scope']['direct'], $figures['scope']['alloc']) : $figures['scope']['direct']);

        $rows = [];

        foreach ($nodes as $id => $n) {
            if (! isset($meta[$id])) {
                continue;   // leluhur di atas cakupan, atau tenant yang sudah dihapus
            }

            $direct = $this->display($dialokasikan ? $this->bagMerge($n['direct'], $n['alloc']) : $n['direct']);
            $subtree = $this->display($dialokasikan ? $this->bagMerge($n['subtree'], $n['alloc_subtree']) : $n['subtree']);
            $questions = (int) $n['subtree_questions'];
            $budget = $budgets[$id] ?? null;

            $rows[$id] = [
                'id' => $id,
                'kode' => $meta[$id]['kode'],
                'nama' => $meta[$id]['nama'],
                'tipe' => $meta[$id]['tipe'],
                'is_system' => $meta[$id]['tipe'] === ChatbotTenant::SYSTEM_TYPE,
                'parent' => $meta[$id]['parent'],
                'direct' => $direct,
                'subtree' => $subtree,
                'share' => Money::isZero($grand) ? null : Money::pct($subtree, $grand, 2),
                'calls' => $n['subtree_calls'],
                'questions' => $questions,
                'cpq' => $questions > 0 ? Money::div($subtree, (string) $questions) : null,
                'budget' => $budget === null ? null : $this->budgetCell($budget, Money::of($consumed[$id] ?? null), $alerts[$id] ?? collect()),
            ];
        }

        return ['rows' => $this->ordered($rows), 'total' => $grand];
    }

    /** @return array<string, mixed> */
    protected function budgetCell(ChatbotTenantBudget $budget, string $consumedUsd, $alerts): array
    {
        $limit = Money::of($budget->limit_usd, 4);

        return [
            'limit' => $this->displayIn($limit, $budget->periode),
            'used' => $this->displayIn($consumedUsd, $budget->periode),
            'pct' => Money::pct($consumedUsd, $limit, 1),
            'mode' => $budget->mode,
            'mode_label' => $budget->modeLabel(),
            'alerts' => $alerts->pluck('threshold')->map(fn ($t) => (int) $t)->sort()->values()->all(),
        ];
    }

    /**
     * Urutkan depth-first: akar organisasi dulu (biaya terbesar), tenant
     * sistem paling akhir; anak-anak menurut biaya subtree.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    protected function ordered(array $rows): array
    {
        $children = [];
        $roots = [];

        foreach ($rows as $id => $row) {
            $parent = $row['parent'];

            if ($parent !== null && isset($rows[$parent])) {
                $children[$parent][] = $id;
            } else {
                $roots[] = $id;
            }
        }

        $byCost = function (array $ids) use ($rows): array {
            usort($ids, fn ($a, $b) => ($rows[$a]['is_system'] <=> $rows[$b]['is_system'])
                ?: Money::cmp($rows[$b]['subtree'], $rows[$a]['subtree'])
                ?: strcmp((string) $rows[$a]['nama'], (string) $rows[$b]['nama']));

            return $ids;
        };

        $out = [];
        $walk = function (int $id, int $depth) use (&$walk, &$out, $rows, $children, $byCost) {
            $out[] = $rows[$id] + ['depth' => $depth, 'has_children' => ! empty($children[$id]), 'display_parent' => $depth === 0 ? null : $rows[$id]['parent']];

            foreach ($byCost($children[$id] ?? []) as $child) {
                $walk($child, $depth + 1);
            }
        };

        foreach ($byCost($roots) as $root) {
            $walk($root, 0);
        }

        return $out;
    }

    /**
     * Tren biaya: per hari (rentang ≤ 92 hari) atau per bulan, total dan
     * lima anak teratas cakupan yang dilihat.
     *
     * @return array<string, mixed>
     */
    protected function trend(UsageFilter $f, array $windows): array
    {
        $daily = $f->from->diffInDays($f->to) <= 92;
        $rows = $this->facts($f, [$daily ? 'tanggal' : 'periode', 'tenant_path'], $windows);
        $today = CarbonImmutable::today(UsageFilter::tz())->toDateString();

        $buckets = [];

        if ($daily) {
            for ($d = $f->from; $d->lte($f->to); $d = $d->addDay()) {
                $buckets[$d->toDateString()] = ['label' => UsageFormat::date($d, 'j M'), 'live' => $d->toDateString() === $today];
            }
        } else {
            foreach ($f->periodes() as $p) {
                $buckets[$p] = ['label' => UsageFormat::date(CarbonImmutable::createFromFormat('!Y-m', $p), 'M Y'), 'live' => false];
            }
        }

        $scope = $f->tenant?->id;
        $totals = [];
        $series = [];

        foreach ($rows as $row) {
            $key = $daily ? substr((string) $row['tanggal'], 0, 10) : (string) $row['periode'];
            $periode = substr($key, 0, 7);
            $usd = $row['cost_usd'];
            $this->bagAdd($totals[$key], $periode, $usd);

            $child = $this->childOf((string) $row['tenant_path'], $scope);

            if ($child !== null) {
                $this->bagAdd($series[$child]['buckets'][$key], $periode, $usd);
                $this->bagAdd($series[$child]['total'], $periode, $usd);
            }
        }

        $values = array_map(fn ($key) => isset($totals[$key]) ? $this->display($totals[$key]) : Money::zero(), array_keys($buckets));
        $max = array_reduce($values, fn ($m, $v) => Money::cmp($v, $m) > 0 ? $v : $m, Money::zero());

        // Lima anak dengan biaya terbesar, masing-masing dengan garisnya.
        $series = array_map(fn ($s) => $s + ['display' => $this->display($s['total'])], $series);
        uasort($series, fn ($a, $b) => Money::cmp($b['display'], $a['display']));
        $names = ChatbotTenant::query()->whereIn('id', array_keys($series))->pluck('nama', 'id');

        $lines = [];

        foreach (array_slice($series, 0, 5, true) as $id => $s) {
            $points = array_map(fn ($key) => isset($s['buckets'][$key]) ? $this->display($s['buckets'][$key]) : Money::zero(), array_keys($buckets));
            $peak = array_reduce($points, fn ($m, $v) => Money::cmp($v, $m) > 0 ? $v : $m, Money::zero());

            $lines[] = [
                'id' => $id,
                'nama' => $names[$id] ?? '#'.$id,
                'total' => $s['display'],
                'points' => array_map(fn ($v) => Money::isZero($peak) ? '0' : Money::div(bcmul($v, '100', 10), $peak, 2), $points),
            ];
        }

        return [
            'daily' => $daily,
            'buckets' => array_values(array_map(
                fn ($b, $v) => $b + ['value' => $v, 'height' => Money::isZero($max) ? '0' : Money::div(bcmul($v, '100', 10), $max, 2)],
                $buckets,
                $values,
            )),
            'max' => $max,
            'lines' => $lines,
        ];
    }

    /**
     * Rincian per model atau per tujuan — bagian tool round dan rerank
     * terlihat di sini.
     *
     * @return list<array<string, mixed>>
     */
    protected function breakdown(UsageFilter $f, array $fine, string $dim): array
    {
        $agg = [];
        $scope = $f->tenant?->id;
        $inScope = array_filter($fine, fn (array $row) => $scope === null || str_contains((string) $row['tenant_path'], '/'.$scope.'/'));

        foreach ($this->rollUp($inScope, ['periode', $dim]) as $row) {
            $key = (string) $row[$dim];
            $a = &$agg[$key];
            $a ??= ['key' => $key, 'cost' => [], 'calls' => 0, 'turns' => 0, 'errors' => 0, 'unpriced' => 0, 'input' => 0, 'output' => 0, 'cache' => 0];
            $this->bagAdd($a['cost'], (string) $row['periode'], $row['cost_usd']);
            $a['calls'] += $row['calls'];
            $a['turns'] += $row['turns'];
            $a['errors'] += $row['error_calls'];
            $a['unpriced'] += $row['unpriced_calls'];
            $a['input'] += $row['input_tokens'];
            $a['output'] += $row['output_tokens'];
            $a['cache'] += $row['cache_write_tokens'] + $row['cache_read_tokens'];
            unset($a);
        }

        $rows = array_map(fn ($a) => ['cost' => $this->display($a['cost'])] + $a, array_values($agg));
        $total = Money::sum(array_column($rows, 'cost'));

        foreach ($rows as &$row) {
            $row['label'] = $dim === 'purpose' ? UsagePurpose::labelFor($row['key']) : $row['key'];
            $row['share'] = Money::isZero($total) ? null : Money::pct($row['cost'], $total, 1);
        }
        unset($row);

        usort($rows, fn ($a, $b) => Money::cmp($b['cost'], $a['cost']) ?: $b['calls'] <=> $a['calls']);

        return $rows;
    }

    /**
     * Pertanyaan termahal — cara menangkap putaran alat yang lepas kendali.
     *
     * Sebaran biaya memberi batas bawahnya: ember terkecil yang di atasnya
     * masih ada cukup pertanyaan. Kuerinya membaca indeks biaya dari batas itu
     * ke atas saja, berapa pun luas rentangnya. Diurutkan menurut biaya USD
     * (mata uang penyimpanan); rupiah hanya tampilan.
     *
     * @param  array{histogram: array<int, int>, n: int}  $stats
     * @return list<array<string, mixed>>
     */
    protected function topTurns(UsageFilter $f, array $stats): array
    {
        $limit = max(1, (int) config('chatbot.usage.top_turns'));

        if ($stats['n'] === 0) {
            return [];
        }

        $floor = 0;
        $seen = 0;

        foreach (array_reverse($stats['histogram'], preserve_keys: true) as $bucket => $count) {
            $floor = $bucket;
            $seen += $count;

            if ($seen >= $limit) {
                break;
            }
        }

        $rows = $this->questionsIn($f)
            ->whereRaw('cost_usd >= CAST(? AS DECIMAL(20,10))', [CostBuckets::lower($floor)])
            ->orderByDesc('cost_usd')
            ->limit($limit)
            ->get(['turn_id', 'tanggal', 'tenant_id', 'calls', 'error_calls', 'cost_usd', 'started_at',
                'input_tokens', 'output_tokens', 'cache_write_tokens', 'cache_read_tokens']);

        if ($rows->isEmpty()) {
            return [];
        }

        $names = ChatbotTenant::query()->whereIn('id', $rows->pluck('tenant_id')->unique()->all())->pluck('nama', 'id');
        $mix = DB::table('chatbot_usage_ledger')
            ->whereIn('turn_id', $rows->pluck('turn_id')->all())
            ->groupBy('turn_id', 'purpose')
            ->selectRaw('turn_id, purpose, COUNT(*) as n')
            ->get()
            ->groupBy('turn_id');

        return $rows->map(fn ($t) => [
            'turn_id' => $t->turn_id,
            'tenant' => $names[$t->tenant_id] ?? '#'.$t->tenant_id,
            'started_at' => $t->started_at,
            'calls' => (int) $t->calls,
            'errors' => (int) $t->error_calls,
            'tokens' => (int) $t->input_tokens + (int) $t->output_tokens + (int) $t->cache_write_tokens + (int) $t->cache_read_tokens,
            'cost' => $this->displayIn(Money::of($t->cost_usd), substr((string) $t->tanggal, 0, 7)),
            'mix' => ($mix[$t->turn_id] ?? collect())->mapWithKeys(fn ($m) => [UsagePurpose::labelFor($m->purpose) => (int) $m->n])->all(),
        ])->all();
    }

    /** @return array<string, mixed> */
    protected function quality(UsageFilter $f, array $windows, array $fine, array $models): array
    {
        $unmapped = $this->tenants->unmappedId();
        $values = [];

        // Baris "Belum Terpetakan" dalam rentang, per ejaan unit kerja.
        $rows = $this->rollUp(
            array_filter($fine, fn (array $row) => (int) $row['tenant_id'] === $unmapped),
            ['unit_kerja_raw'],
        );

        foreach ($rows as $row) {
            $raw = (string) ($row['unit_kerja_raw'] ?? '');
            $key = TenantResolver::key($raw);
            $values[$key] ??= ['value' => TenantResolver::normalize($raw), 'calls' => 0, 'cost' => Money::zero(), 'employees' => 0];
            $values[$key]['calls'] += $row['calls'];
            $values[$key]['cost'] = Money::add($values[$key]['cost'], $row['cost_usd']);
        }

        // Pegawai yang unit kerjanya SEKARANG belum punya alias.
        $users = DB::table('users')->whereNotNull('unit_kerja')->where('unit_kerja', '<>', '')
            ->groupBy('unit_kerja')->selectRaw('unit_kerja, COUNT(*) as n')->get();

        foreach ($users as $u) {
            $key = TenantResolver::key($u->unit_kerja);

            if ($this->tenants->tenantFor($u->unit_kerja) !== null && ! isset($values[$key])) {
                continue;
            }

            $values[$key] ??= ['value' => TenantResolver::normalize($u->unit_kerja), 'calls' => 0, 'cost' => Money::zero(), 'employees' => 0];
            $values[$key]['employees'] += (int) $u->n;
        }

        $names = ChatbotTenant::query()->pluck('nama', 'id');

        foreach ($values as $key => &$v) {
            $mappedTo = $v['value'] === '' ? null : $this->tenants->tenantFor($v['value']);
            $v['mapped_to'] = $mappedTo === null ? null : ($names[$mappedTo] ?? null);
            $v['cost_display'] = UsageFormat::money($v['cost'], 'USD');
        }
        unset($v);

        uasort($values, fn ($a, $b) => Money::cmp($b['cost'], $a['cost']) ?: $b['employees'] <=> $a['employees']);

        return [
            'unmapped' => array_values($values),
            'pending_backfill' => count(array_filter($values, fn ($v) => $v['mapped_to'] !== null && $v['calls'] > 0)),
            'unpriced' => array_values(array_filter($models, fn ($m) => $m['unpriced'] > 0)),
            'stale_days' => $windows['stale'],
        ];
    }

    /** @return array<string, mixed>|null */
    protected function reconciliation(UsageFilter $f): ?array
    {
        $periode = $f->singleMonth();

        if ($periode === null) {
            return null;
        }

        $tolerance = (string) config('chatbot.usage.reconcile_tolerance_pct');
        $rows = ChatbotUsageReconciliation::query()->where('periode', $periode)->get()->keyBy('source');

        return [
            'periode' => $periode,
            'configured' => filled(config('services.anthropic.admin_key')),
            'tolerance' => $tolerance,
            'admin_api' => $this->variance($rows[ChatbotUsageReconciliation::ADMIN_API] ?? null, $tolerance),
            'manual' => $this->variance($rows[ChatbotUsageReconciliation::MANUAL] ?? null, $tolerance),
        ];
    }

    /**
     * Selisih buku besar terhadap Anthropic. Positif = buku besar mencatat
     * lebih banyak; ditandai bila melebihi toleransi ke arah mana pun.
     *
     * @return array<string, mixed>|null
     */
    protected function variance(?ChatbotUsageReconciliation $r, string $tolerance): ?array
    {
        if ($r === null) {
            return null;
        }

        $anthropic = Money::of($r->anthropic_total_usd);
        $ledger = Money::of($r->ledger_total_usd);
        $difference = Money::sub($ledger, $anthropic);
        $pct = Money::pct($difference, $anthropic, 4);

        return [
            'anthropic' => $anthropic,
            'ledger' => $ledger,
            'variance' => $difference,
            'variance_pct' => $pct,
            // Anthropic nol tetapi buku besar mencatat biaya: tetap janggal.
            'flagged' => $pct === null ? ! Money::isZero($difference) : Money::cmp(ltrim($pct, '-'), $tolerance, 4) > 0,
            'fetched_at' => $r->fetched_at,
            'window_start' => $r->window_start,
            'window_end' => $r->window_end,
            'details' => $r->details ?? [],
            'note' => $r->note,
        ];
    }

    /** @return array<string, mixed>|null */
    protected function period(UsageFilter $f): ?array
    {
        $periode = $f->singleMonth();

        if ($periode === null) {
            return null;
        }

        $row = ChatbotUsagePeriod::query()->where('periode', $periode)->first();
        $current = CarbonImmutable::now(UsageFilter::tz())->format('Y-m');

        return [
            'periode' => $periode,
            'status' => $row?->status,
            'closed_at' => $row?->closed_at,
            'reopened_at' => $row?->reopened_at,
            'ended' => $periode < $current,
            'has_rate' => isset($this->fx->all()[$periode]),
        ];
    }

    // ── Snapshot periode tertutup ─────────────────────────────────────

    /** Snapshot dipakai bila rentangnya tepat satu bulan tertutup, tanpa penyaring model/tujuan. */
    protected function closedSnapshot(UsageFilter $f): ?ChatbotUsagePeriod
    {
        $periode = $f->singleMonth();

        if ($periode === null || $f->hasCallFilters()) {
            return null;
        }

        return ChatbotUsagePeriod::query()->where('periode', $periode)->where('status', ChatbotUsagePeriod::CLOSED)->first();
    }

    /** @return array{nodes: array<int, array<string, mixed>>, scope: array<string, mixed>, meta: array<int, array<string, mixed>>} */
    protected function snapshotFigures(ChatbotUsagePeriod $period, UsageFilter $f): array
    {
        $scope = $f->tenant?->id;
        $p = $period->periode;
        $platform = $this->tenants->platformId();
        $nodes = [];
        $meta = [];
        $total = $this->emptyFigures();

        foreach ($period->lines()->get() as $line) {
            if ($scope !== null && ! str_contains((string) $line->path, '/'.$scope.'/')) {
                continue;
            }

            $id = (int) $line->tenant_id;
            $direct = Money::of($line->direct_cost_usd);
            $alloc = Money::of($line->allocated_usd);

            $nodes[$id] = $this->emptyFigures();
            $nodes[$id]['direct'] = [$p => $direct];
            $nodes[$id]['subtree'] = [$p => Money::of($line->subtree_cost_usd)];
            $nodes[$id]['alloc'] = [$p => $alloc];
            $nodes[$id]['alloc_subtree'] = [$p => Money::of($line->allocated_subtree_usd)];
            $nodes[$id]['subtree_calls'] = $line->subtree_calls;
            $nodes[$id]['subtree_questions'] = $line->subtree_questions;

            $meta[$id] = ['kode' => $line->kode, 'nama' => $line->nama, 'tipe' => $line->tipe, 'parent' => $line->parent_id];

            // Total cakupan dari angka LANGSUNG — subtree akan terhitung ganda.
            $this->bagAdd($total['direct'], $p, $direct);
            $this->bagAdd($total['alloc'], $p, $alloc);
            $this->bagAdd($total['savings'], $p, Money::of($line->cache_savings_usd));

            if ($id === $platform) {
                $this->bagAdd($total['platform_cost'], $p, $direct);
            } else {
                $this->bagAdd($total['question_cost'], $p, $f->mode === 'dialokasikan' ? Money::add($direct, $alloc) : $direct);
            }

            $total['calls'] += $line->calls;
            $total['questions'] += $line->questions;
            $total['input'] += $line->input_tokens;
            $total['output'] += $line->output_tokens;
            $total['cache_write'] += $line->cache_write_tokens;
            $total['cache_read'] += $line->cache_read_tokens;
        }

        return ['nodes' => $nodes, 'scope' => $total, 'meta' => $meta];
    }

    // ── Alokasi biaya bersama ─────────────────────────────────────────

    /**
     * Bagian biaya platform per kelompok fakta, per bulan, sebanding biaya
     * langsung. Platform sendiri mendapat bagian negatif sebesar yang ia
     * bagikan, jadi jumlah semuanya tetap sama persis.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return array<int, string> indeks kelompok => bagian USD
     */
    protected function allocate(array $groups, int $platform): array
    {
        $byPeriode = [];

        foreach ($groups as $i => $g) {
            $byPeriode[$g['periode']][] = $i;
        }

        $shares = [];

        foreach ($byPeriode as $indexes) {
            $givers = array_values(array_filter($indexes, fn ($i) => (int) $groups[$i]['tenant_id'] === $platform));
            $takers = array_values(array_filter($indexes, fn ($i) => (int) $groups[$i]['tenant_id'] !== $platform
                && Money::cmp($groups[$i]['cost_usd'], '0') > 0));

            $pool = Money::sum(array_map(fn ($i) => $groups[$i]['cost_usd'], $givers));

            // Tidak ada yang dibagi, atau tidak ada penerima: biaya platform
            // tetap tampil di barisnya sendiri.
            if (Money::isZero($pool) || $takers === []) {
                continue;
            }

            foreach ($this->split($pool, array_map(fn ($i) => $groups[$i]['cost_usd'], $takers)) as $k => $part) {
                $shares[$takers[$k]] = $part;
            }

            foreach ($this->split($pool, array_map(fn ($i) => $groups[$i]['cost_usd'], $givers)) as $k => $part) {
                $shares[$givers[$k]] = Money::sub('0', $part);
            }
        }

        return $shares;
    }

    /**
     * Bagi $total menurut bobot, tepat sampai satuan terkecil (1e-10):
     * setiap bagian dibulatkan ke bawah, lalu sisanya diberikan satu satuan
     * demi satu satuan ke pecahan terbesar (metode sisa terbesar). Jumlah
     * bagian = $total, persis.
     *
     * @param  list<string>  $weights
     * @return list<string>
     */
    protected function split(string $total, array $weights): array
    {
        $sum = Money::sum($weights);
        $parts = [];
        $fractions = [];
        $given = Money::zero();

        foreach ($weights as $k => $weight) {
            $exact = bcdiv(bcmul($total, $weight, 30), $sum, 30);
            $parts[$k] = bcadd($exact, '0', Money::SCALE);   // bcadd memotong = pembulatan ke bawah
            $fractions[$k] = bcsub($exact, $parts[$k], 30);
            $given = Money::add($given, $parts[$k]);
        }

        $left = (int) bcdiv(Money::sub($total, $given), self::UNIT, 0);
        $order = array_keys($fractions);
        usort($order, fn ($a, $b) => bccomp($fractions[$b], $fractions[$a], 30) ?: $a <=> $b);

        for ($n = 0; $n < $left && $order !== []; $n++) {
            $k = $order[$n % count($order)];
            $parts[$k] = Money::add($parts[$k], self::UNIT);
        }

        return $parts;
    }

    // ── Pertanyaan (chatbot_usage_turns) ──────────────────────────────

    /** Pertanyaan pegawai dalam rentang dan cakupan — tanpa panggilan latar. */
    protected function questionsIn(UsageFilter $f): Builder
    {
        return DB::table('chatbot_usage_turns')
            ->whereBetween('tanggal', [$f->from->toDateString(), $f->to->toDateString()])
            ->where('tenant_id', '<>', $this->tenants->platformId())
            ->when($f->tenant, fn ($q) => $q->where('tenant_path', 'like', ChatbotTenant::subtreePattern($f->tenant->id)));
    }

    /**
     * Biaya p95 satu pertanyaan utuh — TEPAT, nearest-rank seperti halaman
     * pemantauan (indeks floor(0,95·(n−1)) dari urutan naik).
     *
     * Sebaran per ember menunjukkan ember mana yang memuat peringkat itu dan
     * urutan ke berapa di dalamnya; lalu satu kueri membaca hanya rentang biaya
     * ember itu lewat indeks biaya. Perbandingannya DECIMAL (CAST), sama dengan
     * pengelompokan ember yang memakai bccomp. Peringkat dihitung atas biaya
     * USD; rupiah dikonversi dengan kurs bulan pertanyaan itu.
     *
     * @param  array{histogram: array<int, int>, n: int}  $stats
     */
    protected function p95(UsageFilter $f, array $stats): ?string
    {
        if ($stats['n'] === 0) {
            return null;
        }

        $rank = (int) floor(0.95 * ($stats['n'] - 1));
        $below = 0;

        foreach ($stats['histogram'] as $bucket => $count) {
            if ($below + $count > $rank) {
                $upper = CostBuckets::upper($bucket);

                $row = $this->questionsIn($f)
                    ->whereRaw('cost_usd >= CAST(? AS DECIMAL(20,10))', [CostBuckets::lower($bucket)])
                    ->when($upper !== null, fn ($q) => $q->whereRaw('cost_usd < CAST(? AS DECIMAL(20,10))', [$upper]))
                    ->orderBy('cost_usd')
                    ->offset($rank - $below)
                    ->limit(1)
                    ->first(['cost_usd', 'tanggal']);

                return $row === null ? null : $this->displayIn(Money::of($row->cost_usd), substr((string) $row->tanggal, 0, 7));
            }

            $below += $count;
        }

        return null;
    }

    // ── Alat bantu ────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    protected function emptyFigures(): array
    {
        return [
            'direct' => [], 'subtree' => [], 'alloc' => [], 'alloc_subtree' => [], 'savings' => [],
            'platform_cost' => [], 'question_cost' => [],
            'calls' => 0, 'subtree_calls' => 0, 'errors' => 0, 'unpriced' => 0,
            'questions' => 0, 'subtree_questions' => 0, 'platform' => 0,
            'input' => 0, 'output' => 0, 'cache_write' => 0, 'cache_read' => 0,
        ];
    }

    /** Tambahkan satu kelompok fakta ke angka langsung atau subtree sebuah simpul. */
    protected function addGroup(array &$node, array $g, string $periode, ?string $share, bool $direct): void
    {
        if ($direct) {
            $this->bagAdd($node['direct'], $periode, $g['cost_usd']);
            $this->bagAdd($node['savings'], $periode, $g['cache_savings_usd']);
            $node['calls'] += $g['calls'];
            $node['errors'] += $g['error_calls'];
            $node['unpriced'] += $g['unpriced_calls'];
            $node['input'] += $g['input_tokens'];
            $node['output'] += $g['output_tokens'];
            $node['cache_write'] += $g['cache_write_tokens'];
            $node['cache_read'] += $g['cache_read_tokens'];

            if ($share !== null) {
                $this->bagAdd($node['alloc'], $periode, $share);
            }

            return;
        }

        $this->bagAdd($node['subtree'], $periode, $g['cost_usd']);
        $node['subtree_calls'] += $g['calls'];

        if ($share !== null) {
            $this->bagAdd($node['alloc_subtree'], $periode, $share);
        }
    }

    /**
     * Id pada jalur yang menerima angka subtree: seluruhnya, atau mulai dari
     * tenant cakupan bila sedang melihat satu subtree.
     *
     * @return list<int>
     */
    protected function chain(string $path, ?int $scope): array
    {
        $ids = ChatbotTenant::idsFromPath($path);

        if ($scope === null) {
            return $ids;
        }

        $at = array_search($scope, $ids, true);

        return $at === false ? [] : array_slice($ids, $at);
    }

    /** Anak langsung cakupan di jalur ini (akar bila seluruh organisasi). */
    protected function childOf(string $path, ?int $scope): ?int
    {
        $ids = ChatbotTenant::idsFromPath($path);

        if ($scope === null) {
            return $ids[0] ?? null;
        }

        $at = array_search($scope, $ids, true);

        if ($at === false) {
            return null;
        }

        return $ids[$at + 1] ?? $scope;   // biaya langsung tenant cakupan = garisnya sendiri
    }

    /** @param  array<string, string>|null  $bag */
    protected function bagAdd(?array &$bag, string $periode, mixed $usd): void
    {
        $bag ??= [];
        $bag[$periode] = Money::add($bag[$periode] ?? Money::zero(), Money::of($usd));
    }

    /** @return array<string, string> */
    protected function bagMerge(array $a, array $b): array
    {
        foreach ($b as $periode => $usd) {
            $this->bagAdd($a, $periode, $usd);
        }

        return $a;
    }

    /** Isi kantong dalam mata uang tampilan. */
    protected function display(?array $bag): string
    {
        $total = Money::zero();

        foreach ($bag ?? [] as $periode => $usd) {
            $total = Money::add($total, $this->displayIn($usd, (string) $periode));
        }

        return $total;
    }

    /** Satu jumlah USD milik bulan $periode, dalam mata uang tampilan. */
    protected function displayIn(string $usd, string $periode): string
    {
        if ($this->currency === 'USD') {
            return $usd;
        }

        $rate = $this->fx->rate($periode);

        if ($rate['rate'] === null) {
            $this->fxMissing = true;

            return Money::zero();
        }

        if ($rate['provisional']) {
            $this->provisional[$periode] = (string) $rate['source'];
        }

        return Money::mul($usd, $rate['rate']);
    }

    /** @param  (callable(Builder): mixed)|null  $extra */
    protected function filter(Builder $q, UsageFilter $f, bool $scoped, ?callable $extra): void
    {
        $q->when($scoped && $f->tenant, fn ($q) => $q->where('tenant_path', 'like', ChatbotTenant::subtreePattern($f->tenant->id)))
            ->when($f->model, fn ($q) => $q->where('model', $f->model))
            ->when($f->purpose, fn ($q) => $q->where('purpose', $f->purpose));

        if ($extra !== null) {
            $extra($q);
        }
    }

    /**
     * Rentang hari buku besar sebagai [awal UTC, akhir UTC, kolom tetap].
     * Hari yang berurutan digabung bila dimensi tidak memerlukan tanggal.
     *
     * @param  list<CarbonImmutable>  $days
     * @param  list<string>  $dims
     * @return list<array{0: string, 1: string, 2: array<string, string>}>
     */
    protected function liveRuns(array $days, array $dims): array
    {
        $perDay = in_array('tanggal', $dims, true);
        $perMonth = in_array('periode', $dims, true);
        $runs = [];

        foreach ($days as $day) {
            $constants = array_filter([
                'tanggal' => $perDay ? $day->toDateString() : null,
                'periode' => $perMonth ? $day->format('Y-m') : null,
            ]);
            $last = array_key_last($runs);

            if ($last !== null && ! $perDay && $runs[$last][2] === $constants && $runs[$last][1]->eq($day)) {
                $runs[$last][1] = $day->addDay();

                continue;
            }

            $runs[] = [$day, $day->addDay(), $constants];
        }

        return array_map(fn ($r) => [
            $r[0]->utc()->format('Y-m-d H:i:s'),
            $r[1]->utc()->format('Y-m-d H:i:s'),
            $r[2],
        ], $runs);
    }

    /**
     * Rangkum baris fakta ke butir yang lebih kasar.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $dims
     * @return list<array<string, mixed>>
     */
    protected function rollUp(array $rows, array $dims): array
    {
        $out = [];

        foreach ($rows as $row) {
            $this->merge($out, $dims, $row);
        }

        return array_values($out);
    }

    /** @param  list<string>  $dims */
    protected function merge(array &$out, array $dims, array $row): void
    {
        $key = implode("\x1F", array_map(fn ($d) => (string) ($row[$d] ?? ''), $dims));

        $out[$key] ??= array_intersect_key($row, array_flip($dims))
            + array_fill_keys(self::COUNTS, 0)
            + array_fill_keys(self::MONEY, Money::zero());

        foreach (self::COUNTS as $c) {
            $out[$key][$c] += (int) ($row[$c] ?? 0);
        }

        foreach (self::MONEY as $m) {
            $out[$key][$m] = Money::add($out[$key][$m], Money::of($row[$m] ?? null));
        }
    }
}
