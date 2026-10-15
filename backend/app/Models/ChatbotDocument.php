<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Satu berkas unggahan beserta masa berlakunya.
 *
 * Seluruh entri pengetahuan hasil pemecahan berkas ini menunjuk ke sini dan
 * ikut dipakai — atau tidak dipakai — bersama-sama. Lihat scopeValid():
 * itulah satu-satunya definisi "masih berlaku", dipakai di dalam
 * ChatbotKnowledge::ready() sehingga berlaku untuk SETIAP jalur pencarian.
 */
class ChatbotDocument extends Model
{
    public const STATUS_AKTIF = 'aktif';

    public const STATUS_KEDALUWARSA = 'kedaluwarsa';

    public const STATUS_DRAF = 'draf';

    public const STATUSES = [self::STATUS_AKTIF, self::STATUS_KEDALUWARSA, self::STATUS_DRAF];

    /** Batas "segera berakhir" di konsol admin (hari). */
    public const EXPIRING_DAYS = 30;

    protected $table = 'chatbot_documents';

    protected $guarded = [];

    protected $casts = [
        'berlaku_sejak' => 'date',
        'berlaku_sampai' => 'date',
    ];

    public function knowledge(): HasMany
    {
        return $this->hasMany(ChatbotKnowledge::class, 'document_id');
    }

    /** Dokumen pengganti — diisi lewat supersedeWith(). */
    public function replacement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'digantikan_oleh');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * "Hari ini" menurut kalender pemakai (WIB), bukan UTC.
     *
     * Aplikasi berjalan dalam UTC. Pedoman yang "berlaku sampai 31 Desember"
     * berarti sampai tengah malam WIB — memakai tanggal UTC akan membuatnya
     * tetap dipakai sampai pukul 07.00 pagi keesokan harinya.
     */
    public static function today(): string
    {
        return Carbon::today((string) config('chatbot.timezone'))->toDateString();
    }

    /**
     * Dokumen yang boleh dipakai bot HARI INI: berstatus aktif, sudah mulai
     * berlaku, dan belum lewat masa berlakunya.
     *
     * Tanggal batas dihitung inklusif — berlaku_sampai hari ini masih dipakai.
     * whereDate() dipakai karena di SQLite (pengujian) kolom tanggal tersimpan
     * lengkap dengan jamnya; perbandingan teks biasa akan meleset.
     */
    public function scopeValid(Builder $q, ?string $today = null): Builder
    {
        $today ??= self::today();

        return $q->where('status', self::STATUS_AKTIF)
            ->where(fn (Builder $w) => $w->whereNull('berlaku_sejak')->orWhereDate('berlaku_sejak', '<=', $today))
            ->where(fn (Builder $w) => $w->whereNull('berlaku_sampai')->orWhereDate('berlaku_sampai', '>=', $today));
    }

    /**
     * Keadaan untuk ditampilkan di konsol:
     * aktif | segera_berakhir | belum_berlaku | kedaluwarsa | draf.
     *
     * Dokumen berstatus aktif yang tanggalnya sudah lewat ditampilkan
     * kedaluwarsa walau penyapu harian belum menjalankannya — bot sudah tidak
     * memakainya sejak tengah malam, dan konsol harus mengatakan hal yang sama.
     */
    public function state(?string $today = null): string
    {
        $today = Carbon::parse($today ?? self::today());

        if ($this->status === self::STATUS_DRAF) {
            return 'draf';
        }

        if ($this->status === self::STATUS_KEDALUWARSA
            || ($this->berlaku_sampai !== null && $this->berlaku_sampai->lt($today))) {
            return 'kedaluwarsa';
        }

        if ($this->berlaku_sejak !== null && $this->berlaku_sejak->gt($today)) {
            return 'belum_berlaku';
        }

        if ($this->berlaku_sampai !== null && $this->berlaku_sampai->lte($today->copy()->addDays(self::EXPIRING_DAYS))) {
            return 'segera_berakhir';
        }

        return 'aktif';
    }

    /**
     * Tandai dokumen ini digantikan oleh $replacement.
     *
     * Entri pengetahuannya TIDAK dihapus: pertanyaan tentang aturan lama
     * ("bagaimana ketentuannya tahun lalu?") dan audit masih membutuhkannya.
     * Statusnya saja yang berubah, dan scopeValid() yang menyingkirkannya dari
     * pencarian.
     *
     * Pengganti yang baru BERLAKU KELAK (pedoman 2027 diunggah Oktober) tidak
     * membuat dokumen ini kedaluwarsa sekarang: bila begitu, sampai Januari
     * bot sama sekali tidak punya aturannya — yang lama sudah tidak dipakai,
     * yang baru belum. Dokumen ini tetap dipakai sampai sehari sebelum
     * penggantinya berlaku, lalu gugur sendiri menurut tanggalnya (dan penyapu
     * harian merapikan statusnya).
     */
    public function supersedeWith(self $replacement): void
    {
        $this->digantikan_oleh = $replacement->id;

        if ($this->berlaku_sampai === null && $replacement->berlaku_sejak !== null) {
            $this->berlaku_sampai = $replacement->berlaku_sejak->copy()->subDay();
        }

        if (! $replacement->startsLater()) {
            $this->status = self::STATUS_KEDALUWARSA;
        }

        $this->save();
    }

    /** Mulai berlaku sesudah hari ini (WIB)? */
    public function startsLater(?string $today = null): bool
    {
        return $this->berlaku_sejak !== null && $this->berlaku_sejak->gt(Carbon::parse($today ?? self::today()));
    }

    /**
     * Apakah menjadikan $replacement pengganti dokumen ini akan membentuk
     * lingkaran (A digantikan B, B digantikan … A)? Lingkaran berarti kedua
     * dokumen akhirnya gugur dan bot tidak punya aturan sama sekali.
     */
    public function wouldCycleWith(self $replacement): bool
    {
        $seen = [];

        for ($next = $replacement; $next !== null; $next = $next->replacement) {
            if ($next->is($this)) {
                return true;
            }

            if (isset($seen[$next->id])) {
                return false; // lingkaran lama yang tidak melibatkan dokumen ini
            }

            $seen[$next->id] = true;
        }

        return false;
    }
}
