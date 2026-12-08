<?php

namespace Tests\Feature;

use App\Models\ChatbotEmployeeProfile;
use App\Models\User;
use App\Services\EmployeeContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Blok <employee_context> untuk simulasi perhitungan, dan impor datanya.
 *
 * Yang dijaga: nilai yang tidak tercatat ditulis "tidak diketahui" — tidak
 * pernah dikosongkan atau ditebak — dan blok itu hanya memuat data pegawai
 * yang sedang bertanya.
 */
class EmployeeContextTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    protected array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    protected function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'profil').'.csv';
        file_put_contents($path, $content);
        $this->temp[] = $path;

        return $path;
    }

    protected function render(?User $user): string
    {
        return app(EmployeeContext::class)->render($user);
    }

    public function test_data_pegawai_dirender_lengkap(): void
    {
        $user = User::factory()->create(['name' => 'Dewi Lestari']);
        ChatbotEmployeeProfile::create([
            'user_id' => $user->id,
            'nip_hcms' => '20190123',
            'level_jabatan' => 'Staff',
            'status_kepegawaian' => 'Pegawai Tetap',
            'tanggal_bergabung' => '2019-03-20',
            'tanggal_pengangkatan' => '2020-03-20',
            'hari_kerja_per_minggu' => 5,
            'cuti_tahunan_terpakai' => 4,
            'cuti_tahunan_pending' => 0,
            'cuti_besar_terpakai' => 2,
        ]);

        $block = $this->render($user);

        foreach ([
            'Nama: Dewi Lestari',
            'NIP HCMS: 20190123',
            'Level jabatan: Staff',
            'Status kepegawaian: Pegawai Tetap',
            'Tanggal bergabung: 2019-03-20',
            'Tanggal pengangkatan: 2020-03-20',
            'Hari kerja per minggu: 5',
            'Cuti tahunan terpakai tahun ini: 4 hari',
            // Nol adalah nilai yang tercatat, bukan "tidak diketahui".
            'Cuti tahunan menunggu persetujuan: 0 hari',
            'Cuti besar terpakai: 2 hari',
        ] as $line) {
            $this->assertStringContainsString($line, $block);
        }

        $this->assertStringStartsWith('<employee_context>', $block);
        $this->assertStringEndsWith('</employee_context>', $block);
    }

    public function test_nilai_yang_tidak_tercatat_ditulis_tidak_diketahui(): void
    {
        // Pegawai tanpa profil: hanya namanya yang diketahui dari akun login.
        $block = $this->render(User::factory()->create(['name' => 'Budi']));

        $this->assertStringContainsString('Nama: Budi', $block);
        $this->assertStringContainsString('Level jabatan: tidak diketahui', $block);
        // Satuan "hari" tidak ditempelkan pada nilai yang tidak diketahui.
        $this->assertStringContainsString('Cuti tahunan terpakai tahun ini: tidak diketahui', $block);
        $this->assertStringNotContainsString('tidak diketahui hari', $block);
        $this->assertStringContainsString('never guess it', $block);
    }

    public function test_tanpa_pegawai_semua_tidak_diketahui(): void
    {
        // Pratinjau admin: tidak ada pegawai yang bertanya.
        $block = $this->render(null);

        $this->assertStringContainsString('Nama: tidak diketahui', $block);
        $this->assertStringContainsString('NIP HCMS: tidak diketahui', $block);
    }

    public function test_hanya_data_pegawai_yang_bertanya(): void
    {
        $lain = User::factory()->create(['name' => 'Rekan Lain']);
        ChatbotEmployeeProfile::create(['user_id' => $lain->id, 'nip_hcms' => '99999999', 'level_jabatan' => 'Group Head']);

        $block = $this->render(User::factory()->create(['name' => 'Penanya']));

        $this->assertStringNotContainsString('99999999', $block);
        $this->assertStringNotContainsString('Group Head', $block);
        $this->assertStringNotContainsString('Rekan Lain', $block);
    }

    // ── Impor CSV dari HC ─────────────────────────────────────────

    public function test_impor_csv_membuat_dan_memperbarui_profil(): void
    {
        $dewi = User::factory()->create(['email' => 'dewi@bdp.co.id']);
        $budi = User::factory()->create(['email' => 'budi@bdp.co.id']);
        ChatbotEmployeeProfile::create(['user_id' => $budi->id, 'level_jabatan' => 'Staff', 'nip_hcms' => 'lama']);

        // Pemisah titik koma (Excel Indonesia), BOM, huruf besar pada email,
        // dan tiga bentuk tanggal yang lazim.
        $file = $this->csv("\xEF\xBB\xBF".implode("\n", [
            'email;nip_hcms;level_jabatan;status_kepegawaian;tanggal_bergabung;tanggal_pengangkatan;hari_kerja_per_minggu;cuti_tahunan_terpakai',
            'DEWI@bdp.co.id;20190123;Section Head;Pegawai Tetap;20/03/2019;2020-03-20;5;4',
            'budi@bdp.co.id;;Staff;Pegawai Kontrak;5/3/2026;;5;0',
        ]));

        $this->artisan('chatbot:import-profiles', ['file' => $file])
            ->expectsOutputToContain('Selesai: 1 profil dibuat, 1 diperbarui.')
            ->assertSuccessful();

        $p = ChatbotEmployeeProfile::where('user_id', $dewi->id)->firstOrFail();
        $this->assertSame('Section Head', $p->level_jabatan);
        $this->assertSame('2019-03-20', $p->tanggal_bergabung->toDateString());
        $this->assertSame('2020-03-20', $p->tanggal_pengangkatan->toDateString());
        $this->assertSame(4, $p->cuti_tahunan_terpakai);

        $b = ChatbotEmployeeProfile::where('user_id', $budi->id)->firstOrFail();
        $this->assertSame('2026-03-05', $b->tanggal_bergabung->toDateString());
        // Potret, bukan penambalan: sel kosong mengosongkan nilai lama.
        $this->assertNull($b->nip_hcms);
        $this->assertSame(0, $b->cuti_tahunan_terpakai);
    }

    public function test_baris_tidak_sah_dan_email_asing_dilaporkan_tanpa_disimpan(): void
    {
        User::factory()->create(['email' => 'dewi@bdp.co.id']);
        User::factory()->create(['email' => 'eka@bdp.co.id']);

        $file = $this->csv(implode("\n", [
            'email,level_jabatan,tanggal_bergabung,cuti_tahunan_terpakai,kolom_aneh',
            'dewi@bdp.co.id,Staff,31/02/2026,3,x',      // tanggal mustahil
            'eka@bdp.co.id,Staff,2026-01-10,tiga,x',     // bukan bilangan
            'siapa@bdp.co.id,Staff,2026-01-10,3,x',      // tidak punya akun
        ]));

        $this->artisan('chatbot:import-profiles', ['file' => $file])
            ->expectsOutputToContain('Kolom tidak dikenal, diabaikan: kolom_aneh')
            ->expectsOutputToContain('baris 2 (dewi@bdp.co.id): tanggal_bergabung bukan tanggal yang sah')
            ->expectsOutputToContain('baris 3 (eka@bdp.co.id): cuti_tahunan_terpakai harus bilangan bulat')
            ->expectsOutputToContain('baris 4: siapa@bdp.co.id')
            ->assertFailed();

        $this->assertSame(0, ChatbotEmployeeProfile::count());
    }

    public function test_dry_run_tidak_menyimpan_apa_pun(): void
    {
        User::factory()->create(['email' => 'dewi@bdp.co.id']);
        $file = $this->csv("email,level_jabatan\ndewi@bdp.co.id,Staff\n");

        $this->artisan('chatbot:import-profiles', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('Mode --dry-run')
            ->assertSuccessful();

        $this->assertSame(0, ChatbotEmployeeProfile::count());
    }

    public function test_berkas_tanpa_kolom_email_ditolak(): void
    {
        $file = $this->csv("nip_hcms,level_jabatan\n123,Staff\n");

        $this->artisan('chatbot:import-profiles', ['file' => $file])
            ->expectsOutputToContain('Kolom "email" wajib ada')
            ->assertFailed();
    }
}
