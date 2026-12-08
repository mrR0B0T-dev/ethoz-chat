<?php

namespace App\Notifications;

use App\Services\Usage\Money;
use App\Services\Usage\UsageFormat;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Pemakaian Ethoz Chat sebuah tenant melewati satu ambang anggarannya. */
class BudgetThresholdReached extends Notification
{
    public function __construct(
        public readonly string $tenantNama,
        public readonly string $tenantKode,
        public readonly int $tenantId,
        public readonly string $periode,
        public readonly int $threshold,
        public readonly string $consumedUsd,
        public readonly string $limitUsd,
        public readonly string $mode,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $bulan = UsageFormat::periode($this->periode);
        $pct = UsageFormat::pct(Money::pct($this->consumedUsd, $this->limitUsd));

        $akibat = match ($this->mode) {
            'downgrade' => 'Setelah anggaran habis, pertanyaan dari unit ini dijawab dengan model cadangan yang lebih hemat sampai akhir bulan.',
            'block' => 'Setelah anggaran habis, pegawai di unit ini belum bisa menerima jawaban sampai akhir bulan dan diarahkan ke Tim Support HCMS.',
            default => 'Anggaran ini hanya untuk pemantauan — Ethoz Chat tetap menjawab seperti biasa.',
        };

        return (new MailMessage)
            ->subject("Anggaran Ethoz Chat {$this->tenantNama} mencapai {$this->threshold}%")
            ->greeting('Halo, Tim HC,')
            ->line("Pemakaian Ethoz Chat oleh {$this->tenantNama} ({$this->tenantKode}), termasuk seluruh unit di bawahnya, pada {$bulan} sudah mencapai {$pct} dari anggaran.")
            ->line('Terpakai '.UsageFormat::money($this->consumedUsd, 'USD').' dari anggaran '.UsageFormat::money($this->limitUsd, 'USD').'.')
            ->line($akibat)
            ->action('Buka halaman Biaya', route('admin.usage.index', ['tenant' => $this->tenantId]))
            ->salutation('Salam, Ethoz Chat');
    }
}
