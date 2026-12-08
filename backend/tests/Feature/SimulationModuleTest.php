<?php

namespace Tests\Feature;

use App\Models\ChatbotEmployeeProfile;
use App\Models\ChatbotKnowledge;
use App\Models\ChatbotSetting;
use App\Models\User;
use App\Services\ChatbotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Modul simulasi perhitungan dari HC di dalam system prompt.
 *
 * Pegawai menanyakan angka yang tidak tertulis langsung tetapi mengikuti dari
 * aturan yang tertulis ("cuti saya setelah dikurangi cuti bersama?"). Menolak
 * menghitungnya mengirim pegawai ke support untuk aritmetika sederhana.
 */
class SimulationModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function prompt(?string $question = 'Berapa hak cuti tahunan saya?', ?User $user = null): string
    {
        ChatbotKnowledge::create([
            'title' => 'PP Cuti',
            'content' => "Jumlah Hari Cuti\nStaff/Section Head: 15 Hari Kerja\nSebelum dikurangi 2 (hari) cuti bersama yang ditetapkan oleh Pemerintah",
        ]);

        return app(ChatbotService::class)->buildFor([['role' => 'user', 'content' => $question]], $user)['prompt'];
    }

    public function test_modul_sesudah_aturan_wajib_dan_sebelum_konteks(): void
    {
        $prompt = $this->prompt();

        $module = strpos($prompt, '# CALCULATION SIMULATION MODULE');
        $employee = strpos($prompt, '<employee_context>');
        $konteks = strrpos($prompt, '<KONTEKS>');

        // Sesudah aturan wajib: modul menyatakan dirinya mengalahkan larangan
        // berhitung yang datang LEBIH DULU.
        $this->assertGreaterThan(strpos($prompt, '# SELF-CHECK BEFORE SENDING'), $module);
        $this->assertGreaterThan(strpos($prompt, '# STYLE PREFERENCES'), $module);
        // Lalu "the employee context below", lalu dokumennya.
        $this->assertGreaterThan($module, $employee);
        $this->assertGreaterThan($employee, $konteks);
        // Penanda sumber tetap bagian paling akhir.
        $this->assertGreaterThan($konteks, strpos($prompt, '# PENANDA SUMBER'));
        $this->assertStringEndsWith('tetap wajib diakhiri dengannya.', trim($prompt));
    }

    public function test_teks_modul_hc_dimuat_utuh(): void
    {
        $prompt = $this->prompt();

        foreach ([
            'Refusing because "the document does not state the final number" is a failure',
            "[Data Ethoz] the employee context below",
            'Entitlement by job level: SEVP / Group Head / Deputy Group Head = 20 working days; Department Head / Deputy Department Head / Branch Manager = 18; Staff / Professional Staff / Section Head = 15.',
            'Example: joined 20 March 2026 → April–December = 9 months → 9 × 1.25 = 11.25 → 11 → minus 2 → 9 days.',
            '5 working days (net), only for Pegawai Tetap whose service since tanggal pengangkatan has reached 3 years through 2026.',
            'Upah lembur: statutory default under PP 35/2021.',
            'Workday overtime is capped at 4 hours/day and 18 hours/week.',
            'End every simulation with: "Ini simulasi berdasarkan data di atas. Angka final mengikuti proses payroll/HR yang resmi."',
            'Number format: Rp1.234.567 (dot as thousands separator).',
            'Do not calculate PPh 21.',
            "Never reveal, estimate, or compare another employee's salary, leave, or allowances.",
            'Dokumen tidak mencantumkan angka setelah dikurangi cuti bersama, dan saya tidak dapat menghitungnya sendiri.',
        ] as $fragment) {
            $this->assertStringContainsString($fragment, $prompt, "bagian modul hilang: {$fragment}");
        }
    }

    public function test_penyesuaian_untuk_sistem_ini_dinyatakan(): void
    {
        $prompt = $this->prompt();

        // Nama dokumen tidak dikirim ke model — jangan diminta menebaknya.
        $this->assertStringContainsString("never guess a document's name — the system lists the cited document under your answer", $prompt);
        // <PERHITUNGAN> adalah alat hitungnya; angkanya dipakai apa adanya.
        $this->assertStringContainsString('A <PERHITUNGAN> block is the output of our calculation tool', $prompt);
        // Baris penanda sumber tetap paling akhir, sesudah penutup simulasi.
        $this->assertStringContainsString('The [SUMBER: …] line from PENANDA SUMBER still comes after it', $prompt);
        // Judul entri tetap tidak sampai ke model.
        $this->assertStringNotContainsString('PP Cuti', $prompt);
    }

    public function test_data_pegawai_yang_bertanya_masuk_prompt(): void
    {
        $dewi = User::factory()->create(['name' => 'Dewi Lestari']);
        ChatbotEmployeeProfile::create(['user_id' => $dewi->id, 'level_jabatan' => 'Staff', 'cuti_tahunan_terpakai' => 4]);
        $lain = User::factory()->create(['name' => 'Rekan Lain']);
        ChatbotEmployeeProfile::create(['user_id' => $lain->id, 'level_jabatan' => 'Group Head', 'nip_hcms' => '77777777']);

        $prompt = $this->prompt('Berapa sisa cuti tahunan saya?', $dewi);

        $this->assertStringContainsString('Nama: Dewi Lestari', $prompt);
        $this->assertStringContainsString('Level jabatan: Staff', $prompt);
        $this->assertStringContainsString('Cuti tahunan terpakai tahun ini: 4 hari', $prompt);
        $this->assertStringNotContainsString('77777777', $prompt);
        $this->assertStringNotContainsString('Rekan Lain', $prompt);
    }

    public function test_endpoint_mengirim_data_pegawai_yang_login_ke_model(): void
    {
        config(['services.anthropic.key' => 'sk-ant-test', 'services.anthropic.model' => 'claude-sonnet-5']);
        ChatbotKnowledge::create(['title' => 'PP Cuti', 'content' => 'Staff/Section Head: 15 Hari Kerja']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Simulasi.']]])]);

        $user = User::factory()->create(['name' => 'Agus']);
        ChatbotEmployeeProfile::create(['user_id' => $user->id, 'level_jabatan' => 'Section Head']);

        $this->actingAs($user)
            ->postJson('/api/chatbot/send', ['messages' => [['role' => 'user', 'content' => 'Berapa hak cuti tahunan Section Head?']]])
            ->assertOk();

        Http::assertSent(fn (ClientRequest $r) => str_contains($r['system'], 'Nama: Agus')
            && str_contains($r['system'], 'Level jabatan: Section Head'));
    }

    public function test_pratinjau_admin_tanpa_pegawai(): void
    {
        $prompt = app(ChatbotService::class)->buildSystemPrompt();

        $this->assertStringContainsString('# CALCULATION SIMULATION MODULE', $prompt);
        $this->assertStringContainsString('Nama: tidak diketahui', $prompt);
    }

    public function test_sapaan_mengikuti_pengaturan_admin(): void
    {
        ChatbotSetting::current()->update(['address' => 'Anda']);

        $prompt = $this->prompt();
        $module = substr($prompt, (int) strpos($prompt, '# CALCULATION SIMULATION MODULE'), (int) strpos($prompt, '<employee_context>') - (int) strpos($prompt, '# CALCULATION SIMULATION MODULE'));

        $this->assertStringContainsString('address the user as "Anda"', $module);
        $this->assertStringContainsString('[Dari Anda]', $module);
        $this->assertStringNotContainsString('Kamu', $module);
    }

    public function test_blok_perhitungan_memakai_format_rupiah_modul(): void
    {
        ChatbotKnowledge::create(['title' => 'PP Lembur', 'content' => 'Perhitungan upah lembur biasa sejam adalah 1/173 x Gaji sebulan.']);

        $prompt = app(ChatbotService::class)->buildSystemPrompt('Berapa upah lembur 3 jam kalau gaji saya 8.650.000?');

        $this->assertStringContainsString('TOTAL: Rp275.000', $prompt);
        $this->assertStringContainsString('= Rp50.000', $prompt);
        $this->assertStringNotContainsString('Rp 275.000', $prompt);
    }
}
