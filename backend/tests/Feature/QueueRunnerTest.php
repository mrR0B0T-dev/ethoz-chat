<?php

namespace Tests\Feature;

use App\Services\QueueRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pekerja antrean otomatis.
 *
 * Yang diuji di sini KEPUTUSANNYA, bukan proses yang benar-benar dijalankan:
 * spawn() ditimpa agar pengujian tidak pernah menyalakan proses sungguhan.
 */
class QueueRunnerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'chatbot.auto_worker.enabled' => true,
            'chatbot.auto_worker.spawn_window' => 15,
        ]);

        Cache::flush();
    }

    /** Perekam: mencatat kalau spawn dipanggil, tanpa menjalankan apa pun. */
    protected function runner(): QueueRunner
    {
        return new class extends QueueRunner
        {
            public int $spawned = 0;

            protected function spawn(): bool
            {
                $this->spawned++;

                return true;
            }
        };
    }

    protected function queueJob(array $overrides = []): void
    {
        DB::table('jobs')->insert($overrides + [
            'queue' => config('chatbot.extraction.queue'),
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);
    }

    public function test_pekerja_dinyalakan_saat_ada_pekerjaan_menunggu(): void
    {
        $this->queueJob();
        $runner = $this->runner();

        $this->assertTrue($runner->ensure());
        $this->assertSame(1, $runner->spawned);
    }

    public function test_antrean_kosong_tidak_menyalakan_apa_pun(): void
    {
        $runner = $this->runner();

        $this->assertFalse($runner->ensure());
        $this->assertSame(0, $runner->spawned);
    }

    public function test_tidak_menyalakan_pekerja_kedua_saat_sudah_ada_yang_bekerja(): void
    {
        // Satu pekerjaan sedang dipegang pekerja yang masih hidup.
        $this->queueJob(['reserved_at' => time(), 'attempts' => 1]);
        $this->queueJob();

        $runner = $this->runner();

        $this->assertFalse($runner->ensure());
        $this->assertSame(0, $runner->spawned);
    }

    public function test_unggahan_beruntun_hanya_memicu_satu_proses(): void
    {
        // Satu pekerja menguras seluruh antrean; tiga unggahan sekaligus tidak
        // perlu menyalakan tiga proses.
        $this->queueJob();
        $runner = $this->runner();

        $runner->ensure();
        $this->queueJob();
        $runner->ensure();
        $this->queueJob();
        $runner->ensure();

        $this->assertSame(1, $runner->spawned);
    }

    public function test_setelah_jendela_peredam_lewat_pekerja_boleh_dinyalakan_lagi(): void
    {
        // Pekerja sebelumnya berhenti karena antrean kosong; unggahan
        // berikutnya harus tetap terjemput.
        $this->queueJob();
        $runner = $this->runner();
        $runner->ensure();

        Cache::flush();          // menirukan jendela peredam yang kedaluwarsa
        $runner->ensure();

        $this->assertSame(2, $runner->spawned);
    }

    public function test_pekerja_otomatis_bisa_dimatikan(): void
    {
        config(['chatbot.auto_worker.enabled' => false]);
        $this->queueJob();

        $runner = $this->runner();

        $this->assertFalse($runner->ensure());
        $this->assertSame(0, $runner->spawned);
    }

    public function test_driver_selain_database_tidak_dinyalakan(): void
    {
        // Redis/SQS punya pekerjanya sendiri; tabel `jobs` pun tidak dipakai.
        config(['queue.default' => 'redis']);

        $runner = $this->runner();

        $this->assertFalse($runner->enabled());
        $this->assertFalse($runner->ensure());
        $this->assertSame(0, $runner->spawned);
        $this->assertNull($runner->health()['pending']);
    }

    public function test_pekerjaan_yatim_tidak_dianggap_sedang_dikerjakan(): void
    {
        // Dipegang jauh lebih lama daripada timeout => pekerjanya sudah mati,
        // jadi pekerja baru justru harus dinyalakan.
        $this->queueJob([
            'reserved_at' => time() - ((int) config('chatbot.extraction.timeout') + 600),
            'attempts' => 1,
        ]);
        $this->queueJob();

        $runner = $this->runner();
        $health = $runner->health();

        $this->assertSame(1, $health['orphaned']);
        $this->assertFalse($health['working']);
        $this->assertTrue($runner->ensure());
    }
}
