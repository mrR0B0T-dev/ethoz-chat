<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use App\Notifications\BudgetThresholdReached;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Peringatan ambang anggaran — SEKALI per tenant per ambang per periode.
 *
 * Dijalankan setiap kali baris buku besar ditulis, untuk tenant panggilan itu
 * dan seluruh leluhurnya. Jaminan "sekali" datang dari kunci unik
 * chatbot_budget_alerts (tenant, periode, ambang): dari sekian permintaan yang
 * melewati 80% bersamaan, hanya satu yang berhasil menyisipkan barisnya, dan
 * hanya dia yang mengirim email.
 *
 * Email dikirim langsung, bukan lewat antrean: pekerja antrean di sini hanya
 * menyala untuk ekstraksi dokumen. Kejadiannya paling banyak beberapa kali per
 * tenant per bulan. Pengiriman yang gagal ditandai notified_at kosong dan
 * dicoba lagi oleh chatbot:usage-rollup malam berikutnya.
 */
class BudgetAlerts
{
    /** @param  list<int>  $tenantIds  tenant panggilan dan leluhurnya */
    public function check(array $tenantIds, string $periode): void
    {
        $budgets = array_intersect_key(BudgetGuard::budgetsFor($periode), array_flip($tenantIds));
        $budgets = array_filter($budgets, fn (array $b) => $b['thresholds'] !== []);

        if ($budgets === []) {
            return;
        }

        $consumed = DB::table('chatbot_usage_period_totals')
            ->where('periode', $periode)
            ->whereIn('tenant_id', array_keys($budgets))
            ->pluck('subtree_cost_usd', 'tenant_id');

        $sent = DB::table('chatbot_budget_alerts')
            ->where('periode', $periode)
            ->whereIn('tenant_id', array_keys($budgets))
            ->get(['tenant_id', 'threshold'])
            ->map(fn ($a) => $a->tenant_id.':'.$a->threshold)
            ->flip();

        foreach ($budgets as $tenantId => $budget) {
            $used = Money::of($consumed[$tenantId] ?? null);
            $pct = Money::pct($used, $budget['limit_usd']);

            if ($pct === null) {
                continue;
            }

            foreach ($budget['thresholds'] as $threshold) {
                if (isset($sent[$tenantId.':'.$threshold]) || Money::cmp($pct, (string) $threshold, 4) < 0) {
                    continue;
                }

                $this->raise($tenantId, $periode, $threshold, $used, $budget);
            }
        }
    }

    /** Coba lagi peringatan periode ini yang emailnya belum terkirim. */
    public function retryPending(string $periode): int
    {
        if ($this->recipients() === []) {
            return 0;
        }

        $sent = 0;

        foreach (DB::table('chatbot_budget_alerts')->where('periode', $periode)->whereNull('notified_at')->get() as $alert) {
            $budget = BudgetGuard::budgetsFor($periode)[(int) $alert->tenant_id] ?? null;

            if ($budget !== null && $this->notify((int) $alert->id, (int) $alert->tenant_id, $periode, (int) $alert->threshold, Money::of($alert->consumed_usd), $budget)) {
                $sent++;
            }
        }

        return $sent;
    }

    /** @return list<string> */
    public function recipients(): array
    {
        return array_values(array_filter((array) config('chatbot.usage.alert_recipients')));
    }

    /** @param  array{limit_usd: string, mode: string}  $budget */
    protected function raise(int $tenantId, string $periode, int $threshold, string $used, array $budget): void
    {
        $inserted = DB::table('chatbot_budget_alerts')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'periode' => $periode,
            'threshold' => $threshold,
            'consumed_usd' => $used,
            'limit_usd' => $budget['limit_usd'],
            'recipients' => json_encode($this->recipients()),
            'created_at' => now(),
        ]);

        // 0 = permintaan lain sudah lebih dulu mencatat ambang ini.
        if ($inserted !== 1) {
            return;
        }

        $id = (int) DB::table('chatbot_budget_alerts')
            ->where(['tenant_id' => $tenantId, 'periode' => $periode, 'threshold' => $threshold])
            ->value('id');

        Log::warning('Biaya: ambang anggaran terlampaui.', [
            'tenant_id' => $tenantId, 'periode' => $periode, 'ambang' => $threshold, 'terpakai_usd' => $used,
        ]);

        $this->notify($id, $tenantId, $periode, $threshold, $used, $budget);
    }

    /** @param  array{limit_usd: string, mode: string}  $budget */
    protected function notify(int $alertId, int $tenantId, string $periode, int $threshold, string $used, array $budget): bool
    {
        $recipients = $this->recipients();
        $tenant = ChatbotTenant::find($tenantId);

        if ($recipients === [] || $tenant === null) {
            return false;   // tercatat dan tampil di dasbor, tanpa email
        }

        try {
            Notification::route('mail', $recipients)->notify(new BudgetThresholdReached(
                tenantNama: (string) $tenant->nama,
                tenantKode: (string) $tenant->kode,
                tenantId: $tenantId,
                periode: $periode,
                threshold: $threshold,
                consumedUsd: $used,
                limitUsd: $budget['limit_usd'],
                mode: $budget['mode'],
            ));
        } catch (\Throwable $e) {
            Log::error('Biaya: email peringatan anggaran gagal dikirim; dicoba lagi malam ini.', [
                'alert_id' => $alertId, 'error' => $e->getMessage(),
            ]);

            return false;
        }

        DB::table('chatbot_budget_alerts')->where('id', $alertId)->update(['notified_at' => now()]);

        return true;
    }
}
