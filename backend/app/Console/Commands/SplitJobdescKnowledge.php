<?php

namespace App\Console\Commands;

use App\Models\ChatbotKnowledge;
use App\Services\DocumentBlocks;
use App\Services\KnowledgeSplitter;
use Illuminate\Console\Command;

/**
 * Pecah entri lama yang masih memuat SATU berkas job description utuh.
 *
 * Unggahan baru sudah dipecah otomatis oleh KnowledgeSplitter. Perintah ini
 * untuk berkas yang terlanjur tersimpan sebelum itu ada — tanpa perlu
 * mengunduh, menghapus, dan mengunggah ulang tiga berkas berukuran ±1 MB.
 *
 * Aman diulang: entri yang sudah tinggal satu jabatan bukan lagi "kumpulan",
 * jadi dilewati.
 */
class SplitJobdescKnowledge extends Command
{
    protected $signature = 'chatbot:split-jobdesc
        {--dry-run : Hanya tampilkan entri yang akan dipecah, jangan ubah apa pun}';

    protected $description = 'Pecah entri kumpulan job description menjadi satu entri per jabatan';

    public function handle(KnowledgeSplitter $splitter): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $total = 0;

        $entries = ChatbotKnowledge::where('status', ChatbotKnowledge::STATUS_DONE)
            ->orderBy('id')
            ->get(['id', 'title', 'char_count']);

        foreach ($entries as $summary) {
            // Isi dimuat satu per satu — beberapa entri berukuran jutaan karakter.
            $entry = ChatbotKnowledge::find($summary->id);
            $blocks = DocumentBlocks::split((string) $entry->content);

            if (! DocumentBlocks::isJobdescCollection($blocks)) {
                continue;
            }

            $this->line(sprintf(
                '#%d "%s" — %s karakter, %d blok',
                $entry->id, $entry->title, number_format($entry->char_count), count($blocks),
            ));

            if ($dryRun) {
                continue;
            }

            $created = $splitter->store($entry, (string) $entry->content, $entry->status_message);
            $total += $created;

            $this->info("  → {$created} entri. {$entry->status_message}");
        }

        $this->info($dryRun
            ? 'Mode --dry-run: tidak ada yang diubah.'
            : ($total === 0 ? 'Tidak ada entri kumpulan yang perlu dipecah.' : "Selesai: {$total} entri kini tersedia."));

        return self::SUCCESS;
    }
}
