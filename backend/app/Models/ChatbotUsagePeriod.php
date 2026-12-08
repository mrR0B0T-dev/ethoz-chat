<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Status satu bulan: ditutup (punya snapshot) atau dibuka kembali. */
class ChatbotUsagePeriod extends Model
{
    public const CLOSED = 'closed';

    public const OPEN = 'open';

    protected $table = 'chatbot_usage_periods';

    protected $guarded = [];

    protected $casts = [
        'usd_to_idr' => 'decimal:4',
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(ChatbotUsagePeriodLine::class, 'period_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isClosed(): bool
    {
        return $this->status === self::CLOSED;
    }

    /** @return list<string> periode yang sedang ditutup */
    public static function closedPeriodes(): array
    {
        return static::query()->where('status', self::CLOSED)->pluck('periode')->all();
    }
}
