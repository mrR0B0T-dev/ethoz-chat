<?php

namespace App\Models;

use App\Services\Usage\UsagePurpose;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris buku besar = satu panggilan Messages API.
 *
 * Hanya ditulis oleh App\Services\Usage\UsageLedger. Baris tidak diubah
 * setelah tertulis, kecuali sekali oleh backfill "Belum Terpetakan".
 */
class ChatbotUsageEntry extends Model
{
    protected $table = 'chatbot_usage_ledger';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'is_downgraded' => 'boolean',
        'is_error' => 'boolean',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'cache_write_tokens' => 'integer',
        'cache_write_5m_tokens' => 'integer',
        'cache_write_1h_tokens' => 'integer',
        'cache_read_tokens' => 'integer',
        'latency_ms' => 'integer',
        'http_status' => 'integer',
        'created_at' => 'datetime',
        'backfilled_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(ChatbotTenant::class, 'tenant_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(ChatbotModelPrice::class, 'price_id');
    }

    public function purposeLabel(): string
    {
        return UsagePurpose::labelFor((string) $this->purpose);
    }
}
