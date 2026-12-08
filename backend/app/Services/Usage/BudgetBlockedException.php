<?php

namespace App\Services\Usage;

use RuntimeException;

/**
 * Anggaran mode "block" milik tenant pegawai (atau leluhurnya) sudah habis.
 *
 * Dilempar AnthropicClient SEBELUM permintaan dikirim, jadi tidak ada biaya.
 * Pemanggil membalas pegawai dengan pesan baku chatbot.usage.block_message —
 * bukan galat.
 */
class BudgetBlockedException extends RuntimeException
{
    public function __construct(public readonly BudgetDecision $decision)
    {
        parent::__construct('Anggaran Ethoz Chat untuk unit ini sudah habis pada periode berjalan.');
    }
}
