<?php

namespace App\Console\Commands;

use App\Models\ChatbotDocument;
use App\Models\ChatbotKnowledge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Buatkan dokumen induk untuk entri unggahan yang tersimpan sebelum masa
 * berlaku dokumen ada.
 *
 * Unggahan baru langsung mendapat dokumen induk. Entri lama tetap dipakai bot
 * tanpa induk — tetapi tanpa induk pula, pedoman lama tidak bisa ditandai
 * "digantikan" ketika revisinya diunggah. Perintah ini menutup celah itu:
 * satu dokumen per nama berkas, berstatus aktif tanpa tanggal, sehingga
 * perilaku bot tidak berubah sampai admin mengisi masa berlakunya di konsol.
 *
 * Entri manual (tanpa berkas) dibiarkan tanpa induk. Aman diulang: hanya entri
 * yang belum punya dokumen yang disentuh.
 */
class LinkLegacyDocuments extends Command
{
    protected $signature = 'chatbot:link-documents
        {--dry-run : Hanya tampilkan dokumen yang akan dibuat, jangan ubah apa pun}';

    protected $description = 'Buat dokumen induk (masa berlaku) untuk entri unggahan lama';

    /** Awalan judul entri pembuka berkas jobdesc yang dipecah (KnowledgeSplitter). */
    private const DAFTAR_ISI = 'Daftar Isi — ';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $groups = ChatbotKnowledge::query()
            ->where('source', 'document')
            ->whereNull('document_id')
            ->whereNotNull('file_name')
            ->orderBy('id')
            ->get(['id', 'title', 'file_name'])
            ->groupBy('file_name');

        $created = 0;
        $linked = 0;

        foreach ($groups as $fileName => $rows) {
            $nama = $this->nameFor((string) $fileName, $rows);

            $this->line(sprintf('  %s — %d entri  (%s)', $nama, $rows->count(), $fileName));

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use ($nama, $fileName, $rows, &$created, &$linked) {
                $document = ChatbotDocument::create([
                    'nama' => $nama,
                    'file_name' => $fileName,
                    'status' => ChatbotDocument::STATUS_AKTIF,
                ]);

                $linked += ChatbotKnowledge::whereIn('id', $rows->pluck('id'))
                    ->whereNull('document_id')
                    ->update(['document_id' => $document->id]);
                $created++;
            });
        }

        $this->info($dryRun
            ? "Mode --dry-run: {$groups->count()} dokumen akan dibuat, tidak ada yang diubah."
            : "Selesai: {$created} dokumen dibuat, {$linked} entri ditautkan.");

        return self::SUCCESS;
    }

    /**
     * Nama dokumen untuk satu berkas: judul aslinya bila masih terbaca.
     *
     * Berkas jobdesc yang dipecah menyimpan judul aslinya di entri pembuka
     * ("Daftar Isi — JOBDESC PT BDP 2026 - BATCH 1"); berkas biasa memakai
     * judul entrinya; selebihnya nama berkas tanpa ekstensi.
     */
    protected function nameFor(string $fileName, $rows): string
    {
        foreach ($rows as $row) {
            if (str_starts_with((string) $row->title, self::DAFTAR_ISI)) {
                return mb_substr((string) $row->title, mb_strlen(self::DAFTAR_ISI));
            }
        }

        return $rows->count() === 1
            ? (string) $rows->first()->title
            : pathinfo($fileName, PATHINFO_FILENAME);
    }
}
