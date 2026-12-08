<?php

namespace App\Services\Usage;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Konteks satu panggilan API: untuk apa, atas nama siapa, dan untuk
 * pertanyaan yang mana.
 *
 * Semua panggilan yang dilakukan untuk SATU pertanyaan pegawai — penulisan
 * ulang kueri, setiap putaran tool-use, setiap rerank, dan jawabannya —
 * memakai turn_id yang sama: mulai dari turn(), lalu for() per panggilan.
 * Biaya per pertanyaan adalah jumlah seluruh baris dengan turn_id itu.
 *
 * Panggilan latar (tanpa pegawai) memakai background(); biayanya masuk ke
 * tenant "Platform / Sistem".
 */
final class CallContext
{
    private function __construct(
        public readonly UsagePurpose $purpose,
        public readonly ?User $user,
        public readonly string $turnId,
        public readonly ?int $conversationId,
        public readonly ?int $messageId,
    ) {}

    /**
     * Satu pertanyaan pegawai. $messageId adalah pesan PERTANYAAN-nya —
     * satu-satunya pesan yang sudah ada sebelum panggilan pertama dilakukan.
     */
    public static function turn(?User $user, ?int $conversationId = null, ?int $messageId = null): self
    {
        return new self(UsagePurpose::Jawaban, $user, (string) Str::uuid(), $conversationId, $messageId);
    }

    /** Panggilan yang tidak dipicu pegawai mana pun (pekerjaan terjadwal). */
    public static function background(UsagePurpose $purpose, ?string $turnId = null): self
    {
        return new self($purpose, null, $turnId ?? (string) Str::uuid(), null, null);
    }

    /** Panggilan berikutnya dalam pertanyaan yang sama. */
    public function for(UsagePurpose $purpose): self
    {
        return new self($purpose, $this->user, $this->turnId, $this->conversationId, $this->messageId);
    }
}
