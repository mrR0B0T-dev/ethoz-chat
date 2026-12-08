<?php

namespace App\Services\Usage;

/**
 * Akhir satu aliran SSE dari AnthropicClient::stream().
 *
 * Tepat satu dari tiga keadaan berlaku: complete (message_stop diterima),
 * failed (hulu menolak, mengirim galat, diam, atau putus), atau aborted
 * (pemanggil berhenti membaca — pegawai menekan "Hentikan").
 */
final class StreamOutcome
{
    public bool $complete = false;

    public bool $failed = false;

    public bool $aborted = false;

    public ?string $stopReason = null;

    public ?string $errorType = null;

    public ?int $httpStatus = null;

    public ?string $requestId = null;

    public int $latencyMs = 0;

    public TokenUsage $usage;

    public function __construct(public string $model)
    {
        $this->usage = new TokenUsage;
    }

    public function fail(string $type): void
    {
        $this->failed = true;
        $this->errorType ??= $type;
    }
}
