<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Buat atau perbarui satu akun pengguna Ethoz Chat.
 *
 * Selama login belum datang dari autentikasi Ethoz, akun pegawai dibuat di
 * sini: di server lewat `railway ssh`, atau otomatis untuk admin pertama dari
 * variabel CHATBOT_ADMIN_* saat kontainer menyala (docker/entrypoint.sh).
 *
 * Kata sandi tidak pernah diterima sebagai argumen biasa agar tidak tertinggal
 * di riwayat shell: ditanyakan, dibaca dari variabel lingkungan
 * (--password-env), atau dibuat acak (--generate) lalu ditampilkan sekali.
 */
class ChatbotUser extends Command
{
    protected $signature = 'chatbot:user
        {email : Email akun, dipakai untuk login}
        {--name= : Nama tampilan; wajib untuk akun baru}
        {--role= : staff (bawaan akun baru), hr, atau admin}
        {--password-env= : Ambil kata sandi dari variabel lingkungan ini}
        {--generate : Buat kata sandi acak dan tampilkan sekali}
        {--if-missing : Lewati bila akun sudah ada (aman dijalankan tiap kontainer menyala)}';

    protected $description = 'Buat atau perbarui akun pengguna Ethoz Chat';

    private const ROLES = ['staff', 'hr', 'admin'];

    private const MIN_PASSWORD = 8;

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));

        if (Validator::make(['email' => $email], ['email' => 'required|email'])->fails()) {
            $this->error("Email tidak sah: {$email}");

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();

        if ($user && $this->option('if-missing')) {
            $this->line("Akun {$email} sudah ada, dilewati.");

            return self::SUCCESS;
        }

        $role = $this->option('role');

        if ($role !== null && ! in_array($role, self::ROLES, true)) {
            $this->error('Peran harus salah satu dari: '.implode(', ', self::ROLES).'.');

            return self::FAILURE;
        }

        $name = $this->option('name');

        if (! $user && blank($name)) {
            $this->error('Akun baru butuh --name.');

            return self::FAILURE;
        }

        [$password, $generated] = $this->password($user === null);

        if ($password === false) {
            return self::FAILURE;
        }

        $attributes = array_filter([
            'name' => $name,
            'role' => $role,
            'password' => $password,
        ], fn ($value) => $value !== null && $value !== '');

        if ($user) {
            $user->update($attributes);

            // Kata sandi diganti: token lama di perangkat mana pun ikut gugur.
            if ($password !== null) {
                $user->tokens()->delete();
            }

            $this->info("Akun diperbarui: {$user->email} (peran {$user->role}).");
        } else {
            $user = User::create($attributes + ['email' => $email, 'role' => 'staff']);
            $this->info("Akun dibuat: {$user->email} (peran {$user->role}).");
        }

        if ($generated) {
            $this->warn("Kata sandi: {$password}");
            $this->line('Hanya tampil sekali ini. Sampaikan ke pemiliknya lewat kanal yang aman.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0: string|null|false, 1: bool} kata sandi (null = tidak
     *     diubah, false = gagal) dan apakah kata sandi itu dibuat acak
     */
    private function password(bool $isNew): array
    {
        if ($variable = $this->option('password-env')) {
            $value = getenv((string) $variable);

            if ($value === false || $value === '') {
                $this->error("Variabel lingkungan {$variable} kosong atau tidak ada.");

                return [false, false];
            }

            return [$this->longEnough($value) ? $value : false, false];
        }

        if ($this->option('generate')) {
            return [Str::password(16, symbols: false), true];
        }

        // Akun lama tanpa opsi kata sandi: kata sandinya tidak diubah.
        if (! $isNew) {
            return [null, false];
        }

        $value = (string) $this->secret('Kata sandi untuk akun baru (min. '.self::MIN_PASSWORD.' karakter)');

        if ($value !== (string) $this->secret('Ulangi kata sandi')) {
            $this->error('Kedua kata sandi tidak sama.');

            return [false, false];
        }

        return [$this->longEnough($value) ? $value : false, false];
    }

    private function longEnough(string $password): bool
    {
        if (mb_strlen($password) >= self::MIN_PASSWORD) {
            return true;
        }

        $this->error('Kata sandi minimal '.self::MIN_PASSWORD.' karakter.');

        return false;
    }
}
