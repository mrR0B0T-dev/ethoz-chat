<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Menjalankan pekerja antrean sendiri saat ada pekerjaan menunggu.
 *
 * Tanpa ini, ekstraksi dokumen baru berjalan kalau ada yang mengetik
 * `php artisan queue:work` — langkah manual yang gampang terlupa dan membuat
 * unggahan berhenti di status "Antre" tanpa batas.
 *
 * Yang dijalankan adalah pekerja BERUMUR PENDEK: `--stop-when-empty` membuatnya
 * berhenti sendiri begitu antrean habis, jadi tidak ada proses menganggur yang
 * ditinggalkan. Prosesnya dilepas dari permintaan HTTP, sehingga unggahan tetap
 * langsung dibalas dan konsol tidak ikut tertahan.
 *
 * Di produksi yang sudah memakai supervisor/systemd, matikan lewat
 * CHATBOT_AUTO_WORKER=false — pekerja bawaan sistem sudah menanganinya.
 */
class QueueRunner
{
    /** Kunci penanda agar satu ledakan unggahan tidak memicu banyak proses. */
    private const SPAWN_KEY = 'chatbot:auto-worker-spawned';

    public function enabled(): bool
    {
        return (bool) config('chatbot.auto_worker.enabled')
            && config('queue.default') === 'database';
    }

    /**
     * Nyalakan pekerja bila memang ada yang perlu dikerjakan.
     *
     * @return bool true bila proses baru dijalankan.
     */
    public function ensure(): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $health = $this->health();

        // Tidak ada antrean, atau sudah ada yang mengerjakan — tidak perlu.
        if (($health['pending'] ?? 0) < 1 || ($health['working'] ?? false)) {
            return false;
        }

        // Beberapa unggahan sekaligus tidak perlu memicu beberapa proses:
        // satu pekerja menguras seluruh antrean. Jendela ini pendek supaya
        // pekerjaan yang masuk sesaat setelah pekerja berhenti tetap terjemput
        // pada pemeriksaan status berikutnya.
        $window = max(1, (int) config('chatbot.auto_worker.spawn_window'));

        if (! Cache::add(self::SPAWN_KEY, true, $window)) {
            return false;
        }

        return $this->spawn();
    }

    /**
     * Jalankan `queue:work` terlepas dari proses PHP saat ini.
     *
     * Sengaja TIDAK memakai Symfony Process: destruktornya menghentikan proses
     * anak begitu objeknya dibuang, sehingga pekerja ikut mati saat permintaan
     * HTTP selesai — persis yang harus dihindari di sini.
     */
    protected function spawn(): bool
    {
        $php = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;

        $command = sprintf(
            '%s %s queue:work --queue=%s --stop-when-empty --tries=%d --no-interaction',
            escapeshellarg($php),
            escapeshellarg(base_path('artisan')),
            escapeshellarg((string) config('chatbot.extraction.queue')),
            max(1, (int) config('chatbot.extraction.tries')),
        );

        try {
            if (str_starts_with(strtoupper(PHP_OS_FAMILY), 'WIN')) {
                if (! function_exists('popen')) {
                    return $this->cannotSpawn('popen() dimatikan di server ini.');
                }
                // start /B: proses baru tanpa jendela dan tanpa menunggu.
                $handle = popen('start /B "" '.$command.' >NUL 2>&1', 'r');
                if ($handle === false) {
                    return $this->cannotSpawn('popen() gagal menjalankan perintah.');
                }
                pclose($handle);
            } else {
                if (! function_exists('exec')) {
                    return $this->cannotSpawn('exec() dimatikan di server ini.');
                }
                exec($command.' > /dev/null 2>&1 &');
            }
        } catch (\Throwable $e) {
            return $this->cannotSpawn($e->getMessage());
        }

        Log::info('Antrean: pekerja otomatis dijalankan.');

        return true;
    }

    protected function cannotSpawn(string $reason): bool
    {
        // Bukan kegagalan fatal: dokumen tetap antre, dan konsol sudah punya
        // peringatan "antrean tidak berjalan" beserta perintah manualnya.
        Log::warning('Antrean: pekerja otomatis tidak bisa dijalankan.', ['alasan' => $reason]);

        Cache::forget(self::SPAWN_KEY);

        return false;
    }

    /**
     * Kesehatan antrean ekstraksi — dipakai konsol dan penentu perlu-tidaknya
     * menyalakan pekerja.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $driver = (string) config('queue.default');

        // Hanya driver database yang antreannya bisa diperiksa lewat tabel.
        // Untuk redis/sqs/sync, statusnya tidak diketahui — jangan menebak.
        if ($driver !== 'database') {
            return [
                'driver' => $driver,
                'auto_worker' => false,
                'pending' => null,
                'working' => null,
                'orphaned' => null,
                'stalled' => null,
                'oldest_seconds' => null,
            ];
        }

        $jobs = DB::table((string) config('queue.connections.database.table', 'jobs'))
            ->where('queue', (string) config('chatbot.extraction.queue'));

        $pending = (clone $jobs)->whereNull('reserved_at')->count();
        $oldest = (clone $jobs)->whereNull('reserved_at')->min('created_at');
        $age = $oldest ? max(0, time() - (int) $oldest) : null;

        /*
         | Pekerjaan yang "dipegang" lebih lama daripada batas waktunya sendiri
         | berarti pekerjanya mati di tengah jalan (mis. kehabisan memori):
         | tidak ada yang mengerjakannya, tetapi antrean tetap menguncinya
         | sampai retry_after lewat.
         */
        $orphanAfter = (int) config('chatbot.extraction.timeout') + 60;
        $orphaned = (clone $jobs)
            ->whereNotNull('reserved_at')
            ->where('reserved_at', '<=', time() - $orphanAfter)
            ->count();

        $reserved = (clone $jobs)->whereNotNull('reserved_at')->count();
        $working = ($reserved - $orphaned) > 0;

        $stalled = $orphaned > 0
            || ($pending > 0
                && ! $working
                && $age !== null
                && $age >= (int) config('chatbot.extraction.stalled_after', 60));

        return [
            'driver' => $driver,
            'auto_worker' => $this->enabled(),
            'pending' => $pending,
            'working' => $working,
            'orphaned' => $orphaned,
            'stalled' => $stalled,
            'oldest_seconds' => $age,
        ];
    }
}
