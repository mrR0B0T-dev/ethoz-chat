<?php

namespace App\Models;

use App\Services\Usage\PriceBook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Satu versi tarif sebuah model, berlaku sejak `effective_from` (UTC).
 *
 * Versi yang sudah dipakai buku besar tidak boleh diubah atau dihapus —
 * perubahan harga adalah versi baru. Versi yang belum pernah dipakai boleh
 * dikoreksi (salah ketik sesaat setelah diisi).
 */
class ChatbotModelPrice extends Model
{
    /** Kolom tarif => label, urutan tampil. */
    public const RATES = [
        'input_per_mtok' => 'Input',
        'output_per_mtok' => 'Output',
        'cache_write_5m_per_mtok' => 'Tulis cache 5 menit',
        'cache_write_1h_per_mtok' => 'Tulis cache 1 jam',
        'cache_read_per_mtok' => 'Baca cache',
    ];

    protected $table = 'chatbot_model_prices';

    protected $guarded = [];

    protected $casts = [
        'effective_from' => 'datetime',
        'tier_threshold_tokens' => 'integer',
        'input_per_mtok' => 'decimal:6',
        'output_per_mtok' => 'decimal:6',
        'cache_write_5m_per_mtok' => 'decimal:6',
        'cache_write_1h_per_mtok' => 'decimal:6',
        'cache_read_per_mtok' => 'decimal:6',
        'tier_input_per_mtok' => 'decimal:6',
        'tier_output_per_mtok' => 'decimal:6',
        'tier_cache_write_5m_per_mtok' => 'decimal:6',
        'tier_cache_write_1h_per_mtok' => 'decimal:6',
        'tier_cache_read_per_mtok' => 'decimal:6',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => PriceBook::flushCache());
        static::deleted(fn () => PriceBook::flushCache());
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Sudah dipakai buku besar — berarti tidak boleh diubah lagi. */
    public function isReferenced(): bool
    {
        return DB::table('chatbot_usage_ledger')->where('price_id', $this->id)->exists();
    }

    public function hasTier(): bool
    {
        return $this->tier_threshold_tokens !== null;
    }
}
