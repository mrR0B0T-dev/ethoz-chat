<?php

namespace App\Services\Usage;

/** Tenant sebuah panggilan saat terjadi — yang dibekukan di buku besar. */
final class ResolvedTenant
{
    public function __construct(
        public readonly int $id,
        public readonly string $path,
        public readonly ?string $unitKerjaRaw,
    ) {}
}
