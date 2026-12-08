<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data kepegawaian untuk simulasi perhitungan (blok <employee_context>).
 *
 * Simulasi saldo cuti, cuti besar, dan lembur membutuhkan level jabatan,
 * status kepegawaian, tanggal bergabung/pengangkatan, dan pemakaian cuti
 * pegawai yang bertanya. Tabel `users` hanya memuat nama dan email, jadi data
 * itu disimpan di sini — terpisah, satu baris per pegawai, semua kolom
 * nullable: kolom kosong dibaca model sebagai "tidak diketahui" dan model
 * bertanya kepada pegawainya.
 *
 * Sumber produksinya HCMS. Sampai sinkronisasi itu ada, HC bisa mengisinya
 * lewat `php artisan chatbot:import-profiles <berkas.csv>`.
 *
 * Gaji sengaja TIDAK disimpan: simulasi lembur meminta angkanya langsung
 * dari pegawai bila dibutuhkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_employee_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            $t->string('nip_hcms')->nullable()->index();
            $t->string('level_jabatan')->nullable();       // mis. Staff, Section Head, Group Head
            $t->string('status_kepegawaian')->nullable();  // mis. Pegawai Tetap, Pegawai Kontrak
            $t->date('tanggal_bergabung')->nullable();
            $t->date('tanggal_pengangkatan')->nullable();
            $t->unsignedTinyInteger('hari_kerja_per_minggu')->nullable();

            // Hari kerja utuh — cuti dihitung per hari kerja.
            $t->unsignedSmallInteger('cuti_tahunan_terpakai')->nullable();
            $t->unsignedSmallInteger('cuti_tahunan_pending')->nullable();
            $t->unsignedSmallInteger('cuti_besar_terpakai')->nullable();

            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_employee_profiles');
    }
};
