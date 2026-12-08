<?php

namespace App\Models;

use App\Services\Usage\BudgetGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Anggaran satu tenant (beserta seluruh subtree-nya) untuk satu bulan. */
class ChatbotTenantBudget extends Model
{
    public const MODES = [
        'alert_only' => 'Hanya peringatan',
        'downgrade' => 'Alihkan ke model cadangan',
        'block' => 'Hentikan jawaban',
    ];

    protected $table = 'chatbot_tenant_budgets';

    protected $guarded = [];

    protected $casts = [
        'limit_usd' => 'decimal:4',
        'thresholds' => 'array',
    ];

    protected static function booted(): void
    {
        static::saved(fn (self $budget) => BudgetGuard::flush($budget->periode));
        static::deleted(fn (self $budget) => BudgetGuard::flush($budget->periode));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(ChatbotTenant::class, 'tenant_id');
    }

    public function modeLabel(): string
    {
        return self::MODES[$this->mode] ?? (string) $this->mode;
    }
}
