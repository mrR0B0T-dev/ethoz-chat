<?php

namespace App\Services\Usage;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Jejak audit dasbor biaya: siapa melakukan apa, kapan.
 *
 * Dicatat: setiap akses ke angka PER PEGAWAI, ekspor, tutup dan buka kembali
 * periode, pemetaan unit kerja, backfill, serta perubahan tarif, kurs,
 * anggaran, dan tenant.
 */
class UsageAudit
{
    /** Catat; kegagalan hanya masuk log aplikasi. */
    public static function log(?User $actor, string $action, ?string $subject = null, array $details = [], ?Request $request = null): void
    {
        try {
            self::write($actor, $action, $subject, $details, $request);
        } catch (\Throwable $e) {
            Log::error('Biaya: jejak audit gagal ditulis.', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Catat, atau gagalkan permintaannya. Untuk akses data per pegawai:
     * akses yang tidak bisa dicatat tidak boleh terjadi.
     *
     * @throws RuntimeException
     */
    public static function logOrFail(?User $actor, string $action, ?string $subject = null, array $details = [], ?Request $request = null): void
    {
        try {
            self::write($actor, $action, $subject, $details, $request);
        } catch (\Throwable $e) {
            Log::error('Biaya: jejak audit gagal ditulis — akses ditolak.', ['action' => $action, 'error' => $e->getMessage()]);

            throw new RuntimeException('Akses tidak bisa dicatat, jadi tidak dilanjutkan.', 0, $e);
        }
    }

    private static function write(?User $actor, string $action, ?string $subject, array $details, ?Request $request): void
    {
        DB::table('chatbot_usage_audit_log')->insert([
            'user_id' => $actor?->getKey(),
            'action' => $action,
            'subject' => $subject === null ? null : mb_substr($subject, 0, 120),
            'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
            'ip' => $request?->ip(),
            'created_at' => now(),
        ]);
    }
}
