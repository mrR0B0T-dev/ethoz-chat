<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Login pegawai lewat API (POST /api/login) dan akun dari chatbot:user.
 *
 * Yang dijaga: token hanya terbit untuk kredensial yang benar, punya masa
 * berlaku, gugur saat logout atau saat kata sandi diganti, dan kata sandi
 * akun baru tidak pernah tersimpan polos.
 */
class ApiLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function pegawai(): User
    {
        return User::factory()->create([
            'email' => 'dewi@contoh.co.id',
            'password' => 'rahasia-123',
        ]);
    }

    public function test_kredensial_benar_menerbitkan_token_yang_berlaku(): void
    {
        $this->pegawai();

        $res = $this->postJson('/api/login', [
            'email' => 'dewi@contoh.co.id',
            'password' => 'rahasia-123',
        ])->assertOk()->assertJsonPath('user.email', 'dewi@contoh.co.id');

        $this->assertNotNull($res->json('expires_at'));

        $this->withToken($res->json('token'))
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('email', 'dewi@contoh.co.id');
    }

    public function test_kata_sandi_salah_ditolak_tanpa_token(): void
    {
        $this->pegawai();

        $this->postJson('/api/login', [
            'email' => 'dewi@contoh.co.id',
            'password' => 'salah',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_token_kedaluwarsa_ditolak(): void
    {
        config(['chatbot.auth.token_ttl_hours' => 1]);
        $this->pegawai();

        $token = $this->postJson('/api/login', [
            'email' => 'dewi@contoh.co.id',
            'password' => 'rahasia-123',
        ])->json('token');

        $this->travel(2)->hours();

        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
    }

    public function test_logout_mencabut_token(): void
    {
        $this->pegawai();

        $token = $this->postJson('/api/login', [
            'email' => 'dewi@contoh.co.id',
            'password' => 'rahasia-123',
        ])->json('token');

        $this->withToken($token)->postJson('/api/logout')->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_percobaan_berulang_dibatasi(): void
    {
        $this->pegawai();

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/login', ['email' => 'dewi@contoh.co.id', 'password' => 'salah'])
                ->assertUnprocessable();
        }

        $this->postJson('/api/login', ['email' => 'dewi@contoh.co.id', 'password' => 'rahasia-123'])
            ->assertTooManyRequests();
    }

    public function test_perintah_membuat_akun_dengan_kata_sandi_acak(): void
    {
        $this->artisan('chatbot:user', [
            'email' => 'Budi@Contoh.co.id',
            '--name' => 'Budi',
            '--generate' => true,
        ])->assertSuccessful();

        $user = User::where('email', 'budi@contoh.co.id')->firstOrFail();

        $this->assertSame('staff', $user->role);
        $this->assertNotSame('', (string) $user->password);
        $this->assertStringStartsWith('$', (string) $user->password);
    }

    public function test_if_missing_tidak_menimpa_akun_yang_ada(): void
    {
        $user = $this->pegawai();
        $hashLama = $user->password;

        putenv('ETHOZ_TEST_PASSWORD=kata-sandi-baru');

        try {
            $this->artisan('chatbot:user', [
                'email' => 'dewi@contoh.co.id',
                '--role' => 'admin',
                '--password-env' => 'ETHOZ_TEST_PASSWORD',
                '--if-missing' => true,
            ])->assertSuccessful();
        } finally {
            putenv('ETHOZ_TEST_PASSWORD');
        }

        $user->refresh();
        $this->assertSame('staff', $user->role);
        $this->assertSame($hashLama, $user->password);
    }

    public function test_ganti_kata_sandi_menggugurkan_token_lama(): void
    {
        $user = $this->pegawai();
        $user->createToken('lama');

        $this->artisan('chatbot:user', [
            'email' => 'dewi@contoh.co.id',
            '--generate' => true,
        ])->assertSuccessful();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_peran_tidak_dikenal_ditolak(): void
    {
        $this->artisan('chatbot:user', [
            'email' => 'baru@contoh.co.id',
            '--name' => 'Baru',
            '--role' => 'superadmin',
            '--generate' => true,
        ])->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'baru@contoh.co.id']);
    }
}
