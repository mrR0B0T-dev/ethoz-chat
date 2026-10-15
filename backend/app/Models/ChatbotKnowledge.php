<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatbotKnowledge extends Model
{
    /** Menunggu giliran queue worker. */
    public const STATUS_QUEUED = 'queued';

    /** Sedang diekstrak (termasuk OCR). */
    public const STATUS_PROCESSING = 'processing';

    /** Isinya siap dipakai bot. */
    public const STATUS_DONE = 'done';

    /** Ekstraksi gagal — alasannya ada di status_message. */
    public const STATUS_FAILED = 'failed';

    /** Kategori bila admin tidak memilih dan judulnya tidak bisa ditebak. */
    public const CATEGORY_DEFAULT = 'lainnya';

    /** Kategori entri hasil pemecahan berkas job description. */
    public const CATEGORY_JOBDESC = 'jobdesc';

    protected $table = 'chatbot_knowledge';

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
        'processed_at' => 'datetime',
    ];

    /**
     * Entri yang boleh ikut ke prompt bot.
     *
     * Entri yang masih diantre/diproses isinya belum ada, dan entri gagal
     * hanya memuat alasan kegagalan — keduanya tidak boleh sampai ke model.
     *
     * Dokumen induknya juga harus masih berlaku (ChatbotDocument::valid()):
     * pedoman yang kedaluwarsa, digantikan, belum berlaku, atau masih draf
     * tidak boleh dikutip. Syarat ini sengaja diletakkan DI SINI — setiap
     * jalur pencarian (FULLTEXT, pemindaian penuh, pencocokan judul, penemu
     * jabatan, chip lanjutan, pratinjau) sudah melewati ready() di dalam SQL,
     * jadi tidak ada jalur yang bisa terlewat dan batas LIMIT tetap tepat.
     *
     * Entri tanpa dokumen induk (entri lama, entri manual) tetap dipakai.
     */
    public function scopeReady(Builder $q): Builder
    {
        return $q->where('is_active', true)
            ->where('status', self::STATUS_DONE)
            ->where(fn (Builder $w) => $w->whereNull('document_id')
                ->orWhereIn('document_id', ChatbotDocument::query()->valid()->select('id')));
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ChatbotDocument::class, 'document_id');
    }

    /** Entri yang statusnya masih bergerak — dipantau konsol admin. */
    public function scopePending(Builder $q): Builder
    {
        return $q->whereIn('status', [self::STATUS_QUEUED, self::STATUS_PROCESSING]);
    }

    /**
     * Kategori yang dikenal, kunci => label, dalam urutan tampil.
     *
     * @return array<string, string>
     */
    public static function categories(): array
    {
        return array_map(
            fn (array $c) => (string) ($c['label'] ?? ''),
            (array) config('chatbot.categories'),
        );
    }

    /** @return list<string> */
    public static function categoryKeys(): array
    {
        return array_keys(self::categories());
    }

    /**
     * Tebak kategori dari judul dan/atau nama berkas.
     *
     * Dipakai saat admin tidak memilih: unggahan lewat konsol, entri manual,
     * dan pengisian awal entri lama. Pola dan urutannya ada di
     * config('chatbot.categories') — kategori pertama yang cocok menang.
     */
    public static function inferCategory(?string ...$hints): string
    {
        foreach ((array) config('chatbot.categories') as $key => $category) {
            foreach ((array) ($category['patterns'] ?? []) as $pattern) {
                foreach ($hints as $hint) {
                    if ($hint !== null && $hint !== '' && preg_match($pattern, $hint)) {
                        return (string) $key;
                    }
                }
            }
        }

        return self::CATEGORY_DEFAULT;
    }

    public function markProcessing(): void
    {
        $this->forceFill([
            'status' => self::STATUS_PROCESSING,
            'status_message' => null,
        ])->save();
    }

    public function markDone(string $content, ?string $message = null): void
    {
        $this->forceFill([
            'content' => $content,
            'char_count' => mb_strlen($content),
            'status' => self::STATUS_DONE,
            'status_message' => $message,
            'processed_at' => now(),
        ])->save();
    }

    public function markFailed(string $message): void
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            'status_message' => $message,
            'processed_at' => now(),
        ])->save();
    }
}
