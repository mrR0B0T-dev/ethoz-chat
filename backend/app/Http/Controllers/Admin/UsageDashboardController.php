<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatbotTenant;
use App\Models\ChatbotUsageEntry;
use App\Models\ChatbotUsagePeriod;
use App\Models\User;
use App\Services\Usage\CostReconciler;
use App\Services\Usage\FxRates;
use App\Services\Usage\Money;
use App\Services\Usage\PeriodCloser;
use App\Services\Usage\UsageAudit;
use App\Services\Usage\UsageBackfill;
use App\Services\Usage\UsageFilter;
use App\Services\Usage\UsageFormat;
use App\Services\Usage\UsageReport;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Dasbor atribusi biaya: /admin/chatbot/usage.
 *
 * Angka per tenant terbuka bagi manage-chatbot. Apa pun yang menyebut
 * pegawai — nama di rincian pertanyaan, halaman per pegawai, ekspor per
 * pegawai — butuh view-usage-per-user, dan setiap aksesnya dicatat. Bila
 * pencatatan gagal, aksesnya ditolak.
 */
class UsageDashboardController extends Controller
{
    public function index(Request $request, UsageReport $report)
    {
        $filter = UsageFilter::fromRequest($request);
        $data = $report->build($filter);

        return view('admin.usage', $data + [
            'filter' => $filter,
            'tenantOptions' => $this->tenantOptions(),
            'modelOptions' => $this->modelOptions($data['models'], $filter),
            'canPerUser' => Gate::allows('view-usage-per-user'),
        ]);
    }

    /** Seluruh panggilan satu pertanyaan — tempat putaran alat yang lepas kendali terlihat. */
    public function turn(Request $request, string $turn, FxRates $fx)
    {
        $calls = ChatbotUsageEntry::query()
            ->with(['tenant:id,kode,nama', 'price:id,model,effective_from'])
            ->where('turn_id', $turn)
            ->orderBy('created_at')->orderBy('id')
            ->get();

        abort_if($calls->isEmpty(), 404);

        $employee = null;
        $userId = $calls->first(fn ($c) => $c->user_id !== null)?->user_id;

        if ($userId !== null && Gate::allows('view-usage-per-user')) {
            $this->audit($request, 'lihat_per_pegawai', 'turn:'.$turn, ['user_id' => $userId]);
            $employee = User::query()->find($userId, ['id', 'name', 'email', 'nip', 'unit_kerja']);
        }

        $periode = $calls->first()->created_at->copy()->timezone(UsageFilter::tz())->format('Y-m');

        return view('admin.usage-turn', [
            'turn' => $turn,
            'calls' => $calls,
            'employee' => $employee,
            'canPerUser' => Gate::allows('view-usage-per-user'),
            'total' => Money::sum($calls->map(fn ($c) => Money::of($c->cost_usd))),
            'rate' => $fx->rate($periode),
            'back' => url()->previous() !== url()->current() ? url()->previous() : route('admin.usage.index'),
        ]);
    }

    /** Biaya per pegawai dalam rentang — hanya view-usage-per-user, setiap akses dicatat. */
    public function employees(Request $request)
    {
        $filter = UsageFilter::fromRequest($request);
        $this->audit($request, 'lihat_per_pegawai', 'daftar', $filter->query());

        $rows = $this->employeeTotals($filter)
            ->orderByRaw('SUM(t.cost_usd) DESC')
            ->limit(200)
            ->get();

        return view('admin.usage-employees', ['filter' => $filter, 'rows' => $rows]);
    }

