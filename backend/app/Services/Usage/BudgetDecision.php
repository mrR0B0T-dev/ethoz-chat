<?php

namespace App\Services\Usage;

/** Keputusan anggaran untuk satu panggilan oleh seorang pegawai. */
final class BudgetDecision
{
    public function __construct(
        public readonly ?int $tenantId = null,
        public readonly bool $blocked = false,
        /** Model cadangan untuk panggilan penjawab, bila mode downgrade berlaku. */
        public readonly ?string $downgradeTo = null,
        /** Tenant pemilik anggaran yang habis (bisa leluhur tenant pegawai). */
        public readonly ?int $budgetTenantId = null,
    ) {}
}
