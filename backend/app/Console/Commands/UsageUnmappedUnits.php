<?php

namespace App\Console\Commands;

use App\Models\ChatbotTenant;
use App\Services\Usage\Money;
use App\Services\Usage\TenantResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daftar setiap `users.unit_kerja` yang belum punya alias tenant.
 *
 * Pegawai di unit-unit ini tercatat di "Belum Terpetakan" sampai aliasnya
 * dibuat. Ejaan yang berbeda dihitung terpisah — "Finance & Accounting" dan
 * "Finance and Accounting" sama-sama perlu dipetakan (ke tenant yang sama).
 *
 * --template menulis berkas CSV siap isi untuk chatbot:import-tenants.
 */
class UsageUnmappedUnits extends Command
{
    protected $signature = 'chatbot:usage-unmapped
        {--template= : Tulis templat CSV untuk chatbot:import-tenants ke berkas ini}';

    protected $description = 'Daftar unit kerja pegawai yang belum dipetakan ke struktur organisasi biaya';

    public function handle(TenantResolver $tenants): int
    {
        $unmapped = DB::table('users')
            ->whereNotNull('unit_kerja')
            ->where('unit_kerja', '<>', '')
            ->groupBy('unit_kerja')
            ->selectRaw('unit_kerja, COUNT(*) as pegawai')
            ->get()
            ->filter(fn ($row) => $tenants->tenantFor($row->unit_kerja) === null)
            ->groupBy(fn ($row) => TenantResolver::key($row->unit_kerja))
            ->map(fn ($rows) => [
                'unit_kerja' => TenantResolver::normalize($rows->first()->unit_kerja),
                'pegawai' => $rows->sum('pegawai'),
            ]);

        // Biaya yang sudah terlanjur tercatat di "Belum Terpetakan", per ejaan.
        $costs = DB::table('chatbot_usage_ledger')
            ->where('tenant_id', $tenants->unmappedId())
            ->groupBy('unit_kerja_raw')
            ->selectRaw('unit_kerja_raw, COUNT(*) as panggilan, SUM(cost_usd) as biaya')
            ->get()
            ->keyBy(fn ($row) => TenantResolver::key($row->unit_kerja_raw));

        $blank = DB::table('users')->where(fn ($q) => $q->whereNull('unit_kerja')->orWhere('unit_kerja', ''))->count();

        if ($unmapped->isEmpty()) {
            $this->info('Semua unit kerja pegawai sudah dipetakan.');
        } else {
            $this->table(
                ['Unit kerja', 'Pegawai', 'Panggilan tercatat', 'Biaya tercatat (USD)'],
                $unmapped->sortByDesc('pegawai')->map(fn ($u, $key) => [
                    $u['unit_kerja'],
                    $u['pegawai'],
                    (int) ($costs[$key]->panggilan ?? 0),
                    Money::format(Money::of($costs[$key]->biaya ?? null), 4),
                ])->values()->all(),
            );

            $this->warn($unmapped->count().' ejaan unit kerja belum dipetakan.');
        }

        if ($blank > 0) {
            $this->line("Pegawai tanpa unit kerja sama sekali: {$blank} — biayanya tercatat di \"Belum Terpetakan\" sampai datanya dilengkapi di HCMS.");
        }

        if ($path = $this->option('template')) {
            $this->writeTemplate((string) $path, $unmapped->pluck('unit_kerja')->all());
        }

        return self::SUCCESS;
    }

    /** @param  list<string>  $values */
    protected function writeTemplate(string $path, array $values): void
    {
        $handle = fopen($path, 'w');

        if ($handle === false) {
            $this->error("Berkas tidak bisa ditulis: {$path}");

            return;
        }

        // BOM + titik koma: dibuka rapi oleh Excel berbahasa Indonesia.
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['kode', 'nama', 'tipe', 'kode_induk', 'unit_kerja'], ';');

        foreach (ChatbotTenant::query()->where('tipe', '<>', ChatbotTenant::SYSTEM_TYPE)->orderBy('path')->get() as $tenant) {
            fputcsv($handle, [
                $tenant->kode,
                $tenant->nama,
                $tenant->tipe,
                $tenant->parent?->kode ?? '',
                $tenant->aliases()->pluck('unit_kerja_value')->implode('|'),
            ], ';');
        }

        foreach ($values as $value) {
            // Baris yang perlu dilengkapi: kode dan Group-nya.
            fputcsv($handle, ['', $value, ChatbotTenant::DEPARTMENT, '', $value], ';');
        }

        fclose($handle);

        $this->info("Templat ditulis ke {$path}. Lengkapi kolom kode dan kode_induk (kode Group-nya) — atau ganti tipenya menjadi group — lalu jalankan chatbot:import-tenants.");
    }
}