    /**
     * CSV biaya per tenant per bulan. Tanpa identitas pegawai, kecuali
     * per_pegawai=1 DAN pemanggilnya memegang view-usage-per-user.
     */
    public function export(Request $request, UsageReport $report, FxRates $fx)
    {
        $filter = UsageFilter::fromRequest($request);
        $perEmployee = $request->boolean('per_pegawai');

        if ($perEmployee) {
            abort_unless(Gate::allows('view-usage-per-user'), 403);
            $this->audit($request, 'ekspor_per_pegawai', $filter->from->toDateString().'..'.$filter->to->toDateString(), $filter->query());
        } else {
            UsageAudit::log($request->user(), 'ekspor_tenant', $filter->from->toDateString().'..'.$filter->to->toDateString(), $filter->query(), $request);
        }

        $rows = $perEmployee ? $this->employeeRows($filter, $fx) : $this->tenantRows($filter, $report, $fx);
        $name = sprintf('biaya-ethoz-chat-%s-%s%s.csv', $filter->from->format('Ymd'), $filter->to->format('Ymd'), $perEmployee ? '-per-pegawai' : '');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            // BOM + titik koma + koma desimal: dibuka rapi oleh Excel berbahasa Indonesia.
            fwrite($out, "\xEF\xBB\xBF");

            foreach ($rows as $row) {
                fputcsv($out, $row, ';');
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function close(Request $request, string $periode, PeriodCloser $closer)
    {
        try {
            $closer->close($periode, $request->user());
        } catch (DomainException $e) {
            return back()->withErrors(['periode' => $e->getMessage()]);
        }

        return back()->with('status', 'Periode '.UsageFormat::periode($periode).' ditutup. Angkanya kini dibekukan.');
    }

    public function reopen(Request $request, string $periode, PeriodCloser $closer)
    {
        $data = $request->validate(['alasan' => 'required|string|min:5|max:255'], [
            'alasan.required' => 'Tuliskan alasan membuka kembali periode — alasan ini masuk jejak audit.',
            'alasan.min' => 'Alasan minimal 5 karakter.',
        ]);

        try {
            $closer->reopen($periode, $request->user(), $data['alasan']);
        } catch (DomainException $e) {
            return back()->withErrors(['periode' => $e->getMessage()]);
        }

        return back()->with('status', 'Periode '.UsageFormat::periode($periode).' dibuka kembali; angkanya kembali dihitung langsung.');
    }

    /** Total faktur Anthropic yang diisi manual (tanpa kunci Admin API). */
    public function invoice(Request $request, string $periode, CostReconciler $reconciler)
    {
        $data = $request->validate([
            'total_usd' => ['required', 'regex:/^\d{1,12}([.,]\d{1,10})?$/'],
            'catatan' => 'nullable|string|max:255',
        ], [
            'total_usd.required' => 'Isi total tagihan dalam US$.',
            'total_usd.regex' => 'Total tagihan harus angka, mis. 1234,56.',
        ]);

        try {
            $reconciler->manual($periode, str_replace(',', '.', $data['total_usd']), $request->user(), $data['catatan'] ?? null);
        } catch (DomainException $e) {
            return back()->withErrors(['total_usd' => $e->getMessage()]);
        }

        return back()->with('status', 'Total tagihan '.UsageFormat::periode($periode).' disimpan.');
    }

    public function backfill(Request $request, UsageBackfill $backfill)
    {
        $result = $backfill->run(actor: $request->user());

        $message = $result['moved'] === 0
            ? 'Belum ada riwayat di Belum Terpetakan yang bisa dipindahkan — petakan unit kerjanya dulu.'
            : sprintf('Riwayat %s panggilan AI (US$%s) dipindahkan ke unitnya.', UsageFormat::number($result['moved']), Money::format($result['cost'], 4));

        if ($result['skipped_closed'] > 0) {
            $message .= sprintf(' %s panggilan AI di bulan yang sudah ditutup tidak ikut dipindahkan.', UsageFormat::number($result['skipped_closed']));
        }

        return back()->with('status', $message);
    }

    // ── Bahan ekspor ──────────────────────────────────────────────────

    /** @return list<list<string>> */
    protected function tenantRows(UsageFilter $filter, UsageReport $report, FxRates $fx): array
    {
        $rows = [[
            'periode', 'kode', 'nama', 'tipe', 'kode_induk', 'status_periode',
            'biaya_langsung_usd', 'biaya_subtree_usd', 'alokasi_platform_usd', 'alokasi_platform_subtree_usd', 'total_dialokasikan_subtree_usd',
            'kurs_usd_idr', 'kurs_sementara',
            'biaya_langsung_idr', 'biaya_subtree_idr', 'alokasi_platform_idr', 'total_dialokasikan_subtree_idr',
            'pertanyaan_subtree', 'panggilan_subtree',
        ]];

        $codes = ChatbotTenant::query()->pluck('kode', 'id');
        $scope = $filter->tenant?->id;

        foreach ($filter->periodes() as $periode) {
            $closed = ChatbotUsagePeriod::query()->where('periode', $periode)->where('status', ChatbotUsagePeriod::CLOSED)->first();
            $rate = $fx->rate($periode);
            $lines = $closed !== null
                ? $this->snapshotLines($closed, $scope)
                : $this->liveLines($report, $periode, $filter->tenant);

            foreach ($lines as $line) {
                $total = Money::add($line['subtree'], $line['alloc_subtree']);
                $idr = fn (string $usd) => $rate['rate'] === null ? '' : $this->csv(Money::mul($usd, $rate['rate']), 2);

                $rows[] = [
                    $periode, $line['kode'], $line['nama'], $line['tipe'],
                    $line['parent'] === null ? '' : (string) ($codes[$line['parent']] ?? ''),
                    $closed !== null ? 'ditutup' : 'terbuka',
                    $this->csv($line['direct'], 6), $this->csv($line['subtree'], 6), $this->csv($line['alloc'], 6),
                    $this->csv($line['alloc_subtree'], 6), $this->csv($total, 6),
                    $rate['rate'] === null ? '' : $this->csv($rate['rate'], 4), $rate['provisional'] ? 'ya' : 'tidak',
                    $idr($line['direct']), $idr($line['subtree']), $idr($line['alloc']), $idr($total),
                    (string) $line['questions'], (string) $line['calls'],
                ];
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    protected function snapshotLines(ChatbotUsagePeriod $period, ?int $scope): array
    {
        return $period->lines()->orderBy('path')->get()
            ->filter(fn ($l) => $scope === null || str_contains((string) $l->path, '/'.$scope.'/'))
            ->map(fn ($l) => [
                'kode' => $l->kode, 'nama' => $l->nama, 'tipe' => $l->tipe, 'parent' => $l->parent_id,
                'direct' => Money::of($l->direct_cost_usd), 'subtree' => Money::of($l->subtree_cost_usd),
                'alloc' => Money::of($l->allocated_usd), 'alloc_subtree' => Money::of($l->allocated_subtree_usd),
                'questions' => $l->subtree_questions, 'calls' => $l->subtree_calls,
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    protected function liveLines(UsageReport $report, string $periode, ?ChatbotTenant $tenant): array
    {
        $month = UsageFilter::month($periode, 'dialokasikan');
        $figures = $report->tenantFigures(new UsageFilter($month->from, $month->to, tenant: $tenant, mode: 'dialokasikan'));
        $tenants = ChatbotTenant::query()->whereIn('id', array_keys($figures['nodes']))->orderBy('path')->get();

        return $tenants->map(fn (ChatbotTenant $t) => [
            'kode' => $t->kode, 'nama' => $t->nama, 'tipe' => $t->tipe, 'parent' => $t->parent_id,
            'direct' => Money::sum($figures['nodes'][$t->id]['direct']),
            'subtree' => Money::sum($figures['nodes'][$t->id]['subtree']),
            'alloc' => Money::sum($figures['nodes'][$t->id]['alloc']),
            'alloc_subtree' => Money::sum($figures['nodes'][$t->id]['alloc_subtree']),
            'questions' => $figures['nodes'][$t->id]['subtree_questions'],
            'calls' => $figures['nodes'][$t->id]['subtree_calls'],
        ])->all();
    }

    /** @return list<list<string>> */
    protected function employeeRows(UsageFilter $filter, FxRates $fx): array
    {
        $rows = [['periode', 'user_id', 'nip', 'nama', 'email', 'tenant_kode', 'pertanyaan', 'biaya_usd', 'biaya_idr', 'kurs_sementara']];

        $data = $this->employeeTotals($filter)
            ->addSelect(DB::raw('SUBSTR(t.tanggal, 1, 7) as periode'), 'c.kode as tenant_kode')
            ->groupByRaw('SUBSTR(t.tanggal, 1, 7)')
            ->groupBy('c.kode')
            ->orderBy('periode')
            ->orderBy('u.name')
            ->get();

        foreach ($data as $r) {
            $rate = $fx->rate($r->periode);
            $usd = Money::of($r->cost_usd);

            $rows[] = [
                $r->periode, (string) $r->user_id, (string) ($r->nip ?? ''), (string) $r->name, (string) $r->email, (string) $r->tenant_kode,
                (string) $r->questions, $this->csv($usd, 6),
                $rate['rate'] === null ? '' : $this->csv(Money::mul($usd, $rate['rate']), 2),
                $rate['provisional'] ? 'ya' : 'tidak',
            ];
        }

        return $rows;
    }

    /** Pertanyaan per pegawai dari ringkasan per pertanyaan — tidak memindai buku besar. */
    protected function employeeTotals(UsageFilter $filter)
    {
        return DB::table('chatbot_usage_turns as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->join('chatbot_tenants as c', 'c.id', '=', 't.tenant_id')
            ->whereBetween('t.tanggal', [$filter->from->toDateString(), $filter->to->toDateString()])
            ->when($filter->tenant, fn ($q) => $q->where('t.tenant_path', 'like', ChatbotTenant::subtreePattern($filter->tenant->id)))
            ->groupBy('t.user_id', 'u.name', 'u.email', 'u.nip', 'u.unit_kerja')
            ->select('t.user_id', 'u.name', 'u.email', 'u.nip', 'u.unit_kerja')
            ->selectRaw('COUNT(*) as questions, SUM(t.calls) as calls, SUM(t.cost_usd) as cost_usd');
    }

    // ── Alat bantu ────────────────────────────────────────────────────

    /** Pilihan unit untuk penyaring: Group, lalu Department-nya yang menjorok. */
    protected function tenantOptions(): array
    {
        return ChatbotTenant::inTreeOrder(ChatbotTenant::query()->get(['id', 'nama', 'kode', 'path', 'tipe', 'parent_id']))
            ->map(fn (ChatbotTenant $t) => ['id' => $t->id, 'label' => str_repeat('— ', $t->depth()).$t->nama.' ('.$t->kode.')'])
            ->all();
    }

    /**
     * Model yang punya tarif, ditambah model yang muncul di rentang ini —
     * tanpa memindai tabel apa pun lagi.
     *
     * @param  list<array<string, mixed>>  $models
     * @return list<string>
     */
    protected function modelOptions(array $models, UsageFilter $filter): array
    {
        return DB::table('chatbot_model_prices')->distinct()->pluck('model')
            ->merge(array_column($models, 'key'))
            ->push($filter->model)
            ->filter()
            ->unique()->sort()->values()->all();
    }

    /** Angka CSV: koma desimal, tanpa pemisah ribuan. */
    protected function csv(string $value, int $decimals): string
    {
        return str_replace('.', ',', Money::round($value, $decimals));
    }

    /** Catat akses data per pegawai; bila tidak bisa dicatat, akses ditolak. */
    protected function audit(Request $request, string $action, string $subject, array $details): void
    {
        try {
            UsageAudit::logOrFail($request->user(), $action, $subject, $details, $request);
        } catch (RuntimeException) {
            abort(503, 'Akses data per pegawai tidak bisa dicatat, jadi tidak dilanjutkan. Coba lagi sebentar.');
        }
    }
}
