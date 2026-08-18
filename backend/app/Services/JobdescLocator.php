<?php

namespace App\Services;

use Illuminate\Support\Collection;

/**
 * Penemu SATU jabatan utuh di dalam berkas Job Description.
 *
 * Pencarian potongan biasa (KnowledgeRetriever) tidak sanggup menjawab
 * pertanyaan "jobdesc lengkap jabatan X". Alasannya terukur:
 *
 *   - satu jabatan panjangnya ±6.400 karakter (median) dan 22% di antaranya
 *     melebihi 12.000 karakter — lebih besar daripada SELURUH anggaran konteks
 *     pencarian potongan;
 *   - potongan dinilai satu per satu, sehingga bagian yang tidak memuat kata
 *     dari pertanyaan (mis. "Wewenang", "Kualifikasi Umum") kalah skor dan
 *     hilang, padahal justru wajib ditampilkan;
 *   - lebih buruk lagi, potongan milik JABATAN LAIN ikut terbawa karena
 *     kebetulan mirip, sehingga tugas jabatan lain bisa tercampur.
 *
 * Karena itu jabatan diambil sebagai satu blok utuh: berkas dipotong pada
 * kepala halaman "Nama Jabatan : X", lalu seluruh halaman milik X digabung
 * kembali. Model menerima dokumen jabatan itu apa adanya, tanpa ada bagian
 * yang hilang dan tanpa kebocoran dari jabatan lain.
 */
class JobdescLocator
{
    /**
     * Kepala halaman Job Description, mis:
     *   "Nama Jabatan : Auditor No. Dok : Form/BDP/011-00"
     *
     * Berhenti di "No. Dok" supaya nomor formulir tidak ikut menjadi nama.
     */
    private const HEADER = '/Nama Jabatan\s*:\s*(.+?)\s+No\.\s*Dok/u';

    /**
     * Nama satu kata yang lebih pendek dari ini dianggap terlalu umum untuk
     * dicocokkan sendirian (mis. "Staff"), supaya pertanyaan biasa tidak
     * salah masuk ke mode jabatan.
     */
    private const MIN_SINGLE_TOKEN = 5;

    /**
     * Kembalikan jabatan yang ditanyakan, atau null bila pertanyaannya bukan
     * tentang sebuah jabatan — pemanggil lalu melanjutkan ke pencarian biasa.
     *
     * Bentuk kembaliannya sengaja sama persis dengan KnowledgeRetriever.
     *
     * @param  Collection<int, \App\Models\ChatbotKnowledge>  $allowed
     * @return array{passages: list<array{id:string,title:string,page:?int,version:string,text:string}>, sources: list<string>, matched: bool}|null
     */
    public function locate(string $question, Collection $allowed): ?array
    {
        if (! config('chatbot.jobdesc.enabled') || $allowed->isEmpty()) {
            return null;
        }

        $spans = $this->spans($allowed);
        if ($spans === []) {
            return null;
        }

        $wanted = $this->matchNames($question, $spans);
        if ($wanted === []) {
            return null;
        }

        $budget = max(2000, (int) config('chatbot.jobdesc.char_budget'));
        $passages = [];
        $sources = [];
        $used = 0;

        // Judul jabatan yang sama dipakai beberapa unit sekaligus — "Staff
        // Finance" muncul 6 kali, masing-masing dokumen utuh dan berdiri
        // sendiri. Semuanya ikut selama muat, DALAM KEADAAN UTUH: satu blok
        // yang tidak muat menghentikan pengumpulan, tidak dipotong separuh.
        // Jabatan setengah jadi persis kegagalan yang mau dihindari di sini.
        foreach ($wanted as $norm) {
            foreach ($spans as $span) {
                if ($span['norm'] !== $norm) {
                    continue;
                }

                $text = trim($span['text']);
                if ($text === '') {
                    continue;
                }

                $length = mb_strlen($text);

                if ($used + $length > $budget) {
                    // Sudah ada yang terkumpul: berhenti selagi utuh.
                    if ($passages !== []) {
                        break 2;
                    }

                    // Blok pertama sendirian melebihi anggaran — terpaksa
                    // dipotong, karena tidak menjawab sama sekali lebih buruk.
                    $text = $this->cut($text, $budget);
                    $length = mb_strlen($text);
                }

                $used += $length;
                $passages[] = [
                    'id' => $span['id'],
                    'title' => $span['title'],
                    'page' => null,
                    'version' => $span['version'],
                    'text' => $text,
                ];
                $sources[$span['title']] = true;
            }
        }

        if ($passages === []) {
            return null;
        }

        return [
            'passages' => $passages,
            'sources' => array_keys($sources),
            'matched' => true,
        ];
    }

