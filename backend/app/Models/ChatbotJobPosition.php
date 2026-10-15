<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu jabatan, hasil pembacaan baris berlabel di kepala blok job description.
 *
 * Baris ini TURUNAN dari `chatbot_knowledge`: isinya tidak pernah dikutip ke
 * pengguna, hanya dipakai untuk mencari dan menghitung. Kutipan jawaban tetap
 * diambil dari `content` entri aslinya lewat relasi knowledge().
 */
class ChatbotJobPosition extends Model
{
    protected $table = 'chatbot_job_positions';

    protected $guarded = [];

    /** Kolom yang dibaca dari dokumen — dipakai parser dan perintah pengisian. */
    public const FIELDS = ['kode', 'nama_jabatan', 'pemilik', 'unit_kerja', 'atasan_langsung'];

    public function knowledge(): BelongsTo
    {
        return $this->belongsTo(ChatbotKnowledge::class, 'knowledge_id');
    }

    /**
     * Bentuk ringkas untuk pemanggil (perintah, layanan kueri, dan nanti
     * alat pencarian model). Sengaja array biasa: langsung bisa di-JSON-kan
     * tanpa membawa kolom internal.
     *
     * @return array{nama_jabatan:string, pemilik:?string, unit_kerja:?string, atasan_langsung:?string, knowledge_id:int}
     */
    public function toSummary(): array
    {
        return [
            'nama_jabatan' => (string) $this->nama_jabatan,
            'pemilik' => $this->pemilik,
            'unit_kerja' => $this->unit_kerja,
            'atasan_langsung' => $this->atasan_langsung,
            'knowledge_id' => (int) $this->knowledge_id,
        ];
    }
}
