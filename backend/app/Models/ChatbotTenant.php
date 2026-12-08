<?php

namespace App\Models;

use App\Services\Usage\TenantResolver;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Satu unit organisasi untuk atribusi biaya — dua tingkat saja: Group di
 * tingkat teratas, Department di bawah sebuah Group (lihat guardLevel()).
 *
 * `path` berisi id leluhur hingga dirinya sendiri ("/1/4/") dan dijaga di
 * sini, bukan oleh pemanggil: dibuat saat unit dibuat, dan dihitung ulang
 * setiap kali induknya berubah — lewat formulir, impor CSV, maupun tinker.
 * Yang tidak ikut berubah adalah tenant_path yang sudah dibekukan di buku
 * besar: riwayat tetap di jalur lamanya.
 */
class ChatbotTenant extends Model
{
    /** Panggilan latar yang tidak dipicu pegawai (mis. clustering). */
    public const PLATFORM = 'PLATFORM';

    /** Pegawai yang unit kerjanya belum punya alias. */
    public const UNMAPPED = 'BELUM-TERPETAKAN';

    public const SYSTEM_TYPE = 'sistem';

    public const GROUP = 'group';

    public const DEPARTMENT = 'department';

    /** Tipe unit organisasi: Group di atas, Department di bawahnya. */
    public const TYPES = [
        self::GROUP => 'Group',
        self::DEPARTMENT => 'Department',
    ];

    protected $table = 'chatbot_tenants';

    protected $guarded = [];

    protected $casts = [
        'parent_id' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Hanya saat tipe atau induknya berubah: unit lama yang susunannya
        // belum rapi tetap bisa diganti nama atau dinonaktifkan.
        static::saving(function (self $tenant) {
            if (! $tenant->exists || $tenant->isDirty(['tipe', 'parent_id'])) {
                $tenant->guardLevel();
            }
        });

        // id baru diketahui setelah baris tersimpan, jadi jalurnya menyusul.
        static::creating(function (self $tenant) {
            $tenant->path = '';
        });

        static::created(function (self $tenant) {
            $tenant->forceFill(['path' => $tenant->expectedPath()])->saveQuietly();
        });

        static::updating(function (self $tenant) {
            if ($tenant->isDirty('parent_id')) {
                $tenant->guardParent($tenant->parent_id);
            }
        });

        static::updated(function (self $tenant) {
            if ($tenant->wasChanged('parent_id')) {
                $tenant->repath();
            }
        });

        // Hanya unit tanpa riwayat yang boleh dihapus — lihat deletionBlocker().
        // Pemetaan dan anggarannya dihapus lewat modelnya (bukan sekadar ON
        // DELETE CASCADE) supaya cache pemetaan dan anggaran ikut dibersihkan.
        static::deleting(function (self $tenant) {
            if (($reason = $tenant->deletionBlocker()) !== null) {
                throw new DomainException($reason);
            }

            $tenant->aliases()->get()->each->delete();
            ChatbotTenantBudget::query()->where('tenant_id', $tenant->id)->get()->each->delete();
        });

        static::saved(fn () => TenantResolver::flushCache());
        static::deleted(fn () => TenantResolver::flushCache());
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(ChatbotTenantAlias::class, 'tenant_id');
    }

    public function isSystem(): bool
    {
        return $this->tipe === self::SYSTEM_TYPE;
    }

