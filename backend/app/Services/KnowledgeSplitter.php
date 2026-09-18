<?php

namespace App\Services;

use App\Models\ChatbotKnowledge;
use Illuminate\Support\Facades\DB;

/**
 * Menyimpan hasil ekstraksi: satu entri, atau — untuk kumpulan job
 * description — satu entri PER JABATAN.
 *
 * Entri asal (yang dibuat saat unggah, sudah terlihat di konsol admin) tetap
 * dipakai untuk blok pertama supaya id-nya tidak berubah; blok berikutnya
 * menjadi entri baru dengan nama berkas yang sama.
 */
class KnowledgeSplitter
{
    /**
     * Simpan $content ke $entry, dipecah bila berupa kumpulan job description.
     *
     * @param  ?string  $note  Catatan ekstraksi (OCR, rumus, pemotongan) untuk admin.
     * @return int Jumlah entri yang berisi setelah selesai (1 bila tidak dipecah).
     */
    public function store(ChatbotKnowledge $entry, string $content, ?string $note = null): int
    {
        $blocks = DocumentBlocks::split($content);

        if (! DocumentBlocks::isJobdescCollection($blocks)) {
            // Dokumen biasa: perilaku lama, satu entri utuh.
            $entry->markDone($content, $note);

            return 1;
        }

        $first = array_shift($blocks);

        // Blok pembuka yang bukan jabatan adalah daftar isi berkas — diberi
        // judul yang menyatakan itu, memakai judul entri asal (judul dari
        // admin, atau nama berkas tanpa ekstensi).
        $title = DocumentBlocks::isJobdesc($first)
            ? DocumentBlocks::title($first)
            : 'Daftar Isi — '.$entry->title;

        $positions = count(array_filter($blocks, fn ($block) => DocumentBlocks::isJobdesc($block)))
            + (DocumentBlocks::isJobdesc($first) ? 1 : 0);

        // Kumpulan job description memang job description: entri yang belum
        // dikategorikan admin (masih bawaan) dinaikkan ke "jobdesc", dan
        // seluruh entri hasil pemecahan mengikuti kategori entri asalnya.
        if (($entry->category ?? ChatbotKnowledge::CATEGORY_DEFAULT) === ChatbotKnowledge::CATEGORY_DEFAULT) {
            $entry->category = ChatbotKnowledge::CATEGORY_JOBDESC;
        }

        DB::transaction(function () use ($entry, $blocks, $first, $title, $positions, $note) {
            foreach ($blocks as $block) {
                ChatbotKnowledge::create([
                    'title' => DocumentBlocks::title($block),
                    'content' => $block,
                    'source' => $entry->source ?: 'document',
                    'file_name' => $entry->file_name,
                    'category' => $entry->category,
                    'char_count' => mb_strlen($block),
                    'is_active' => true,
                    'status' => ChatbotKnowledge::STATUS_DONE,
                    'processed_at' => now(),
                ]);
            }

            $summary = sprintf(
                'Dokumen dipecah menjadi %d entri (%d job description%s).',
                count($blocks) + 1,
                $positions,
                DocumentBlocks::isJobdesc($first) ? '' : ' + daftar isi',
            );

            $entry->title = $title;
            $entry->markDone($first, trim($summary.' '.($note ?? '')));
        });

        return count($blocks) + 1;
    }
}
