<?php

namespace App\Console\Commands;

use App\Models\ChatbotJobPosition;
use App\Models\ChatbotKnowledge;
use App\Services\JobPositionParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Isi `chatbot_job_positions` dari entri pengetahuan yang sudah ada.
 *
 * Unggahan baru mengisinya sendiri (lihat KnowledgeSplitter). Perintah ini
 * untuk entri yang terlanjur tersimpan sebelum lapisan terstruktur ada, dan
 * untuk membangun ulang seluruh tabel setelah pola pembacaan diperbaiki.
 *
 * Aman diulang: tiap entri memperbarui barisnya sendiri, tidak menambah baris
 * baru (knowledge_id unik).
 */
class ParseJobPositions extends Command
{
    protected $signature = 'chatbot:parse-positions
        {--fresh : Kosongkan tabel jabatan lebih dulu, lalu baca ulang semuanya}';

    protected $description = 'Baca baris berlabel job description menjadi tabel jabatan terstruktur';

    public function handle(JobPositionParser $parser): int
    {
        if ($this->option('fresh')) {
            ChatbotJobPosition::truncate();
            $this->warn('Tabel jabatan dikosongkan.');
        }

        $parsed = 0;
        $skipped = 0;
        $failed = 0;

        // Hanya id yang di-chunk; isinya dimuat satu per satu karena satu
        // entri bisa puluhan ribu karakter.
        ChatbotKnowledge::where('source', 'document')
            ->orderBy('id')
            ->select('id')
            ->chunkById(200, function ($chunk) use ($parser, &$parsed, &$skipped, &$failed) {
                foreach ($chunk as $row) {
                    $entry = ChatbotKnowledge::find($row->id);

                    if ($entry === null) {
                        continue;
                    }

                    try {
                        if ($parser->syncFor($entry) !== null) {
                            $parsed++;
                        } else {
                            $skipped++;
                        }
                    } catch (Throwable $e) {
                        // Satu blok rusak tidak boleh menghentikan sisanya.
                        $failed++;
                        $this->line("  <fg=red>gagal</> #{$entry->id} {$entry->title}: {$e->getMessage()}");
                        Log::warning('Jabatan: entri gagal dibaca.', [
                            'knowledge_id' => $entry->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $this->newLine();
        $this->info("Terbaca sebagai jabatan : {$parsed}");
        $this->line("Dilewati (bukan jabatan): {$skipped}");
        $this->line('Gagal dibaca            : '.$failed);
        $this->newLine();
        $this->info('Total baris jabatan di tabel: '.ChatbotJobPosition::count());

        return self::SUCCESS;
    }
}
