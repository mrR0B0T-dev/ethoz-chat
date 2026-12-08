<?php

namespace App\Console\Commands;

use App\Models\ChatbotTenant;
use App\Models\ChatbotTenantAlias;
use App\Services\Usage\TenantResolver;
use App\Services\Usage\UsageAudit;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Impor struktur organisasi biaya dan alias unit kerjanya dari CSV.
 *
 * Kolom: kode;nama;tipe;kode_induk;unit_kerja
 *   kode        kunci unit (unik). Unit dengan kode yang sudah ada diperbarui.
 *   tipe        group | department
 *   kode_induk  kosong untuk Group; untuk Department wajib berisi kode Group-nya,
 *               yang boleh muncul di baris mana pun dalam berkas.
 *   unit_kerja  ejaan users.unit_kerja yang dipetakan ke unit ini, dipisah "|".
 *
 * Memindahkan Department ke Group lain berlaku untuk panggilan BERIKUTNYA —
 * riwayat di buku besar tetap di jalur lamanya. Alias yang sudah menunjuk
 * unit lain dipindah dan dilaporkan.
 *
 * Templatnya bisa dibuat dengan chatbot:usage-unmapped --template=berkas.csv.
 */
class ImportTenants extends Command
{
    protected $signature = 'chatbot:import-tenants
        {file : Berkas CSV kode;nama;tipe;kode_induk;unit_kerja}
        {--dry-run : Periksa berkas tanpa menyimpan apa pun}';

    protected $description = 'Impor struktur organisasi biaya dan pemetaan unit kerja dari CSV';

