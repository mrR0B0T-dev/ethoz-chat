<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Pegawai → tenant, SAAT panggilan terjadi.
 *
 * Dasarnya `users.unit_kerja` (teks bebas dari HR) yang dicocokkan ke
 * chatbot_tenant_aliases tanpa peduli huruf besar-kecil dan spasi ganda.
 * Hasilnya dibekukan di baris buku besar bersama jalur tenant saat itu, jadi
 * yang dibaca di sini selalu keadaan sekarang — tidak pernah riwayat.
 *
 *   tanpa pegawai (pekerjaan latar)  → "Platform / Sistem"
 *   unit kerja kosong / tanpa alias  → "Belum Terpetakan"
 *
 * Peta alias dan jalur di-cache (tidak ada kueri per panggilan) dan
 * dibersihkan setiap kali tenant atau alias berubah.
 */
class TenantResolver
{
    public const CACHE_KEY = 'chatbot.usage.tenant-map';

    /** @var array{aliases: array<string, int>, paths: array<int, string>, platform: int, unmapped: int}|null */
    private ?array $map = null;

    public function resolve(?User $user): ResolvedTenant
    {
        $map = $this->map();

        if ($user === null) {
            return new ResolvedTenant($map['platform'], $map['paths'][$map['platform']], null);
        }

        $raw = $user->getAttribute('unit_kerja');
        $raw = is_string($raw) && trim($raw) !== '' ? mb_substr(trim($raw), 0, 255) : null;
        $id = $raw === null ? null : ($map['aliases'][self::key($raw)] ?? null);
        $id ??= $map['unmapped'];

        return new ResolvedTenant($id, $map['paths'][$id] ?? "/{$id}/", $raw);
    }

    /** Tenant untuk sebuah ejaan unit kerja, atau null bila belum ada aliasnya. */
    public function tenantFor(?string $unitKerja): ?int
    {
        return $this->map()['aliases'][self::key($unitKerja)] ?? null;
    }

    /** Jalur tenant saat ini. */
    public function path(int $tenantId): ?string
    {
        return $this->map()['paths'][$tenantId] ?? null;
    }

    public function platformId(): int
    {
        return $this->map()['platform'];
    }

    public function unmappedId(): int
    {
        return $this->map()['unmapped'];
    }

    /** @return array<string, int> kunci alias => tenant_id */
    public function aliases(): array
    {
        return $this->map()['aliases'];
    }

    /** Ejaan yang disimpan: spasi tepi dibuang, spasi ganda dirapatkan. */
    public static function normalize(?string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }

    /** Kunci pencocokan: normalize() tanpa beda huruf besar-kecil. */
    public static function key(?string $value): string
    {
        return mb_strtolower(self::normalize($value), 'UTF-8');
    }

    public static function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array{aliases: array<string, int>, paths: array<int, string>, platform: int, unmapped: int} */
    protected function map(): array
    {
        return $this->map ??= Cache::remember(self::CACHE_KEY, 600, function () {
            $platform = $this->systemTenant(ChatbotTenant::PLATFORM, 'Platform / Sistem');
            $unmapped = $this->systemTenant(ChatbotTenant::UNMAPPED, 'Belum Terpetakan');

            $aliases = [];

            foreach (DB::table('chatbot_tenant_aliases')->get(['tenant_id', 'unit_kerja_value']) as $alias) {
                $aliases[self::key($alias->unit_kerja_value)] = (int) $alias->tenant_id;
            }

            return [
                'aliases' => $aliases,
                'paths' => DB::table('chatbot_tenants')->pluck('path', 'id')
                    ->mapWithKeys(fn ($path, $id) => [(int) $id => (string) $path])->all(),
                'platform' => $platform,
                'unmapped' => $unmapped,
            ];
        });
    }

    /**
     * Id tenant sistem — dibuat ulang bila hilang, karena tanpa keduanya baris
     * buku besar tidak punya tempat dan akan terbuang.
     */
    protected function systemTenant(string $kode, string $nama): int
    {
        $id = DB::table('chatbot_tenants')->where('kode', $kode)->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        return ChatbotTenant::create([
            'kode' => $kode,
            'nama' => $nama,
            'tipe' => ChatbotTenant::SYSTEM_TYPE,
        ])->id;
    }
}
