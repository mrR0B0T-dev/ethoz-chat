<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NIP dan unit kerja pegawai di tabel `users`.
 *
 * Di Ethoz produksi kedua kolom ini sudah ada — diisi sinkronisasi data HR —
 * dan unit kerja menjadi dasar atribusi biaya chatbot ke unit (lihat
 * App\Services\Usage\TenantResolver). Backend mandiri ini dulu hanya
 * menyimpan nama dan email, jadi kolomnya ditambahkan bila belum ada; di basis
 * data yang sudah memilikinya migrasi ini tidak mengubah apa pun.
 */
return new class extends Migration
{
    public function up(): void
    {
        $nip = ! Schema::hasColumn('users', 'nip');
        $unit = ! Schema::hasColumn('users', 'unit_kerja');

        if (! $nip && ! $unit) {
            return;
        }

        Schema::table('users', function (Blueprint $table) use ($nip, $unit) {
            if ($nip) {
                $table->string('nip', 30)->nullable();
            }

            if ($unit) {
                // Teks bebas dari HR — ejaannya bisa berbeda-beda untuk unit
                // yang sama; chatbot_tenant_aliases yang menyatukannya.
                $table->string('unit_kerja')->nullable();
            }
        });
    }

    /**
     * Sengaja kosong: di produksi kolom ini milik data HR yang sudah ada
     * sebelum migrasi ini, jadi rollback tidak boleh menghapusnya.
     */
    public function down(): void {}
};