    /**
     * Pecah setiap entri menjadi blok per jabatan.
     *
     * Kepala halaman berulang di SETIAP halaman jabatan yang sama, jadi
     * kepala yang namanya sama dengan sebelumnya dianggap halaman lanjutan,
     * bukan jabatan baru.
     *
     * @param  Collection<int, \App\Models\ChatbotKnowledge>  $allowed
     * @return list<array{id:string,title:string,version:string,name:string,norm:string,text:string}>
     */
    protected function spans(Collection $allowed): array
    {
        $out = [];

        foreach ($allowed as $entry) {
            $content = (string) $entry->content;

            if (! preg_match_all(self::HEADER, $content, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $version = optional($entry->updated_at)->toDateString() ?? '-';

            $starts = [];
            foreach ($m[1] as $i => $hit) {
                $norm = $this->normalize($hit[0]);
                if ($norm === '') {
                    continue;
                }

                // Halaman lanjutan dari jabatan yang sama.
                if ($starts !== [] && end($starts)['norm'] === $norm) {
                    continue;
                }

                $starts[] = [
                    'name' => trim($hit[0]),
                    'norm' => $norm,
                    // Offset preg_match_all dalam BYTE, dan "Nama Jabatan"
                    // seluruhnya ASCII — jadi aman dipotong dengan substr().
                    'at' => $m[0][$i][1],
                ];
            }

            foreach ($starts as $i => $start) {
                $end = $starts[$i + 1]['at'] ?? strlen($content);

                $out[] = [
                    'id' => sprintf('doc_%d_jd%02d', $entry->id, $i + 1),
                    'title' => (string) $entry->title,
                    'version' => $version,
                    'name' => $start['name'],
                    'norm' => $start['norm'],
                    'text' => substr($content, $start['at'], $end - $start['at']),
                ];
            }
        }

        return $out;
    }

    /**
     * Nama jabatan mana yang benar-benar disebut di pertanyaan.
     *
     * Syaratnya ketat: SELURUH kata pada nama jabatan harus ada di pertanyaan.
     * "audit" tidak akan menarik jabatan "Auditor", dan "staff" saja tidak
     * menarik "Staff Driver" — jadi pertanyaan umum tetap jatuh ke pencarian
     * biasa. Nama terpanjang menang supaya "Departement Head Internal Audit"
     * tidak kalah oleh nama yang lebih pendek.
     *
     * @param  list<array{norm:string, ...}>  $spans
     * @return list<string>
     */
    protected function matchNames(string $question, array $spans): array
    {
        $asked = $this->tokens($this->normalize($question));
        if ($asked === []) {
            return [];
        }

        $candidates = [];

        foreach ($spans as $span) {
            $norm = $span['norm'];
            if (array_key_exists($norm, $candidates)) {
                continue;
            }

            $tokens = $this->tokens($norm);
            if ($tokens === []) {
                continue;
            }

            if (count($tokens) === 1 && mb_strlen($tokens[0]) < self::MIN_SINGLE_TOKEN) {
                continue;
            }

            foreach ($tokens as $token) {
                if (! in_array($token, $asked, true)) {
                    continue 2;
                }
            }

            $candidates[$norm] = count($tokens);
        }

        if ($candidates === []) {
            return [];
        }

        arsort($candidates);

        $max = max(1, (int) config('chatbot.jobdesc.max_positions'));

        return array_slice(array_keys($candidates), 0, $max);
    }

    /** Huruf kecil, tanpa tanda baca — supaya "Non-Finansial" ≈ "non finansial". */
    protected function normalize(string $value): string
    {
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /** @return list<string> */
    protected function tokens(string $normalized): array
    {
        if ($normalized === '') {
            return [];
        }

        return array_values(array_unique(explode(' ', $normalized)));
    }

    /** Potong di batas baris terdekat supaya kalimat tidak terbelah. */
    protected function cut(string $text, int $room): string
    {
        $slice = mb_substr($text, 0, $room);
        $break = mb_strrpos($slice, "\n");

        return $break !== false && $break > $room / 2
            ? mb_substr($slice, 0, $break)
            : $slice;
    }
}
