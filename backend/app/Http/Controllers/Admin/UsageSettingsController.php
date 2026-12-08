<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatbotFxRate;
use App\Models\ChatbotModelPrice;
use App\Models\ChatbotTenant;
use App\Models\ChatbotTenantAlias;
use App\Models\ChatbotTenantBudget;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\Money;
use App\Services\Usage\TenantResolver;
use App\Services\Usage\UsageAudit;
use App\Services\Usage\UsageFormat;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Pengaturan biaya: struktur tenant, pemetaan unit kerja, tarif model, kurs,
 * dan anggaran. Setiap perubahan tercatat di jejak audit.
 *
 * Tarif dan kurs berversi: tarif yang sudah dipakai buku besar tidak bisa
 * diubah atau dihapus — perubahan harga adalah versi baru dengan tanggal
 * berlaku baru, sehingga biaya lama tidak ikut bergeser.
 */
class UsageSettingsController extends Controller
{
    /** Pesan validasi berbahasa Indonesia untuk aturan yang dipakai di sini. */
    private const MESSAGES = [
        'required' => ':attribute wajib diisi.',
        'string' => ':attribute harus berupa teks.',
        'max' => ':attribute terlalu panjang.',
        'numeric' => ':attribute harus angka.',
        'min' => ':attribute terlalu kecil.',
        'integer' => ':attribute harus bilangan bulat.',
        'in' => ':attribute tidak dikenal.',
        'regex' => 'Format :attribute tidak sah.',
        'exists' => ':attribute tidak ditemukan.',
        'unique' => ':attribute sudah dipakai.',
        'date' => ':attribute harus tanggal.',
        'date_format' => ':attribute harus tanggal YYYY-MM-DD.',
        'boolean' => ':attribute harus ya atau tidak.',
    ];

    private const RATE_RULE = ['required', 'regex:/^\d{1,6}([.,]\d{1,6})?$/'];

    /** Pesan untuk aturan dua tingkat: Group di atas, Department di bawahnya. */
    private const LEVEL_MESSAGES = [
        'parent_id.required_if' => 'Pilih Group untuk Department ini.',
        'parent_id.prohibited_if' => 'Group selalu di tingkat teratas. Pilih tipe Department bila unit ini bagian dari sebuah Group.',
        'parent_id.exists' => 'Group tidak ditemukan.',
    ];

    public function show(Request $request)
    {
        $periode = $this->periode($request->query('periode')) ?? BudgetGuard::periode(now());

        $tenants = ChatbotTenant::inTreeOrder(ChatbotTenant::query()->withCount(['aliases', 'children'])->get());

        // Unit yang pernah tercatat biaya tidak bisa dihapus. Total periode
        // memuat setiap leluhur setiap panggilan, jadi daftar ini cukup dibaca
        // dari sana; pemeriksaan lengkapnya ada di ChatbotTenant::deletionBlocker().
        $withHistory = DB::table('chatbot_usage_period_totals')->distinct()->pluck('tenant_id')
            ->merge(DB::table('chatbot_usage_period_lines')->distinct()->pluck('tenant_id'))
            ->map(fn ($id) => (int) $id)->flip();

        $prices = ChatbotModelPrice::query()->orderBy('model')->orderByDesc('effective_from')->get();
        $referenced = DB::table('chatbot_usage_ledger')->whereIn('price_id', $prices->pluck('id'))
            ->distinct()->pluck('price_id')->map(fn ($id) => (int) $id)->flip();

        return view('admin.usage-settings', [
            'periode' => $periode,
            'tenants' => $tenants,
            'orgTenants' => $tenants->reject->isSystem()->values(),
            'groups' => $tenants->filter->isGroup()->sortBy('nama')->values(),
            'withHistory' => $withHistory,
            'aliases' => ChatbotTenantAlias::query()->with('tenant:id,kode,nama')->orderBy('unit_kerja_value')->get(),
            'unmapped' => $this->unmappedValues(),
            'prices' => $prices->groupBy('model'),
            'referenced' => $referenced,
            'rates' => ChatbotFxRate::query()->orderByDesc('periode')->limit(24)->get(),
            'budgets' => ChatbotTenantBudget::query()->with('tenant:id,kode,nama')->where('periode', $periode)->get()
                ->sortBy(fn ($b) => $b->tenant?->nama)->values(),
            'config' => [
                'recipients' => count((array) config('chatbot.usage.alert_recipients')),
                'fallback' => (string) config('chatbot.usage.fallback_model'),
                'viewers' => count((array) config('chatbot.usage.per_user_viewers')),
                'admin_key' => filled(config('services.anthropic.admin_key')),
                'tolerance' => (string) config('chatbot.usage.reconcile_tolerance_pct'),
            ],
        ]);
    }

