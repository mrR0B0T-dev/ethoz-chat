<?php

namespace App\Services\Usage;

use Carbon\CarbonImmutable;

/** Hasil satu panggilan API, sebagaimana dicatat di buku besar. */
final class CallResult
{
    public function __construct(
        /** Model yang benar-benar dipakai (dari respons bila ada). */
        public readonly string $model,
        public readonly TokenUsage $usage,
        /** Saat panggilan dimulai — penentu tarif yang berlaku. */
        public readonly CarbonImmutable $startedAt,
        public readonly ?int $latencyMs = null,
        public readonly bool $isError = false,
        public readonly ?int $httpStatus = null,
        public readonly ?string $errorType = null,
        public readonly ?string $requestId = null,
        public readonly bool $downgraded = false,
    ) {}
}
