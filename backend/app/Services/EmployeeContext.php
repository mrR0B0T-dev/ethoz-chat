<?php

namespace App\Services;

use App\Models\ChatbotEmployeeProfile;
use App\Models\User;

/**
 * Blok <employee_context> untuk modul simulasi perhitungan.
 *
 * Simulasi saldo cuti, cuti besar, dan upah lembur dihitung untuk pegawai
 * yang SEDANG bertanya, jadi model perlu tahu level jabatan, status
 * kepegawaian, tanggal bergabung/pengangkatan, dan pemakaian cutinya.
 *
 * Nama diambil dari akun login; sisanya dari ChatbotEmployeeProfile (diisi
 * HCMS, atau impor CSV dari HC). Nilai yang tidak tercatat ditulis
 * "tidak diketahui" secara tegas — bukan dikosongkan — supaya model
 * menanyakannya kepada pegawai alih-alih mengisinya dengan tebakan.
 *
 * Isinya hanya milik pegawai yang bertanya: blok ini tidak pernah memuat data
 * pegawai lain, jadi model memang tidak punya bahan untuk membocorkannya.
 */
class EmployeeContext
{
    /** Penanda nilai yang belum tercatat. */
    public const UNKNOWN = 'tidak diketahui';

    /**
     * Nilai mentah tiap kolom; null berarti tidak diketahui.
     *
     * Tanggal ditulis YYYY-MM-DD: tidak ambigu untuk menghitung masa kerja
     * dan bulan pro-rata, berapa pun format kebiasaan pegawainya.
     *
     * @return array<string, ?string>
     */
    public function fields(?User $user): array
    {
        $profile = $user === null
            ? null
            : ChatbotEmployeeProfile::query()->where('user_id', $user->id)->first();

        $number = fn (?int $value) => $value === null ? null : (string) $value;

        return [
            'nama' => $user?->name,
            'nip_hcms' => $profile?->nip_hcms,
            'level_jabatan' => $profile?->level_jabatan,
            'status_kepegawaian' => $profile?->status_kepegawaian,
            'tanggal_bergabung' => $profile?->tanggal_bergabung?->toDateString(),
            'tanggal_pengangkatan' => $profile?->tanggal_pengangkatan?->toDateString(),
            'hari_kerja_per_minggu' => $number($profile?->hari_kerja_per_minggu),
            'cuti_tahunan_terpakai' => $number($profile?->cuti_tahunan_terpakai),
            'cuti_tahunan_pending' => $number($profile?->cuti_tahunan_pending),
            'cuti_besar_terpakai' => $number($profile?->cuti_besar_terpakai),
        ];
    }

    /** Blok <employee_context> sesuai templat modul simulasi. */
    public function render(?User $user): string
    {
        $f = $this->fields($user);

        $value = fn (?string $v, string $unit = '') => blank($v)
            ? self::UNKNOWN
            : trim($v.' '.$unit);

        return implode("\n", [
            '<employee_context>',
            'Filled by the backend for the logged-in user. "'.self::UNKNOWN.'" means the value is not on record: treat it as unknown and ask for it when a calculation needs it — never guess it.',
            'Nama: '.$value($f['nama']),
            'NIP HCMS: '.$value($f['nip_hcms']),
            'Level jabatan: '.$value($f['level_jabatan']),
            'Status kepegawaian: '.$value($f['status_kepegawaian']),
            'Tanggal bergabung: '.$value($f['tanggal_bergabung']),
            'Tanggal pengangkatan: '.$value($f['tanggal_pengangkatan']),
            'Hari kerja per minggu: '.$value($f['hari_kerja_per_minggu']),
            'Cuti tahunan terpakai tahun ini: '.$value($f['cuti_tahunan_terpakai'], 'hari'),
            'Cuti tahunan menunggu persetujuan: '.$value($f['cuti_tahunan_pending'], 'hari'),
            'Cuti besar terpakai: '.$value($f['cuti_besar_terpakai'], 'hari'),
            '</employee_context>',
        ]);
    }
}