    // ── Tenant ────────────────────────────────────────────────────────

    public function storeTenant(Request $request)
    {
        $data = $request->validate([
            'kode' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('chatbot_tenants', 'kode')],
            'nama' => 'required|string|max:150',
            'tipe' => ['required', Rule::in(array_keys(ChatbotTenant::TYPES))],
            'parent_id' => $this->parentRules(),
        ], self::MESSAGES + self::LEVEL_MESSAGES, $this->attributes());

        try {
            $tenant = ChatbotTenant::create([
                'kode' => strtoupper($data['kode']),
                'nama' => $data['nama'],
                'tipe' => $data['tipe'],
                'parent_id' => $this->parentFor($data),
            ]);
        } catch (DomainException $e) {
            return back()->withErrors(['parent_id' => $e->getMessage()])->withInput();
        }

        UsageAudit::log($request->user(), 'ubah_tenant', 'tenant:'.$tenant->id, ['aksi' => 'buat'] + $data, $request);

        return back()->with('status', "{$tenant->typeLabel()} {$tenant->nama} ditambahkan.");
    }

    public function updateTenant(Request $request, ChatbotTenant $tenant)
    {
        abort_if($tenant->isSystem(), 422, 'Platform / Sistem dan Belum Terpetakan tidak bisa diubah.');

        $data = $request->validate([
            'nama' => 'required|string|max:150',
            'tipe' => ['required', Rule::in(array_keys(ChatbotTenant::TYPES))],
            'parent_id' => $this->parentRules(),
            'is_active' => 'nullable|boolean',
        ], self::MESSAGES + self::LEVEL_MESSAGES, $this->attributes());

        $before = $tenant->only(['nama', 'tipe', 'parent_id', 'is_active', 'path']);

        try {
            $tenant->update([
                'nama' => $data['nama'],
                'tipe' => $data['tipe'],
                'parent_id' => $this->parentFor($data),
                'is_active' => $request->boolean('is_active'),
            ]);
        } catch (DomainException $e) {
            return back()->withErrors(['parent_id' => $e->getMessage()])->withInput();
        }

        UsageAudit::log($request->user(), 'ubah_tenant', 'tenant:'.$tenant->id, [
            'sebelum' => $before,
            'sesudah' => $tenant->fresh()->only(['nama', 'tipe', 'parent_id', 'is_active', 'path']),
        ], $request);

        $moved = $before['parent_id'] !== $tenant->parent_id
            ? ' Riwayat biayanya tetap di Group lama; hanya pertanyaan berikutnya yang mengikuti susunan baru.'
            : '';

        return back()->with('status', "{$tenant->typeLabel()} {$tenant->nama} diperbarui.{$moved}");
    }

    /** Group selalu di tingkat teratas; Department wajib di bawah sebuah Group. */
    protected function parentRules(): array
    {
        return [
            'nullable', 'integer',
            'required_if:tipe,'.ChatbotTenant::DEPARTMENT,
            'prohibited_if:tipe,'.ChatbotTenant::GROUP,
            Rule::exists('chatbot_tenants', 'id')->where('tipe', ChatbotTenant::GROUP),
        ];
    }

    protected function parentFor(array $data): ?int
    {
        return $data['tipe'] === ChatbotTenant::DEPARTMENT ? (int) $data['parent_id'] : null;
    }

    public function destroyTenant(Request $request, ChatbotTenant $tenant)
    {
        $before = $tenant->only(['kode', 'nama', 'tipe', 'parent_id', 'path']);
        $aliases = $tenant->aliases()->pluck('unit_kerja_value')->all();
        $budgets = ChatbotTenantBudget::query()->where('tenant_id', $tenant->id)->count();

        try {
            DB::transaction(fn () => $tenant->delete());
        } catch (DomainException $e) {
            return back()->withErrors(['tenant' => $e->getMessage()]);
        } catch (QueryException) {
            // Kunci tamu riwayat menolak — jaring terakhir di belakang deletionBlocker().
            return back()->withErrors(['tenant' => "{$tenant->nama} masih dipakai riwayat biaya, jadi tidak bisa dihapus."]);
        }

        UsageAudit::log($request->user(), 'ubah_tenant', 'tenant:'.$tenant->id, ['aksi' => 'hapus'] + $before + [
            'pemetaan' => $aliases,
            'anggaran' => $budgets,
        ], $request);

        $beserta = array_filter([
            $aliases === [] ? null : count($aliases).' pemetaan unit kerja',
            $budgets === 0 ? null : $budgets.' anggaran',
        ]);

        $message = "{$tenant->typeLabel()} {$tenant->nama} dihapus".($beserta === [] ? '.' : ', beserta '.implode(' dan ', $beserta).'.');

        if ($aliases !== []) {
            $message .= ' Pegawai dengan unit kerja itu kini tercatat di Belum Terpetakan sampai dipetakan ulang.';
        }

        return back()->with('status', $message);
    }

    // ── Alias unit kerja ──────────────────────────────────────────────

    public function storeAlias(Request $request)
    {
        $data = $request->validate([
            'unit_kerja_value' => 'required|string|max:255',
            'tenant_id' => ['required', 'integer', Rule::exists('chatbot_tenants', 'id')->whereNot('tipe', ChatbotTenant::SYSTEM_TYPE)],
        ], self::MESSAGES, $this->attributes());

        $value = TenantResolver::normalize($data['unit_kerja_value']);
        $key = TenantResolver::key($value);

        // Pencocokan tidak peka huruf besar-kecil, jadi keunikannya juga.
        $existing = ChatbotTenantAlias::query()->get()->first(fn ($a) => TenantResolver::key($a->unit_kerja_value) === $key);

        if ($existing !== null) {
            return back()->withErrors(['unit_kerja_value' => "\"{$value}\" sudah dipetakan ke {$existing->tenant?->nama}."])->withInput();
        }

        $alias = ChatbotTenantAlias::create(['unit_kerja_value' => $value, 'tenant_id' => (int) $data['tenant_id']]);
        UsageAudit::log($request->user(), 'petakan_unit', $value, ['tenant_id' => $alias->tenant_id], $request);

        return back()->with('status', "\"{$value}\" dipetakan ke {$alias->tenant->nama}. Pertanyaan berikutnya langsung tercatat di sana; "
            .'riwayat di Belum Terpetakan ikut pindah setelah tombol Pindahkan riwayat ditekan.');
    }

    public function destroyAlias(Request $request, ChatbotTenantAlias $alias)
    {
        $alias->delete();
        UsageAudit::log($request->user(), 'hapus_alias', $alias->unit_kerja_value, ['tenant_id' => $alias->tenant_id], $request);

        return back()->with('status', "Pemetaan \"{$alias->unit_kerja_value}\" dihapus. Riwayatnya tidak berubah.");
    }

    // ── Tarif ─────────────────────────────────────────────────────────

    public function storePrice(Request $request)
    {
        $rules = [
            'model' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9][a-z0-9.\-]*$/'],
            'effective_from' => 'required|date_format:Y-m-d',
            'source' => 'nullable|string|max:255',
            'tier_threshold_tokens' => 'nullable|integer|min:1',
        ];

        foreach (array_keys(ChatbotModelPrice::RATES) as $column) {
            $rules[$column] = self::RATE_RULE;
            $rules['tier_'.$column] = ['nullable', 'required_with:tier_threshold_tokens', 'regex:/^\d{1,6}([.,]\d{1,6})?$/'];
        }

        $data = $request->validate($rules, self::MESSAGES + [
            'required_with' => ':attribute wajib diisi bila ambang jenjang diisi.',
        ], $this->attributes());

        $effective = CarbonImmutable::createFromFormat('!Y-m-d', $data['effective_from'], 'UTC')->format('Y-m-d H:i:s');

        if (ChatbotModelPrice::query()->where('model', $data['model'])->where('effective_from', $effective)->exists()) {
            return back()->withErrors(['effective_from' => 'Model ini sudah punya tarif dengan tanggal berlaku yang sama.'])->withInput();
        }

        $row = ['model' => $data['model'], 'effective_from' => $effective, 'source' => $data['source'] ?? null, 'created_by' => $request->user()->id];
        $row['tier_threshold_tokens'] = $data['tier_threshold_tokens'] ?? null;

        foreach (array_keys(ChatbotModelPrice::RATES) as $column) {
            $row[$column] = $this->rate($data[$column]);
            $row['tier_'.$column] = $row['tier_threshold_tokens'] === null ? null : $this->rate($data['tier_'.$column] ?? null);
        }

        $price = ChatbotModelPrice::create($row);
        UsageAudit::log($request->user(), 'ubah_tarif', $price->model, ['aksi' => 'versi_baru', 'id' => $price->id] + $row, $request);

        return back()->with('status', "Tarif {$price->model} berlaku sejak ".UsageFormat::date($price->effective_from).' (00.00 UTC) ditambahkan. Biaya sebelum tanggal itu tidak berubah.');
    }

    public function destroyPrice(Request $request, ChatbotModelPrice $price)
    {
        if ($price->isReferenced()) {
            return back()->withErrors(['price' => 'Tarif ini sudah dipakai untuk menghitung biaya, jadi tidak bisa dihapus. Tambahkan versi baru bila harganya berubah.']);
        }

        $price->delete();
        UsageAudit::log($request->user(), 'ubah_tarif', $price->model, ['aksi' => 'hapus', 'id' => $price->id], $request);

        return back()->with('status', "Versi tarif {$price->model} yang belum pernah dipakai dihapus.");
    }

    // ── Kurs ──────────────────────────────────────────────────────────

    public function storeFx(Request $request)
    {
        $data = $request->validate([
            'periode' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'usd_to_idr' => ['required', 'regex:/^\d{1,9}([.,]\d{1,4})?$/'],
            'source' => 'nullable|string|max:255',
        ], self::MESSAGES, $this->attributes());

        if (DB::table('chatbot_usage_periods')->where('periode', $data['periode'])->where('status', 'closed')->exists()) {
            return back()->withErrors(['periode' => 'Periode ini sudah ditutup — kursnya sudah dibekukan. Buka kembali periodenya bila perlu.'])->withInput();
        }

        $rate = Money::of(str_replace(',', '.', $data['usd_to_idr']), 4);
        ChatbotFxRate::query()->updateOrCreate(['periode' => $data['periode']], [
            'usd_to_idr' => $rate, 'source' => $data['source'] ?? null, 'created_by' => $request->user()->id,
        ]);
        UsageAudit::log($request->user(), 'ubah_kurs', $data['periode'], ['usd_to_idr' => $rate, 'sumber' => $data['source'] ?? null], $request);

        return back()->with('status', 'Kurs '.UsageFormat::periode($data['periode']).' disimpan: Rp'.Money::format($rate, 2).' per US$1.');
    }

    // ── Anggaran ──────────────────────────────────────────────────────

    public function storeBudget(Request $request)
    {
        $data = $request->validate([
            'tenant_id' => ['required', 'integer', Rule::exists('chatbot_tenants', 'id')],
            'periode' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'limit_usd' => ['required', 'regex:/^\d{1,10}([.,]\d{1,4})?$/'],
            'thresholds' => ['required', 'regex:/^\s*\d{1,3}(\s*,\s*\d{1,3})*\s*$/'],
            'mode' => ['required', Rule::in(array_keys(ChatbotTenantBudget::MODES))],
        ], self::MESSAGES, $this->attributes());

        $limit = Money::of(str_replace(',', '.', $data['limit_usd']), 4);

        if (Money::isZero($limit)) {
            return back()->withErrors(['limit_usd' => 'Batas anggaran harus lebih dari nol.'])->withInput();
        }

        if ($data['mode'] === 'downgrade' && blank(config('chatbot.usage.fallback_model'))) {
            return back()->withErrors(['mode' => 'Model cadangan belum diatur (CHATBOT_BUDGET_FALLBACK_MODEL).'])->withInput();
        }

        $thresholds = BudgetGuard::thresholds(explode(',', $data['thresholds']));

        $budget = ChatbotTenantBudget::query()->updateOrCreate(
            ['tenant_id' => (int) $data['tenant_id'], 'periode' => $data['periode']],
            ['limit_usd' => $limit, 'thresholds' => $thresholds, 'mode' => $data['mode'], 'created_by' => $request->user()->id],
        );

        UsageAudit::log($request->user(), 'ubah_anggaran', 'tenant:'.$budget->tenant_id.'@'.$budget->periode, [
            'limit_usd' => $limit, 'ambang' => $thresholds, 'mode' => $data['mode'],
        ], $request);

        return back()->with('status', "Anggaran {$budget->tenant->nama} untuk ".UsageFormat::periode($budget->periode).' disimpan.');
    }

    public function copyBudgets(Request $request)
    {
        $data = $request->validate(['periode' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']], self::MESSAGES, $this->attributes());
        $target = $data['periode'];
        $source = CarbonImmutable::createFromFormat('!Y-m', $target)->subMonth()->format('Y-m');
        $copied = 0;

        foreach (ChatbotTenantBudget::query()->where('periode', $source)->get() as $budget) {
            $created = ChatbotTenantBudget::query()->firstOrCreate(
                ['tenant_id' => $budget->tenant_id, 'periode' => $target],
                ['limit_usd' => $budget->limit_usd, 'thresholds' => $budget->thresholds, 'mode' => $budget->mode, 'created_by' => $request->user()->id],
            );
            $copied += $created->wasRecentlyCreated ? 1 : 0;
        }

        UsageAudit::log($request->user(), 'ubah_anggaran', 'salin:'.$source.'→'.$target, ['disalin' => $copied], $request);

        return back()->with('status', "{$copied} anggaran disalin dari ".UsageFormat::periode($source).'. Anggaran yang sudah ada tidak ditimpa.');
    }

    public function destroyBudget(Request $request, ChatbotTenantBudget $budget)
    {
        $budget->delete();
        UsageAudit::log($request->user(), 'ubah_anggaran', 'tenant:'.$budget->tenant_id.'@'.$budget->periode, ['aksi' => 'hapus'], $request);

        return back()->with('status', 'Anggaran dihapus.');
    }

    // ── Alat bantu ────────────────────────────────────────────────────

    /** @return list<array{value: string, employees: int}> unit kerja pegawai tanpa alias */
    protected function unmappedValues(): array
    {
        $resolver = app(TenantResolver::class);

        return DB::table('users')->whereNotNull('unit_kerja')->where('unit_kerja', '<>', '')
            ->groupBy('unit_kerja')->selectRaw('unit_kerja, COUNT(*) as n')->get()
            ->filter(fn ($u) => $resolver->tenantFor($u->unit_kerja) === null)
            ->groupBy(fn ($u) => TenantResolver::key($u->unit_kerja))
            ->map(fn ($rows) => ['value' => TenantResolver::normalize($rows->first()->unit_kerja), 'employees' => (int) $rows->sum('n')])
            ->sortByDesc('employees')->values()->all();
    }

    protected function rate(?string $value): ?string
    {
        return $value === null || $value === '' ? null : Money::of(str_replace(',', '.', $value), 6);
    }

    protected function periode(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }

    /** @return array<string, string> */
    protected function attributes(): array
    {
        $attributes = [
            'kode' => 'Kode', 'nama' => 'Nama', 'tipe' => 'Tipe', 'parent_id' => 'Group', 'is_active' => 'Aktif',
            'unit_kerja_value' => 'Unit kerja', 'tenant_id' => 'Unit',
            'model' => 'Model', 'effective_from' => 'Berlaku sejak', 'source' => 'Sumber',
            'tier_threshold_tokens' => 'Ambang jenjang', 'periode' => 'Periode', 'usd_to_idr' => 'Kurs',
            'limit_usd' => 'Batas (USD)', 'thresholds' => 'Ambang peringatan', 'mode' => 'Mode',
        ];

        foreach (ChatbotModelPrice::RATES as $column => $label) {
            $attributes[$column] = 'Tarif '.mb_strtolower($label);
            $attributes['tier_'.$column] = 'Tarif jenjang '.mb_strtolower($label);
        }

        return $attributes;
    }
}
