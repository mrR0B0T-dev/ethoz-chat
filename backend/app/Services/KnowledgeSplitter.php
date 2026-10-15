<?php

namespace App\Services;

use App\Models\ChatbotKnowledge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Menyimpan hasil ekstraksi: satu entri, atau — untuk kumpulan job
 * description — satu entri PER JABATAN.
 *
 * Entri asal (yang dibuat saat unggah, sudah terlihat di konsol admin) tetap
 * dipakai untuk blok pertama supaya id-nya tidak berubah; blok berikutnya
 * menjadi entri baru dengan nama berkas yang sama.
 *
 * Setiap entri yang tersimpan juga dibaca menjadi baris jabatan terstruktur
 * (lihat JobPositionParser) supaya pertanyaan yang menuntut pendaftaran dan
 * penghitungan bisa dijawab. Pembacaan itu TURUNAN: gagal membacanya tidak
 * boleh membatalkan unggahannya.
 */
class KnowledgeSplitter
{
    public function __construct(protected JobPositionParser $positions) {}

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

            // Berkas berisi SATU jabatan tetap lewat sini (pemecahan baru
            // berlaku sejak dua blok), jadi pembacaannya tetap dijalankan.
            $this->index([$entry]);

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

        $created = [];

        DB::transaction(function () use ($entry, $blocks, $first, $title, $positions, $note, &$created) {
            foreach ($blocks as $block) {
                $created[] = ChatbotKnowledge::create([
                    // Satu berkas = satu dokumen: ±142 entri jabatan berlaku
                    // dan kedaluwarsa bersama dokumen induknya.
                    'document_id' => $entry->document_id,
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

        // Di luar transaksi: satu blok yang tidak terbaca tidak boleh
        // menggulung balik 142 entri yang sudah benar.
        $this->index(array_merge([$entry], $created));

        return count($blocks) + 1;
    }

    /**
     * Catat jabatan dari entri yang baru tersimpan.
     *
     * Blok yang bukan job description (daftar isi berkas, pedoman) dilewati
     * tanpa suara — itu hasil yang benar, bukan kegagalan. Yang dicatat di log
     * hanya galat sungguhan, dan satu galat tidak menghentikan entri lainnya.
     *
     * @param  list<ChatbotKnowledge>  $entries
     */
    protected function index(array $entries): void
    {
        foreach ($entries as $entry) {
            try {
                $this->positions->syncFor($entry);
            } catch (Throwable $e) {
                Log::warning('Jabatan: entri gagal dibaca saat unggah.', [
                    'knowledge_id' => $entry->id,
                    'file' => $entry->file_name,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
