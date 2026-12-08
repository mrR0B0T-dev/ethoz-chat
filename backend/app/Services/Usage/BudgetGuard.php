<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Apakah panggilan oleh pegawai ini boleh berjalan seperti biasa?
 *
 * Anggaran berlaku untuk seluruh subtree pemiliknya: anggaran group
 * membatasi semua unit di bawahnya. Yang diperiksa adalah anggaran tenant
 * pegawai SEKARANG beserta seluruh leluhurnya, untuk bulan berjalan (WIB).
 *
 * Pemakaian dibaca dari chatbot_usage_period_totals — total berjalan yang
 * diperbarui setiap baris buku besar ditulis — tidak pernah dengan
 * menjumlahkan buku besar per permintaan. Tenant tanpa anggaran penegak
 * (downgrade/block) bahkan tidak memicu kueri: daftar anggaran di-cache.
 *
 * Penegakan baru berlaku setelah pemakaian mencapai 100% batas. Ambang lain
 * (mis. 80%) hanya untuk peringatan — lihat BudgetAlerts.
 */
class BudgetGuard
{
    public const CACHE_PREFIX = 'chatbot.usage.budgets.';

    public function __construct(protected TenantResolver $tenants) {}

    public function decide(?User $user): BudgetDecision
    {
        if ($user === null) {
            return new BudgetDecision;   // pekerjaan latar tidak dibatasi
        }

        $tenant = $this->tenants->resolve($user);
        $periode = self::periode(now());
        $chain = array_flip(ChatbotTenant::idsFromPath($tenant->path));

        $enforcing = array_filter(
            array_intersect_key(self::budgetsFor($periode), $chain),
            fn (array $budget) => $budget['mode'] !== 'alert_only',
        );

        if ($enforcing === []) {
            return new BudgetDecision($tenant->id);
        }

        $consumed = DB::table('chatbot_usage_period_totals')
            ->where('periode', $periode)
            ->whereIn('tenant_id', array_keys($enforcing))
            ->pluck('subtree_cost_usd', 'tenant_id');

        $blocked = null;
        $downgrade = null;

        foreach ($enforcing as $tenantId => $budget) {
            if (Money::cmp(Money::of($consumed[$tenantId] ?? null), $budget['limit_usd']) < 0) {
                continue;
            }

            if ($budget['mode'] === 'block') {
                $blocked ??= $tenantId;
            } else {
                $downgrade ??= $tenantId;
            }
        }

        if ($blocked !== null) {
            return new BudgetDecision($tenant->id, blocked: true, budgetTenantId: $blocked);
        }

        $fallback = (string) config('chatbot.usage.fallback_model');

        if ($downgrade !== null && $fallback !== '') {
            return new BudgetDecision($tenant->id, downgradeTo: $fallback, budgetTenantId: $downgrade);
        }

        return new BudgetDecision($tenant->id);
    }

    /**
     * Anggaran satu periode, di-cache per periode.
     *
     * @return array<int, array{limit_usd: string, thresholds: list<int>, mode: string}>
     */
    public static function budgetsFor(string $periode): array
    {
        return Cache::remember(self::CACHE_PREFIX.$periode, 300, fn () => DB::table('chatbot_tenant_budgets')
            ->where('periode', $periode)
            ->get()
            ->mapWithKeys(fn ($b) => [(int) $b->tenant_id => [
                'limit_usd' => Money::of($b->limit_usd, 4),
                'thresholds' => self::thresholds(json_decode((string) $b->thresholds, true)),
                'mode' => (string) $b->mode,
            ]])
            ->all());
    }

    /** @return list<int> persen ambang, unik dan terurut */
    public static function thresholds(mixed $value): array
    {
        $values = array_values(array_unique(array_filter(
            array_map('intval', is_array($value) ? $value : []),
            fn (int $pct) => $pct > 0 && $pct <= 1000,
        )));
        sort($values);

        return $values;
    }

    public static function flush(string $periode): void
    {
        Cache::forget(self::CACHE_PREFIX.$periode);
    }

    /** Periode anggaran (YYYY-MM) menurut kalender WIB. */
    public static function periode(CarbonInterface $at): string
    {
        return $at->copy()->timezone((string) config('chatbot.timezone'))->format('Y-m');
    }
}
