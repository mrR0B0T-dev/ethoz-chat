<?php

namespace App\Services\Usage;

/**
 * Pemakaian token satu panggilan, dari objek `usage` Anthropic.
 *
 * Angka `usage` selalu TOTAL, bukan selisih — pada aliran pun, message_delta
 * membawa jumlah kumulatif. Karena itu merge() menimpa, dan laporan yang
 * datang belakangan menang: input dan cache dari message_start, output akhir
 * dari message_delta terakhir.
 *
 * Tulis cache dicatat per TTL karena harganya berbeda (5 menit 1,25×, 1 jam
 * 2× harga input). Bila `usage.cache_creation` tidak ada, seluruhnya dianggap
 * TTL bawaan, 5 menit.
 */
final class TokenUsage
{
    /** @var array<string, true> kolom yang benar-benar dilaporkan hulu */
    private array $seen = [];

    public function __construct(
        public int $input = 0,
        public int $output = 0,
        public int $cacheWrite5m = 0,
        public int $cacheWrite1h = 0,
        public int $cacheRead = 0,
    ) {}

    public static function fromApi(mixed $usage): self
    {
        return (new self)->merge($usage);
    }

    public function merge(mixed $usage): self
    {
        if (! is_array($usage)) {
            return $this;
        }

        foreach (['input' => 'input_tokens', 'output' => 'output_tokens', 'cacheRead' => 'cache_read_input_tokens'] as $field => $key) {
            if (($value = $this->count($usage[$key] ?? null)) !== null) {
                $this->{$field} = $value;
                $this->seen[$field] = true;
            }
        }

        $total = $this->count($usage['cache_creation_input_tokens'] ?? null);
        $byTtl = is_array($usage['cache_creation'] ?? null) ? $usage['cache_creation'] : null;

        if ($byTtl !== null) {
            $fiveMinutes = $this->count($byTtl['ephemeral_5m_input_tokens'] ?? null) ?? 0;
            $oneHour = $this->count($byTtl['ephemeral_1h_input_tokens'] ?? null) ?? 0;

            // Total yang lebih besar dari rinciannya: sisanya TTL bawaan.
            $this->cacheWrite5m = max($fiveMinutes, ($total ?? 0) - $oneHour);
            $this->cacheWrite1h = $oneHour;
        } elseif ($total !== null) {
            $this->cacheWrite5m = $total;
            $this->cacheWrite1h = 0;
        }

        return $this;
    }

    public function cacheWrite(): int
    {
        return $this->cacheWrite5m + $this->cacheWrite1h;
    }

    /**
     * Panjang prompt menurut aturan harga berjenjang: SELURUH token masukan,
     * termasuk tulis dan baca cache.
     */
    public function promptTokens(): int
    {
        return $this->input + $this->cacheWrite() + $this->cacheRead;
    }

    /**
     * Nilai sebuah kolom, atau null bila hulu tidak pernah melaporkannya —
     * chatbot_messages membedakan "0 token" dari "tidak diketahui".
     */
    public function known(string $field): ?int
    {
        return isset($this->seen[$field]) ? $this->{$field} : null;
    }

    private function count(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }
}