    public function isGroup(): bool
    {
        return $this->tipe === self::GROUP;
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->tipe] ?? ucfirst((string) $this->tipe);
    }

    /**
     * Alasan unit ini tidak boleh dihapus, atau null bila boleh.
     *
     * Riwayat tidak boleh kehilangan unitnya: catatan biaya dan ringkasannya
     * menyimpan jalur yang dibekukan, termasuk id setiap leluhur. Jadi yang
     * boleh dihapus hanya unit yang belum pernah tercatat — langsung maupun
     * sebagai induk — dan tidak lagi punya unit di bawahnya.
     */
    public function deletionBlocker(): ?string
    {
        if ($this->isSystem()) {
            return 'Platform / Sistem dan Belum Terpetakan tidak bisa dihapus.';
        }

        if ($this->children()->exists()) {
            return "{$this->nama} masih punya Department di bawahnya. Pindahkan ke Group lain atau hapus Department itu dulu.";
        }

        if ($this->hasCostHistory()) {
            return "{$this->nama} sudah punya riwayat biaya, jadi tidak bisa dihapus agar laporan lama tetap utuh. "
                .'Nonaktifkan saja bila unit ini tidak dipakai lagi.';
        }

        return null;
    }

    /**
     * Pernah tercatat biaya: langsung, sebagai leluhur di jalur yang dibekukan,
     * atau di periode yang sudah ditutup.
     *
     * Total periode memuat SETIAP leluhur setiap panggilan (lihat UsageLedger)
     * dan ringkasan harian menyimpan jalurnya — keduanya jauh lebih kecil
     * daripada catatan biaya, yang hanya dibaca lewat indeks tenant_id.
     */
    public function hasCostHistory(): bool
    {
        return DB::table('chatbot_usage_period_totals')->where('tenant_id', $this->id)->exists()
            || DB::table('chatbot_usage_period_lines')->where('tenant_id', $this->id)->exists()
            || DB::table('chatbot_usage_ledger')->where('tenant_id', $this->id)->exists()
            || DB::table('chatbot_usage_daily')->where('tenant_path', 'like', self::subtreePattern($this->id))->exists();
    }

    /**
     * Urutan tampilan: Group menurut nama, masing-masing langsung diikuti
     * Department-nya (juga menurut nama); unit sistem di akhir.
     *
     * @param  Collection<int, self>  $tenants
     * @return Collection<int, self>
     */
    public static function inTreeOrder(Collection $tenants): Collection
    {
        $name = fn (self $t) => mb_strtolower($t->nama);
        $children = $tenants->groupBy(fn (self $t) => (int) $t->parent_id);
        $ordered = collect();

        foreach ($tenants->whereNull('parent_id')->reject->isSystem()->sortBy($name) as $group) {
            $ordered->push($group, ...$children->get($group->id, collect())->sortBy($name)->values());
        }

        // Susunan lama yang belum rapi tetap tampil, setelah yang rapi.
        $seen = $ordered->pluck('id')->flip();

        return $ordered
            ->concat($tenants->reject(fn (self $t) => $t->isSystem() || isset($seen[$t->id])))
            ->concat($tenants->filter->isSystem())
            ->values();
    }

    /** Kedalaman di pohon saat ini — akar = 0. */
    public function depth(): int
    {
        return max(0, count(self::idsFromPath((string) $this->path)) - 1);
    }

    /**
     * Id leluhur hingga dirinya sendiri, dari sebuah jalur.
     *
     * @return list<int>
     */
    public static function idsFromPath(string $path): array
    {
        return array_values(array_map('intval', array_filter(explode('/', $path), 'strlen')));
    }

    /** Pola LIKE untuk "seluruh subtree tenant $id", menurut jalur yang dibekukan. */
    public static function subtreePattern(int $id): string
    {
        return '%/'.$id.'/%';
    }

    /** Jalur yang seharusnya, dari jalur induknya sekarang. */
    protected function expectedPath(): string
    {
        $parent = $this->parent_id === null
            ? '/'
            : (string) static::query()->whereKey($this->parent_id)->value('path');

        return rtrim($parent, '/').'/'.$this->id.'/';
    }

    /**
     * Dua tingkat saja: Group selalu di tingkat teratas, Department selalu di
     * bawah sebuah Group — dan tidak punya unit lagi di bawahnya.
     */
    protected function guardLevel(): void
    {
        if ($this->isSystem()) {
            return;
        }

        if (! array_key_exists((string) $this->tipe, self::TYPES)) {
            throw new DomainException('Tipe unit harus Group atau Department.');
        }

        if ($this->isGroup()) {
            if ($this->parent_id !== null) {
                throw new DomainException("{$this->nama} adalah Group, jadi selalu di tingkat teratas — tidak di bawah unit lain.");
            }

            return;
        }

        $parent = $this->parent_id === null ? null : static::query()->find($this->parent_id);

        if ($parent === null || ! $parent->isGroup()) {
            throw new DomainException("Department {$this->nama} harus berada di bawah sebuah Group.");
        }

        if ($this->exists && $this->children()->exists()) {
            throw new DomainException("{$this->nama} masih punya Department di bawahnya, jadi tidak bisa dijadikan Department.");
        }
    }

    /**
     * Tolak induk yang mustahil sebelum tersimpan.
     *
     * Induk yang merupakan keturunannya sendiri akan membentuk lingkaran:
     * jalurnya tidak pernah selesai dan subtree menghitung dirinya dua kali.
     */
    protected function guardParent(?int $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        if ($parentId === $this->id) {
            throw new DomainException('Unit tidak bisa menjadi induk dirinya sendiri.');
        }

        $parent = static::query()->find($parentId);

        if ($parent === null) {
            throw new DomainException('Unit induk tidak ditemukan.');
        }

        if ($this->isSystem() || $parent->isSystem()) {
            throw new DomainException('Platform / Sistem dan Belum Terpetakan tidak bisa masuk ke struktur organisasi.');
        }

        if (in_array($this->id, self::idsFromPath((string) $parent->path), true)) {
            throw new DomainException("{$parent->nama} berada di bawah {$this->nama}, jadi tidak bisa menjadi induknya.");
        }
    }

    /** Hitung ulang jalur dirinya dan seluruh keturunannya setelah pindah induk. */
    protected function repath(): void
    {
        $old = (string) $this->getOriginal('path');
        $new = $this->expectedPath();

        if ($old === $new) {
            return;
        }

        DB::transaction(function () use ($old, $new) {
            $this->forceFill(['path' => $new])->saveQuietly();

            // Jalur hanya berisi angka dan garis miring, jadi tidak ada
            // karakter LIKE yang perlu di-escape.
            static::query()
                ->where('path', 'like', $old.'%')
                ->whereKeyNot($this->id)
                ->get()
                ->each(fn (self $child) => $child
                    ->forceFill(['path' => $new.substr((string) $child->path, strlen($old))])
                    ->saveQuietly());
        });

        TenantResolver::flushCache();
    }
}
