<?php

namespace App\Console\Commands;

use App\Models\ChatbotEmployeeProfile;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Impor data kepegawaian (blok <employee_context>) dari berkas CSV HC.
 *
 * Sumber produksinya kelak sinkronisasi HCMS. Sampai itu ada, HC cukup
 * mengekspor satu berkas: kolom `email` (penghubung ke akun login) ditambah
 * kolom profil apa pun di ChatbotEmployeeProfile::FIELDS. Pemisah koma atau
 * titik koma (bawaan Excel berbahasa Indonesia) dikenali sendiri.
 *
 * Isi berkas adalah POTRET: sel kosong mengosongkan kolomnya ("tidak
 * diketahui"), bukan mempertahankan nilai lama — data usang lebih berbahaya
 * daripada data yang diakui tidak ada.
 */
class ImportEmployeeProfiles extends Command
{
    protected $signature = 'chatbot:import-profiles
        {file : Berkas CSV dengan kolom email dan kolom profil}
        {--dry-run : Periksa berkas tanpa menyimpan apa pun}';

    protected $description = 'Impor data kepegawaian untuk simulasi perhitungan dari berkas CSV';

    private const DATE_FIELDS = ['tanggal_bergabung', 'tanggal_pengangkatan'];

    /** Kolom bilangan bulat beserta batas wajarnya. */
    private const INT_FIELDS = [
        'hari_kerja_per_minggu' => [1, 7],
        'cuti_tahunan_terpakai' => [0, 366],
        'cuti_tahunan_pending' => [0, 366],
        'cuti_besar_terpakai' => [0, 366],
    ];

    public function handle(): int
    {
        $path = (string) $this->argument('file');

        if (! is_readable($path)) {
            $this->error("Berkas tidak bisa dibaca: {$path}");

            return self::FAILURE;
        }

        $handle = fopen($path, 'r');
        $first = (string) fgets($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        rewind($handle);

        $header = array_map(
            fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))),
            fgetcsv($handle, 0, $delimiter) ?: [],
        );

        if (! in_array('email', $header, true)) {
            $this->error('Kolom "email" wajib ada — kolom itulah yang menghubungkan baris ke akun pegawai.');
            fclose($handle);

            return self::FAILURE;
        }

        $known = array_values(array_intersect($header, ChatbotEmployeeProfile::FIELDS));
        $ignored = array_values(array_diff($header, ChatbotEmployeeProfile::FIELDS, ['email']));

        if ($ignored !== []) {
            $this->warn('Kolom tidak dikenal, diabaikan: '.implode(', ', $ignored));
        }

        $created = 0;
        $updated = 0;
        $unknownEmails = [];
        $invalid = [];
        $line = 1;

        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $line++;

            if ($row === [null] || trim(implode('', $row)) === '') {
                continue; // baris kosong
            }

            $cells = array_combine($header, array_pad(array_slice($row, 0, count($header)), count($header), ''));
            $email = strtolower(trim((string) $cells['email']));
            $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

            if ($user === null) {
                $unknownEmails[] = "baris {$line}: {$email}";

                continue;
            }

            try {
                $data = $this->clean($cells, $known);
            } catch (Throwable $e) {
                $invalid[] = "baris {$line} ({$email}): {$e->getMessage()}";

                continue;
            }

            if ($this->option('dry-run')) {
                continue;
            }

            $profile = ChatbotEmployeeProfile::updateOrCreate(['user_id' => $user->id], $data);
            $profile->wasRecentlyCreated ? $created++ : $updated++;
        }

        fclose($handle);

        foreach ($unknownEmails as $message) {
            $this->line("  <fg=yellow>email tidak dikenal</> {$message}");
        }

        foreach ($invalid as $message) {
            $this->line("  <fg=red>tidak sah</> {$message}");
        }

        $this->info($this->option('dry-run')
            ? 'Mode --dry-run: tidak ada yang disimpan.'
            : "Selesai: {$created} profil dibuat, {$updated} diperbarui.");
        $this->line('Email tidak dikenal: '.count($unknownEmails).' · baris tidak sah: '.count($invalid));

        return $invalid === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Rapikan satu baris; lempar galat dengan pesan yang bisa dibaca HC bila
     * nilainya tidak masuk akal.
     *
     * @param  array<string, string>  $cells
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    protected function clean(array $cells, array $fields): array
    {
        $data = [];

        foreach ($fields as $field) {
            $raw = trim((string) ($cells[$field] ?? ''));

            if ($raw === '') {
                $data[$field] = null;

                continue;
            }

            if (in_array($field, self::DATE_FIELDS, true)) {
                $data[$field] = $this->date($raw, $field);
            } elseif (isset(self::INT_FIELDS[$field])) {
                [$min, $max] = self::INT_FIELDS[$field];

                if (! ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
                    throw new \InvalidArgumentException("{$field} harus bilangan bulat {$min}–{$max}, tertulis \"{$raw}\"");
                }

                $data[$field] = (int) $raw;
            } else {
                $data[$field] = $raw;
            }
        }

        return $data;
    }

    /**
     * Tanggal "2026-03-20", "20/03/2026", "5/3/2026", atau "20-03-2026" →
     * "2026-03-20". Tanggal mustahil (31/02/2026) ditolak, bukan digeser
     * diam-diam ke bulan berikutnya.
     */
    protected function date(string $raw, string $field): string
    {
        foreach (['Y-m-d', 'd/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $raw);
            } catch (Throwable) {
                continue;
            }

            if ($date !== false && $date->format($format) === $raw) {
                return $date->toDateString();
            }
        }

        throw new \InvalidArgumentException("{$field} bukan tanggal yang sah, tertulis \"{$raw}\" (pakai 2026-03-20 atau 20/03/2026)");
    }
}
