<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Data kepegawaian satu pegawai untuk simulasi perhitungan.
 *
 * Setiap kolom boleh kosong: yang kosong dirender "tidak diketahui" di blok
 * <employee_context>, dan model menanyakannya kepada pegawai alih-alih
 * menebak. Lihat App\Services\EmployeeContext.
 */
class ChatbotEmployeeProfile extends Model
{
    protected $table = 'chatbot_employee_profiles';

    protected $guarded = [];

    protected $casts = [
        'tanggal_bergabung' => 'date',
        'tanggal_pengangkatan' => 'date',
        'hari_kerja_per_minggu' => 'integer',
        'cuti_tahunan_terpakai' => 'integer',
        'cuti_tahunan_pending' => 'integer',
        'cuti_besar_terpakai' => 'integer',
    ];

    /** Kolom yang bisa diisi dari impor HC — urutannya urutan berkas CSV contoh. */
    public const FIELDS = [
        'nip_hcms',
        'level_jabatan',
        'status_kepegawaian',
        'tanggal_bergabung',
        'tanggal_pengangkatan',
        'hari_kerja_per_minggu',
        'cuti_tahunan_terpakai',
        'cuti_tahunan_pending',
        'cuti_besar_terpakai',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
