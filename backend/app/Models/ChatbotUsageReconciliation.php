<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Total satu bulan menurut Anthropic dibandingkan total buku besar.
 *
 * Laporan Anthropic tidak mengenal unit kerja: yang dicocokkan hanya TOTAL,
 * atribusi tetap dari buku besar.
 */
class ChatbotUsageReconciliation extends Model
{
    public const ADMIN_API = 'admin_api';

    public const MANUAL = 'manual';

    protected $table = 'chatbot_usage_reconciliations';

    protected $guarded = [];

    protected $casts = [
        'details' => 'array',
        'window_start' => 'datetime',
        'window_end' => 'datetime',
        'fetched_at' => 'datetime',
    ];

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }
}