    public function handle(): int
    {
        $rows = $this->read((string) $this->argument('file'));

        if ($rows === null) {
            return self::FAILURE;
        }

        $errors = $this->validate($rows);

        foreach ($errors as $error) {
            $this->line("  <fg=red>tidak sah</> {$error}");
        }

        if ($errors !== []) {
            $this->error('Tidak ada yang disimpan. Perbaiki berkasnya lalu jalankan lagi.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info('Mode --dry-run: '.count($rows).' baris sah, tidak ada yang disimpan.');

            return self::SUCCESS;
        }

        $stats = ['dibuat' => 0, 'diperbarui' => 0, 'dipindah' => 0, 'alias_baru' => 0, 'alias_dipindah' => 0];

        try {
            DB::transaction(function () use ($rows, &$stats) {
                $aliases = ChatbotTenantAlias::query()->get()
                    ->keyBy(fn (ChatbotTenantAlias $a) => TenantResolver::key($a->unit_kerja_value));

                // Induk lebih dulu: urutkan menurut kedalaman di dalam berkas.
                foreach ($this->topological($rows) as $row) {
                    $parentId = $row['kode_induk'] === '' ? null
                        : (int) ChatbotTenant::query()->where('kode', $row['kode_induk'])->value('id');

                    $tenant = ChatbotTenant::query()->firstWhere('kode', $row['kode']);

                    if ($tenant === null) {
                        $tenant = ChatbotTenant::create(['kode' => $row['kode'], 'nama' => $row['nama'], 'tipe' => $row['tipe'], 'parent_id' => $parentId]);
                        $stats['dibuat']++;
                    } else {
                        $moved = $tenant->parent_id !== $parentId;
                        $tenant->fill(['nama' => $row['nama'], 'tipe' => $row['tipe'], 'parent_id' => $parentId]);

                        if ($tenant->isDirty()) {
                            $tenant->save();
                            $stats[$moved ? 'dipindah' : 'diperbarui']++;
                        }
                    }

                    foreach ($row['unit_kerja'] as $value) {
                        $key = TenantResolver::key($value);
                        $alias = $aliases[$key] ?? null;

                        if ($alias === null) {
                            $aliases[$key] = ChatbotTenantAlias::create(['tenant_id' => $tenant->id, 'unit_kerja_value' => $value]);
                            $stats['alias_baru']++;
                        } elseif ((int) $alias->tenant_id !== $tenant->id) {
                            $this->line("  <fg=yellow>pemetaan dipindah</> \"{$value}\" → {$row['kode']}");
                            $alias->update(['tenant_id' => $tenant->id]);
                            $stats['alias_dipindah']++;
                        }
                    }
                }
            });
        } catch (DomainException $e) {
            // Mis. induk baru ternyata keturunannya sendiri di basis data.
            $this->error($e->getMessage().' Tidak ada yang disimpan.');

            return self::FAILURE;
        }

        UsageAudit::log(null, 'impor_tenant', basename((string) $this->argument('file')), $stats);

        $this->info(sprintf(
            'Selesai: %d unit dibuat, %d diperbarui, %d dipindah induk; %d pemetaan unit kerja baru, %d dipindah.',
            ...array_values($stats),
        ));
        $this->line('Riwayat di "Belum Terpetakan" yang kini sudah terpetakan bisa dipindahkan dengan: php artisan chatbot:usage-backfill');

        return self::SUCCESS;
    }

    /** @return list<array{line: int, kode: string, nama: string, tipe: string, kode_induk: string, unit_kerja: list<string>}>|null */
    protected function read(string $path): ?array
    {
        if (! is_readable($path)) {
            $this->error("Berkas tidak bisa dibaca: {$path}");

            return null;
        }

        $handle = fopen($path, 'r');
        $first = (string) fgets($handle);
        $delimiter = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
        rewind($handle);

        $header = array_map(
            fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))),
            fgetcsv($handle, 0, $delimiter) ?: [],
        );

        foreach (['kode', 'nama', 'tipe'] as $required) {
            if (! in_array($required, $header, true)) {
                $this->error("Kolom \"{$required}\" wajib ada.");
                fclose($handle);

                return null;
            }
        }

        $rows = [];
        $line = 1;

        while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
            $line++;

            if ($cells === [null] || trim(implode('', $cells)) === '') {
                continue;
            }

            $row = array_combine($header, array_pad(array_slice($cells, 0, count($header)), count($header), ''));

            $rows[] = [
                'line' => $line,
                'kode' => strtoupper(trim((string) $row['kode'])),
                'nama' => trim((string) $row['nama']),
                'tipe' => strtolower(trim((string) $row['tipe'])),
                'kode_induk' => strtoupper(trim((string) ($row['kode_induk'] ?? ''))),
                'unit_kerja' => array_values(array_filter(array_map(
                    fn ($v) => TenantResolver::normalize($v),
                    explode('|', (string) ($row['unit_kerja'] ?? '')),
                ), 'strlen')),
            ];
        }

        fclose($handle);

        return $rows;
    }

    /** @return list<string> */
    protected function validate(array $rows): array
    {
        $errors = [];
        $codes = array_count_values(array_column($rows, 'kode'));
        $existing = ChatbotTenant::query()->pluck('tipe', 'kode');
        // Tipe menurut berkas lebih dulu — berkas ini yang akan berlaku.
        $types = array_column($rows, 'tipe', 'kode') + $existing->all();
        $aliases = [];

        foreach ($rows as $row) {
            $at = "baris {$row['line']}";

            if (! preg_match('/^[A-Z0-9][A-Z0-9._-]{0,49}$/', $row['kode'])) {
                $errors[] = "{$at}: kode \"{$row['kode']}\" hanya boleh huruf, angka, titik, minus, garis bawah (maks. 50).";
            } elseif ($codes[$row['kode']] > 1) {
                $errors[] = "{$at}: kode {$row['kode']} muncul lebih dari sekali.";
            } elseif (($existing[$row['kode']] ?? null) === ChatbotTenant::SYSTEM_TYPE) {
                $errors[] = "{$at}: {$row['kode']} adalah unit sistem (Platform / Sistem atau Belum Terpetakan) dan tidak bisa diimpor.";
            }

            if ($row['nama'] === '' || mb_strlen($row['nama']) > 150) {
                $errors[] = "{$at}: nama wajib diisi (maks. 150 karakter).";
            }

            // Dua tingkat saja: Group tanpa induk, Department di bawah Group.
            if (! array_key_exists($row['tipe'], ChatbotTenant::TYPES)) {
                $errors[] = "{$at}: tipe harus group atau department, tertulis \"{$row['tipe']}\".";
            } elseif ($row['tipe'] === ChatbotTenant::GROUP) {
                if ($row['kode_induk'] !== '') {
                    $errors[] = "{$at}: {$row['kode']} adalah Group, jadi kode_induk harus kosong.";
                }
            } elseif ($row['kode_induk'] === '') {
                $errors[] = "{$at}: Department wajib punya kode_induk (kode Group-nya).";
            } elseif (! isset($types[$row['kode_induk']])) {
                $errors[] = "{$at}: kode_induk {$row['kode_induk']} tidak ada di berkas maupun di basis data.";
            } elseif ($types[$row['kode_induk']] !== ChatbotTenant::GROUP) {
                $errors[] = "{$at}: kode_induk {$row['kode_induk']} bukan Group.";
            }

            foreach ($row['unit_kerja'] as $value) {
                $key = TenantResolver::key($value);

                if (mb_strlen($value) > 255) {
                    $errors[] = "{$at}: unit kerja \"{$value}\" lebih dari 255 karakter.";
                } elseif (isset($aliases[$key]) && $aliases[$key] !== $row['kode']) {
                    $errors[] = "{$at}: unit kerja \"{$value}\" juga dipetakan ke {$aliases[$key]}.";
                }

                $aliases[$key] = $row['kode'];
            }
        }

        if ($errors === []) {
            try {
                $this->topological($rows);
            } catch (DomainException $e) {
                $errors[] = $e->getMessage();
            }
        }

        return $errors;
    }

    /**
     * Baris berurutan induk-dulu. Induk yang sudah ada di basis data dianggap
     * sudah tersedia.
     */
    protected function topological(array $rows): array
    {
        $pending = array_values($rows);
        $ready = ChatbotTenant::query()->pluck('kode')->flip()->all();
        $inFile = array_flip(array_column($rows, 'kode'));
        $out = [];

        while ($pending !== []) {
            $progress = false;

            foreach ($pending as $i => $row) {
                $parent = $row['kode_induk'];

                // Induk yang ada di berkas harus diproses dulu walau sudah ada
                // di basis data — induknya sendiri mungkin ikut berubah.
                if ($parent === '' || (isset($ready[$parent]) && (! isset($inFile[$parent]) || in_array($parent, array_column($out, 'kode'), true)))) {
                    $out[] = $row;
                    $ready[$row['kode']] = true;
                    unset($pending[$i]);
                    $progress = true;
                }
            }

            if (! $progress) {
                throw new DomainException('Berkas memuat lingkaran induk: '.implode(', ', array_column($pending, 'kode')).'.');
            }
        }

        return $out;
    }
}
