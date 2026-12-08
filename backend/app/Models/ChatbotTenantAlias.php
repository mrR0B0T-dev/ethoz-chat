<?php

namespace App\Models;

use App\Services\Usage\TenantResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu ejaan `users.unit_kerja` dari data HR → satu tenant.
 *
 * Nilainya dirapikan (spasi ganda dan spasi tepi dibuang) saat disimpan.
 * Pencocokan saat panggilan tidak peka huruf besar-kecil — lihat
 * TenantResolver::key().
 */
class ChatbotTenantAlias extends Model
{
    protected $table = 'chatbot_tenant_aliases';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saving(function (self $alias) {
            $alias->unit_kerja_value = TenantResolver::normalize($alias->unit_kerja_value);
        });

        static::saved(fn () => TenantResolver::flushCache());
        static::deleted(fn () => TenantResolver::flushCache());
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(ChatbotTenant::class, 'tenant_id');
    }
}
