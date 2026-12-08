<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Struktur organisasi biaya disederhanakan menjadi dua tingkat: Group, dan
 * Department di bawahnya. Tipe lama dipetakan — entitas → group, unit dan
 * cabang → department. Induknya tidak diubah: unit yang susunannya belum
 * sesuai dirapikan lewat Pengaturan Biaya, tempat setiap perubahan tipe atau
 * induk diperiksa model ChatbotTenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('chatbot_tenants')->where('tipe', 'entitas')->update(['tipe' => 'group']);
        DB::table('chatbot_tenants')->whereIn('tipe', ['unit', 'cabang'])->update(['tipe' => 'department']);
    }

    public function down(): void
    {
        DB::table('chatbot_tenants')->where('tipe', 'department')->update(['tipe' => 'unit']);
    }
};
