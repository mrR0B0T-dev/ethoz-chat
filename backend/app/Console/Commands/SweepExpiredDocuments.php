<?php

namespace App\Console\Commands;

use App\Models\ChatbotDocument;
use Illuminate\Console\Command;

/**
 * Tandai kedaluwarsa dokumen aktif yang masa berlakunya sudah lewat.
 *
 * Bot sudah berhenti memakai dokumen itu sejak tengah malam tanpa menunggu
 * perintah ini — ChatbotDocument::valid() membandingkan tanggalnya langsung.
 * Yang dirapikan di sini adalah STATUS-nya, supaya daftar dokumen di konsol
 * admin dan laporan apa pun yang membaca kolom status mengatakan hal yang
 * sama dengan perilaku bot.
 *
 * Dijadwalkan harian (routes/console.php). Aman diulang.
 */
class SweepExpiredDocuments extends Command
{
    protected $signature = 'chatbot:sweep-expired';

    protected $description = 'Tandai kedaluwarsa dokumen aktif yang masa berlakunya sudah lewat';

    public function handle(): int
    {
        $today = ChatbotDocument::today();

        $expired = ChatbotDocument::where('status', ChatbotDocument::STATUS_AKTIF)
            ->whereNotNull('berlaku_sampai')
            ->whereDate('berlaku_sampai', '<', $today)
            ->orderBy('id')
            ->get(['id', 'nama', 'berlaku_sampai']);

        foreach ($expired as $document) {
            $this->line(sprintf(
                '  #%d %s — berlaku sampai %s',
                $document->id,
                $document->nama,
                $document->berlaku_sampai->toDateString(),
            ));
        }

        $changed = $expired->isEmpty()
            ? 0
            : ChatbotDocument::whereIn('id', $expired->pluck('id'))
                ->update(['status' => ChatbotDocument::STATUS_KEDALUWARSA, 'updated_at' => now()]);

        $this->info("Dokumen ditandai kedaluwarsa: {$changed} (hari ini {$today}, WIB).");

        return self::SUCCESS;
    }
}
