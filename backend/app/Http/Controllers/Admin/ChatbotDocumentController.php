<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ExtractDocumentText;
use App\Models\ChatbotDocument;
use App\Models\ChatbotKnowledge;
use App\Services\DocumentTextExtractor;
use App\Services\QueueRunner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class ChatbotDocumentController extends Controller
{
    /**
     * Terima berkas, simpan sementara, lalu antrekan ekstraksinya.
     *
     * Ekstraksi tidak lagi dikerjakan di sini: PDF hasil pindai harus
     * dirasterkan lalu di-OCR halaman demi halaman — hitungan menit, terlalu
     * lama untuk ditunggu peramban. Yang dikembalikan adalah entri berstatus
     * "queued"; konsol admin memantau sisanya lewat endpoint status().
     */
    public function store(Request $r, QueueRunner $queue)
    {
        $r->validate([
            'file' => [
                'required',
                'file',
                'mimes:'.implode(',', DocumentTextExtractor::supportedExtensions()),
                'max:'.config('chatbot.upload_max_kb'),
            ],
            'title' => 'nullable|string|max:120',
            // Kosong = tebak dari judul/nama berkas (ChatbotKnowledge::inferCategory).
            'category' => ['nullable', 'string', Rule::in(ChatbotKnowledge::categoryKeys())],
        ] + $this->lifecycleRules(), $this->lifecycleMessages(), $this->lifecycleAttributes());

        $file = $r->file('file');
        $disk = (string) config('chatbot.uploads.disk');

        // Berkas asli tidak ikut disimpan permanen — hanya dititipkan sampai
        // teksnya diambil, lalu dihapus oleh pekerjaan antrean.
        $stored = $file->store((string) config('chatbot.uploads.directory'), $disk);

        if ($stored === false) {
            Log::error('Unggah dokumen: berkas gagal disimpan ke penyimpanan sementara.', [
                'file' => $file->getClientOriginalName(),
                'disk' => $disk,
            ]);

            return response()->json([
                'message' => 'Berkas gagal disimpan di server. Coba lagi atau hubungi pengelola sistem.',
            ], 500);
        }

        $title = $r->title ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);

        // SATU dokumen per berkas, dibuat sebelum pemecahan: seluruh entri
        // hasil pemecahan (±142 untuk berkas jobdesc) menunjuk ke sini dan
        // berlaku/kedaluwarsa bersama-sama. Lihat KnowledgeSplitter.
        $document = ChatbotDocument::create([
            'nama' => $title,
            'nomor_dokumen' => $r->input('nomor_dokumen') ?: null,
            'versi' => $r->input('versi') ?: null,
            'berlaku_sejak' => $r->input('berlaku_sejak') ?: null,
            'berlaku_sampai' => $r->input('berlaku_sampai') ?: null,
            'status' => $r->input('status') ?: ChatbotDocument::STATUS_AKTIF,
            'file_name' => $file->getClientOriginalName(),
            'uploaded_by' => $r->user()?->id,
        ]);

        $entry = ChatbotKnowledge::create([
            'document_id' => $document->id,
            'title' => $title,
            'content' => '',
            'source' => 'document',
            'file_name' => $file->getClientOriginalName(),
            'category' => $r->input('category')
                ?: ChatbotKnowledge::inferCategory($title, $file->getClientOriginalName()),
            'char_count' => 0,
            'is_active' => true,
            'status' => ChatbotKnowledge::STATUS_QUEUED,
            'status_message' => 'Menunggu giliran diproses.',
        ]);

        ExtractDocumentText::dispatch(
            $entry->id,
            $disk,
            $stored,
            strtolower((string) $file->getClientOriginalExtension()),
            $file->getClientOriginalName(),
        );

        // Nyalakan pekerja antrean bila belum ada yang berjalan, supaya
        // ekstraksi mulai tanpa perlu menjalankan `queue:work` secara manual.
        $queue->ensure();

        // 202: diterima, hasilnya belum ada. Entri sudah terlihat di daftar
        // dengan statusnya, jadi admin tidak menunggu tanpa kabar.
        return response()->json($entry->refresh(), 202);
    }

    /**
     * Status ringkas seluruh entri hasil unggahan — dipanggil berkala oleh
     * konsol selagi ada dokumen yang belum selesai.
     *
     * Sengaja tanpa kolom `content`: daftar pengetahuan bisa berukuran
     * megabyte, sedangkan yang dibutuhkan pemantau hanya statusnya.
     */
    public function status(QueueRunner $queue)
    {
        // Jaring pengaman: kalau ada yang antre tetapi tidak ada yang
        // mengerjakan (mis. pekerja sebelumnya berhenti setelah antrean kosong,
        // lalu ada unggahan baru), nyalakan lagi di sini. Konsol memanggil
        // status secara berkala, jadi antrean tidak pernah tertinggal lama.
        $queue->ensure();

        return response()->json([
            'documents' => ChatbotKnowledge::where('source', 'document')
                ->latest()
                ->get(['id', 'title', 'file_name', 'category', 'status', 'status_message', 'char_count']),
            'queue' => $queue->health(),
        ]);
    }

    // ── Masa berlaku dokumen ─────────────────────────────────────

    /**
     * Daftar dokumen beserta keadaan berlakunya — kartu "Dokumen & Masa
     * Berlaku" di konsol. Yang bermasalah (kedaluwarsa, segera berakhir)
     * ditaruh paling atas supaya tidak terlewat.
     */
    public function index()
    {
        $today = ChatbotDocument::today();
        $order = ['segera_berakhir' => 0, 'kedaluwarsa' => 1, 'belum_berlaku' => 2, 'draf' => 3, 'aktif' => 4];

        $documents = ChatbotDocument::query()
            ->with('replacement:id,nama')
            ->withCount('knowledge')
            ->latest('id')
            ->get()
            ->map(fn (ChatbotDocument $d) => $this->present($d, $today))
            ->sortBy(fn (array $d) => $order[$d['state']] ?? 9)
            ->values();

        return response()->json(['today' => $today, 'documents' => $documents]);
    }

    /** Ubah keterangan berlaku satu dokumen. */
    public function update(Request $r, ChatbotDocument $document)
    {
        $data = $r->validate(
            ['nama' => 'required|string|max:200'] + $this->lifecycleRules(),
            $this->lifecycleMessages(),
            $this->lifecycleAttributes(),
        );

        foreach (['nomor_dokumen', 'versi', 'berlaku_sejak', 'berlaku_sampai'] as $field) {
            $data[$field] = ($data[$field] ?? null) ?: null;
        }

        $data['status'] = ($data['status'] ?? null) ?: $document->status;

        // Diaktifkan kembali (atau dijadikan draf): tautan "digantikan oleh"
        // sudah tidak benar lagi.
        if ($data['status'] !== ChatbotDocument::STATUS_KEDALUWARSA) {
            $data['digantikan_oleh'] = null;
        }

        $document->update($data);

        return response()->json($this->present($document->fresh()->load('replacement:id,nama')->loadCount('knowledge')));
    }

    /**
     * Tandai dokumen ini digantikan dokumen lain.
     *
     * Entri pengetahuannya tidak dihapus — hanya tidak dipakai bot lagi.
     */
    public function supersede(Request $r, ChatbotDocument $document)
    {
        $data = $r->validate([
            'replacement_id' => ['required', 'integer', Rule::exists('chatbot_documents', 'id')],
        ], [
            'replacement_id.required' => 'Pilih dokumen pengganti.',
            'replacement_id.*' => 'Dokumen pengganti tidak ditemukan.',
        ]);

        $replacement = ChatbotDocument::findOrFail($data['replacement_id']);

        if ($replacement->is($document)) {
            return response()->json(['message' => 'Dokumen tidak bisa digantikan oleh dirinya sendiri.'], 422);
        }

        // Pengganti harus bisa dipakai bot — sekarang atau kelak. Pengganti yang
        // kedaluwarsa atau masih draf hanya membuat dokumen ini gugur tanpa
        // ada aturan yang menggantikannya.
        $state = $replacement->state();

        if ($state === 'kedaluwarsa') {
            return response()->json(['message' => 'Dokumen pengganti sudah kedaluwarsa. Pilih dokumen yang masih berlaku.'], 422);
        }

        if ($state === 'draf') {
            return response()->json(['message' => 'Dokumen pengganti masih draf. Aktifkan dokumen pengganti lebih dulu.'], 422);
        }

        if ($document->wouldCycleWith($replacement)) {
            return response()->json(['message' => 'Penggantian ini membentuk lingkaran — dokumen pengganti sudah digantikan oleh dokumen ini.'], 422);
        }

        $document->supersedeWith($replacement);

        return response()->json($this->present($document->fresh()->load('replacement:id,nama')->loadCount('knowledge')));
    }

    /**
     * Aturan bidang masa berlaku — dipakai unggahan dan penyuntingan.
     *
     * @return array<string, mixed>
     */
    protected function lifecycleRules(): array
    {
        return [
            'nomor_dokumen' => 'nullable|string|max:120',
            'versi' => 'nullable|string|max:50',
            'berlaku_sejak' => 'nullable|date',
            'berlaku_sampai' => 'nullable|date|after_or_equal:berlaku_sejak',
            'status' => ['nullable', Rule::in(ChatbotDocument::STATUSES)],
        ];
    }

    /**
     * Pesan galat berbahasa Indonesia — aplikasi belum punya berkas terjemahan
     * validasi, dan pesan ini tampil langsung di konsol admin.
     *
     * @return array<string, string>
     */
    protected function lifecycleMessages(): array
    {
        return [
            'nama.required' => 'Nama dokumen wajib diisi.',
            'berlaku_sampai.after_or_equal' => 'Tanggal berlaku sampai tidak boleh sebelum tanggal berlaku sejak.',
            'status.in' => 'Status harus aktif, kedaluwarsa, atau draf.',
            'date' => ':attribute bukan tanggal yang sah.',
            'max' => ':attribute terlalu panjang (paling banyak :max karakter).',
        ];
    }

    /** @return array<string, string> */
    protected function lifecycleAttributes(): array
    {
        return [
            'nama' => 'Nama dokumen',
            'nomor_dokumen' => 'Nomor dokumen',
            'versi' => 'Versi',
            'berlaku_sejak' => 'Tanggal berlaku sejak',
            'berlaku_sampai' => 'Tanggal berlaku sampai',
        ];
    }

    /** @return array<string, mixed> */
    protected function present(ChatbotDocument $d, ?string $today = null): array
    {
        return [
            'id' => $d->id,
            'nama' => $d->nama,
            'nomor_dokumen' => $d->nomor_dokumen,
            'versi' => $d->versi,
            'berlaku_sejak' => $d->berlaku_sejak?->toDateString(),
            'berlaku_sampai' => $d->berlaku_sampai?->toDateString(),
            'status' => $d->status,
            'state' => $d->state($today),
            'digantikan_oleh' => $d->replacement ? ['id' => $d->replacement->id, 'nama' => $d->replacement->nama] : null,
            'file_name' => $d->file_name,
            'entries' => (int) ($d->knowledge_count ?? 0),
        ];
    }
}
