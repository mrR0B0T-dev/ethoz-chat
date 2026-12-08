<?php

namespace App\Services;

use App\Models\ChatbotKnowledge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Memilih bagian pengetahuan yang relevan dengan pertanyaan.
 *
 * Sebelumnya SELURUH basis pengetahuan ditempel ke setiap pertanyaan. Itu boros,
 * melambat, dan justru menurunkan mutu jawaban karena model harus menyaring
 * ratusan baris yang tidak berkaitan.
 *
 * Pencarian di sini bersifat leksikal (tanpa API embedding), sehingga tidak
 * menambah biaya sama sekali dan tetap berjalan saat jaringan ke penyedia AI
 * bermasalah. Dokumen panjang dipecah menjadi paragraf agar yang terkirim hanya
 * bagian yang benar-benar menjawab.
 *
 * Dua tahap: candidates() meminta SEDIKIT entri yang cocok lewat indeks
 * FULLTEXT MySQL — basis pengetahuan ±3,25 juta karakter tidak pernah dimuat
 * utuh ke PHP — lalu retrieve() menilai potongan-potongannya seperti semula.
 */
class KnowledgeRetriever
{
    public function __construct(protected JobdescLocator $jobdesc) {}

    /** Kata umum Bahasa Indonesia + kata tanya: tidak membedakan dokumen. */
    private const STOPWORDS = [
        'yang', 'dan', 'di', 'ke', 'dari', 'untuk', 'pada', 'dengan', 'adalah', 'itu',
        'ini', 'atau', 'sebagai', 'dalam', 'tidak', 'bisa', 'akan', 'oleh', 'juga',
        'sudah', 'saya', 'kamu', 'anda', 'apa', 'apakah', 'bagaimana', 'berapa',
        'kapan', 'siapa', 'mengapa', 'kenapa', 'ada', 'jika', 'bila', 'agar', 'saat',
        'saja', 'lagi', 'punya', 'boleh', 'harus', 'dapat', 'tolong', 'mohon',
        'dimana', 'mana', 'the', 'and', 'for',
        'are', 'was', 'how', 'what', 'when', 'who', 'why', 'can', 'does', 'nya',
    ];

    /** Batas kata pada kueri FULLTEXT — cukup untuk pertanyaan sepanjang apa pun. */
    private const MAX_QUERY_TERMS = 12;

    /** Konstanta peredam reciprocal rank fusion — nilai lazimnya, lihat fuse(). */
    private const FUSION_K = 60;

    /**
     * Pencarian untuk satu giliran percakapan, dilebarkan bertahap sebelum
     * menyerah.
     *
     * $query adalah kueri hasil resolusi percakapan (FollowUpResolver);
     * $original adalah pesan pengguna apa adanya. Untuk pertanyaan yang
     * berdiri sendiri keduanya sama, dan tahap 1–2 persis jalur lama.
     *
     *   1. Kandidat FULLTEXT dari KEDUA teks bila berbeda — digabung, yang
     *      ganda dibuang per id, diperingkat ulang (candidatesFor()). Tulisan
     *      ulang yang meleset tidak menghapus maksud harfiah pengguna.
     *   2. Potongan dinilai dengan kata dari kedua teks (retrieve()).
     *   3. Masih kosong: entri yang JUDULNYA memuat dua kata terpanjang
     *      kueri (titleMatches()).
     *   4. Baru setelah itu matched=false — controller membalas penolakan
     *      baku tanpa memanggil model.
     *
     * Setiap jalur tetap melewati ChatbotKnowledge::ready() di dalam SQL.
     *
     * $extraPassages menambah batas `max_passages` untuk giliran ini saja:
     * simulasi perhitungan butuh beberapa potongan aturan sekaligus (matriks
     * fasilitas, tiga tabel plafon, transportasi, pengurangan bila makan
     * ditanggung). Anggaran karakter konteks tetap berlaku.
     *
     * @return array{passages: list<array{id:string,title:string,page:?int,version:string,text:string}>, sources: list<string>, matched: bool}
     */
    public function search(string $query, ?string $original = null, int $extraPassages = 0): array
    {
        $texts = [$query];

        if ($original !== null && trim($original) !== '' && trim($original) !== trim($query)) {
            $texts[] = $original;
        }

        $text = implode("\n", $texts);
        $rows = $this->candidatesFor($texts);
        $found = $this->retrieve($text, $rows, $extraPassages);

        if ($found['matched']) {
            return $found;
        }

        // Hanya entri yang belum dinilai di atas. Bila tahap 1 sudah memindai
        // seluruh entri (tanpa FULLTEXT / tanpa hasil), tidak ada yang tersisa.
        $seen = $rows->pluck('id')->flip();
        $titled = $this->titleMatches($query)->reject(fn ($row) => $seen->has($row->id));

        return $titled->isEmpty() ? $found : $this->retrieve($text, $titled->values(), $extraPassages);
    }

    /**
     * Entri yang layak dinilai untuk pertanyaan ini.
     *
     * Di MySQL: MATCH … AGAINST pada indeks ftx_knowledge, diurutkan menurut
     * relevansinya, dibatasi `chatbot.retrieval.candidate_rows`. Penyaringan
     * ready() ikut di dalam SQL supaya batasnya tetap tepat.
     *
     * Jalur pemindaian penuh (seluruh entri ready) tetap ada untuk:
     *   - penggerak lain (pengujian memakai SQLite, tanpa FULLTEXT);
     *   - pertanyaan tanpa kata bermakna;
     *   - hasil kosong — InnoDB mencocokkan AWALAN ("cuti*"), sedangkan
     *     penilai potongan juga mengenali kata di tengah ("keterlambatan" ~
     *     "lambat"). Pada kasus langka itu perilakunya tidak boleh lebih
     *     buruk daripada sebelum ada indeks.
     *
     * @return Collection<int, ChatbotKnowledge>
     */
    public function candidates(string $question): Collection
    {
        return $this->candidatesFor([$question]);
    }

    /**
     * Kandidat untuk beberapa teks sekaligus — kueri hasil resolusi dan pesan
     * asli pengguna (lihat search()).
     *
     * Tiap teks menjadi kueri FULLTEXT sendiri dan hasilnya digabung lewat
     * peringkat (fuse()). Teks tanpa kata bermakna ("ya") dilewati, alih-alih
     * memicu pemindaian penuh; jalur pemindaian penuh selebihnya sama persis
     * dengan candidates().
     *
     * @param  list<string>  $texts
     * @return Collection<int, ChatbotKnowledge>
     */
    protected function candidatesFor(array $texts): Collection
    {
        $queries = array_values(array_unique(array_filter(
            array_map(fn (string $text) => $this->booleanQuery($text), $texts),
        )));

        if ($queries === [] || ! $this->fulltextAvailable()) {
            return ChatbotKnowledge::ready()->get();
        }

        $limit = max(1, (int) config('chatbot.retrieval.candidate_rows'));

        $rows = $this->fuse(
            array_map(fn (string $query) => $this->fulltextRows($query, $limit), $queries),
            $limit,
        );

        return $rows->isEmpty() ? ChatbotKnowledge::ready()->get() : $rows;
    }

    /**
     * Satu kueri FULLTEXT: entri ready() yang cocok, urut relevansi.
     *
     * Satu-satunya tempat MATCH … AGAINST dijalankan — pengujian (SQLite,
     * tanpa FULLTEXT) menggantinya untuk meniru MySQL.
     *
     * @return Collection<int, ChatbotKnowledge>
     */
    protected function fulltextRows(string $booleanQuery, int $limit): Collection
    {
        return $this->matching(ChatbotKnowledge::ready(), $booleanQuery)
            ->limit($limit)
            ->get();
    }

    /**
     * Gabungkan beberapa daftar hasil FULLTEXT menjadi satu peringkat.
     *
     * Skor MATCH dari dua kueri yang berbeda tidak bisa dibandingkan, jadi
     * yang dipakai PERINGKAT-nya (reciprocal rank fusion): entri yang
     * ditemukan kedua kueri naik ke atas, sisanya berselang-seling, dan
     * daftar pertama — kueri hasil resolusi — menang bila seri. Entri yang
     * sama hanya muncul sekali. Satu daftar saja kembali dalam urutan aslinya.
     *
     * @param  list<Collection<int, ChatbotKnowledge>>  $lists
     * @return Collection<int, ChatbotKnowledge>
     */
    protected function fuse(array $lists, int $limit): Collection
    {
        $rows = [];
        $scores = [];

        foreach ($lists as $list) {
            foreach ($list->values() as $rank => $row) {
                $rows[$row->id] ??= $row;
                $scores[$row->id] = ($scores[$row->id] ?? 0) + 1 / (self::FUSION_K + $rank);
            }
        }

        // arsort() stabil sejak PHP 8: yang seri tetap dalam urutan masuknya.
        arsort($scores);

        return collect(array_keys(array_slice($scores, 0, $limit, true)))
            ->map(fn ($id) => $rows[$id])
            ->values();
    }

    /**
     * Upaya terakhir sebelum menyerah: entri yang JUDULNYA memuat dua kata
     * terpanjang kueri, lewat LIKE '%…%'.
     *
     * FULLTEXT hanya mengenali AWALAN kata — "nilai*" tidak menemukan
     * "Penilaian" — dan kandidatnya dibatasi candidate_rows. LIKE pada judul
     * menangkap kata di tengah, dan murah karena judul pendek.
     *
     * KEDUA kata wajib ada (AND), bukan salah satu: satu kata panjang yang
     * umum ("perusahaan", "ketentuan") ada di puluhan judul. Menariknya akan
     * mengirim dokumen yang tidak berkaitan ke model untuk pertanyaan yang
     * jawabannya memang tidak ada — penolakan baku harus tetap terjadi.
     *
     * @return Collection<int, ChatbotKnowledge>
     */
    protected function titleMatches(string $query): Collection
    {
        $terms = $this->terms($query);

        // usort() stabil: kata yang sama panjang tetap urut kemunculan.
        usort($terms, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
        $longest = array_slice($terms, 0, 2);

        if ($longest === []) {
            return collect();
        }

        $rows = ChatbotKnowledge::ready();

        // Kata hanya berisi huruf/angka (tokenize()), jadi tidak ada % atau _
        // yang perlu di-escape.
        foreach ($longest as $term) {
            $rows->where('title', 'like', '%'.$term.'%');
        }

        return $rows->orderBy('id')
            ->limit(max(1, (int) config('chatbot.retrieval.candidate_rows')))
            ->get();
    }

    /**
     * Kueri BOOLEAN MODE dari sebuah pertanyaan, atau null bila tidak ada
     * kata yang bisa dicari.
     *
     * Kata dipotong pada huruf/angka, dibuang bila kata umum atau lebih
     * pendek dari 3 huruf, lalu diberi "*" agar cocok dengan imbuhan di
     * belakangnya ("cuti*" ~ "cutinya"). Tanpa operator "+": entri cukup
     * memuat SEBAGIAN kata; relevansinya yang mengurutkan.
     *
     * InnoDB mengabaikan kata yang lebih pendek dari innodb_ft_min_token_size
     * (bawaan 3) — batas 3 huruf di tokenize() sengaja disamakan.
     */
    public function booleanQuery(string $question): ?string
    {
        $terms = array_slice($this->terms($question), 0, self::MAX_QUERY_TERMS);

        if ($terms === []) {
            return null;
        }

        return implode(' ', array_map(fn ($term) => $term.'*', $terms));
    }

    /**
     * Kata yang bisa dicari dari sebuah teks: unik, dalam urutan kemunculan.
     *
     * Publik supaya FollowUpResolver menghitung "berapa kata yang bisa
     * dicari" dengan aturan yang SAMA persis dengan pencariannya sendiri —
     * termasuk batas 3 huruf (innodb_ft_min_token_size) dan kata umumnya.
     *
     * @return list<string>
     */
    public function terms(string $text): array
    {
        return array_values(array_unique($this->tokenize($text)));
    }

    /**
     * Saring + urutkan menurut MATCH … AGAINST. Kolom pada MATCH harus persis
     * sama dengan kolom indeks ftx_knowledge (title, content).
     *
     * @param  Builder<ChatbotKnowledge>  $query
     * @return Builder<ChatbotKnowledge>
     */
    protected function matching(Builder $query, string $booleanQuery): Builder
    {
        $match = 'MATCH(title, content) AGAINST (? IN BOOLEAN MODE)';

        return $query
            ->whereRaw($match, [$booleanQuery])
            ->orderByRaw($match.' DESC', [$booleanQuery])
            ->orderBy('id');
    }

    /** FULLTEXT hanya ada di MySQL/MariaDB; pengujian berjalan di SQLite. */
    protected function fulltextAvailable(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * @return array{passages: list<array{id:string,title:string,page:?int,version:string,text:string}>, sources: list<string>, matched: bool}
     */
    public function retrieve(string $question, Collection $allowed, int $extraPassages = 0): array
    {
        $empty = ['passages' => [], 'sources' => [], 'matched' => false];

        if ($allowed->isEmpty()) {
            return $empty;
        }

        // Pertanyaan tentang sebuah jabatan dijawab dari dokumen jabatan itu
        // secara UTUH, bukan dari potongan terbaik. Lihat JobdescLocator:
        // pencarian potongan terbukti menjatuhkan bagian "Wewenang" dan
        // "Kualifikasi Umum", sekaligus menyeret potongan jabatan lain.
        $jobdesc = $this->jobdesc->locate($question, $allowed);

        if ($jobdesc !== null) {
            return $jobdesc;
        }

        $terms = $this->tokenize($question);

        // Pertanyaan tanpa kata bermakna (mis. "halo") — jangan tebak, biarkan
        // model menjawab dari gaya bicaranya saja.
        if ($terms === []) {
            return $empty;
        }

        $passages = $this->passages($allowed);
        if ($passages === []) {
            return $empty;
        }

        $idf = $this->idf($passages, $terms);

        $scored = [];
        foreach ($passages as $p) {
            $score = $this->score($p, $terms, $idf);
            if ($score > 0) {
                $p['score'] = $score;
                $scored[] = $p;
            }
        }

        if ($scored === []) {
            return $empty;
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        return $this->assemble($scored, $extraPassages);
    }

    /** Susun potongan terbaik sampai batas anggaran, tetap urut per dokumen. */
    protected function assemble(array $scored, int $extraPassages = 0): array
    {
        $maxPassages = max(1, (int) config('chatbot.retrieval.max_passages')) + max(0, $extraPassages);
        $budget = max(500, (int) config('chatbot.retrieval.context_char_budget'));

        // Buang potongan yang jauh lebih lemah daripada yang terbaik: kecocokan
        // satu kata umum tidak cukup untuk ikut membebani prompt.
        $floor = $scored[0]['score'] * (float) config('chatbot.retrieval.min_score_ratio');
        $scored = array_values(array_filter($scored, fn ($p) => $p['score'] >= $floor));

        $picked = [];
        $used = 0;

        foreach (array_slice($scored, 0, $maxPassages) as $p) {
            $length = mb_strlen($p['text']);
            if ($used + $length > $budget && $picked !== []) {
                break;
            }
            $picked[] = $p;
            $used += $length;
        }

        // Kembalikan ke urutan asli dokumen supaya alur kalimat tetap masuk akal.
        usort($picked, fn ($a, $b) => [$a['title'], $a['order']] <=> [$b['title'], $b['order']]);

        $sources = [];

        foreach ($picked as $p) {
            $sources[$p['title']] = true;
        }

        return [
            // Potongan beserta keterangannya; ChatbotService merangkainya
            // menjadi blok <DOKUMEN> agar kutipannya bisa diberi sumber.
            'passages' => array_map(fn ($p) => [
                'id' => $p['id'],
                'title' => $p['title'],
                'page' => $p['page'],
                'version' => $p['version'],
                'text' => $p['text'],
            ], $picked),
            'sources' => array_keys($sources),
            'matched' => true,
        ];
    }

    /**
     * Pecah tiap entri menjadi potongan seukuran paragraf.
     *
     * `title` dipakai dua hal: menyusun daftar `sources` untuk halaman
     * pemantauan admin, dan ikut ditokenkan agar judul bisa mencocokkan.
     *
     * `page` dan `version` TIDAK ikut ke prompt — sejak jawaban dikelompokkan
     * per Perihal, model tidak lagi menerima keterangan asal dokumen sama
     * sekali (lihat ChatbotService::renderKonteks). Keduanya dipertahankan
     * sebagai metadata sisi-server saja.
     *
     * @return list<array{id:string, title:string, page:?int, version:string, text:string, order:int, tokens:list<string>}>
     */
    protected function passages(Collection $allowed): array
    {
        $size = max(300, (int) config('chatbot.retrieval.passage_chars'));
        $out = [];

        foreach ($allowed as $entry) {
            $content = trim((string) $entry->content);
            if ($content === '') {
                continue;
            }

            $version = optional($entry->updated_at)->toDateString() ?? '-';

            foreach ($this->split($content, $size) as $i => $chunk) {
                $out[] = [
                    'id' => sprintf('doc_%d_c%02d', $entry->id, $i + 1),
                    'title' => (string) $entry->title,
                    'page' => $this->pageOf($chunk),
                    'version' => $version,
                    'text' => $chunk,
                    'order' => $i,
                    // Judul ikut ditokenkan agar "panduan cuti" cocok lewat judulnya.
                    'tokens' => $this->tokenize($entry->title.' '.$chunk),
                ];
            }
        }

        return $out;
    }

    /**
     * Nomor halaman potongan, dari penanda "[Halaman N]" pertama di dalamnya.
     *
     * Bila potongan dimulai di tengah halaman, penandanya berada di potongan
     * sebelumnya — karena itu split() sengaja selalu memulai potongan baru
     * pada batas halaman, sehingga penandanya ikut terbawa.
     */
    protected function pageOf(string $chunk): ?int
    {
        return preg_match('/\[Halaman (\d+)\]/u', $chunk, $m) ? (int) $m[1] : null;
    }

    /**
     * Potong pada batas paragraf, jangan di tengah kalimat.
     *
     * @return list<string>
     */
    protected function split(string $text, int $size): array
    {
        $paragraphs = preg_split('/\n{2,}/u', $text) ?: [$text];

        $chunks = [];
        $buffer = '';

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }

            /*
             | Batas struktur: halaman baru, BAB, atau Pasal selalu memulai
             | potongan baru. Kutipan yang terpotong di tengah pasal terbaca
             | sebagai jawaban yang salah walaupun modelnya patuh — dan
             | penanda "[Halaman N]" harus ikut di potongan yang sama supaya
             | nomor halamannya bisa dikutip.
             */
            if ($buffer !== '' && $this->startsSection($paragraph)) {
                $chunks[] = $buffer;
                $buffer = '';
            }

            // Paragraf tunggal yang sangat panjang dipotong per baris.
            if (mb_strlen($paragraph) > $size * 2) {
                if ($buffer !== '') {
                    $chunks[] = $buffer;
                    $buffer = '';
                }
                foreach ($this->splitLong($paragraph, $size) as $piece) {
                    $chunks[] = $piece;
                }

                continue;
            }

            if ($buffer !== '' && mb_strlen($buffer) + mb_strlen($paragraph) + 1 > $size) {
                $chunks[] = $buffer;
                $buffer = $paragraph;
            } else {
                $buffer = $buffer === '' ? $paragraph : $buffer."\n".$paragraph;
            }
        }

        if ($buffer !== '') {
            $chunks[] = $buffer;
        }

        return $chunks;
    }

    /** Awal satuan struktur dokumen: halaman, bab, pasal, atau lampiran. */
    protected function startsSection(string $paragraph): bool
    {
        return (bool) preg_match(
            '/^\s*(\[Halaman \d+\]|BAB\s+[IVXLC\d]|Pasal\s+\d|LAMPIRAN\b)/ui',
            $paragraph,
        );
    }

    /** @return list<string> */
    protected function splitLong(string $paragraph, int $size): array
    {
        $lines = preg_split('/\n/u', $paragraph) ?: [$paragraph];
        $chunks = [];
        $buffer = '';

        foreach ($lines as $line) {
            if ($buffer !== '' && mb_strlen($buffer) + mb_strlen($line) + 1 > $size) {
                $chunks[] = $buffer;
                $buffer = $line;
            } else {
                $buffer = $buffer === '' ? $line : $buffer."\n".$line;
            }
        }

        if ($buffer !== '') {
            $chunks[] = $buffer;
        }

        // Baris tunggal raksasa (mis. tabel satu baris) dipotong keras.
        $final = [];
        foreach ($chunks as $chunk) {
            if (mb_strlen($chunk) <= $size * 2) {
                $final[] = $chunk;

                continue;
            }
            foreach (str_split($chunk, $size) as $piece) {
                $final[] = $piece;
            }
        }

        return $final;
    }

    /**
     * Bobot kelangkaan kata: kata yang muncul di mana-mana kurang menentukan.
     *
     * @param  list<string>  $terms
     * @return array<string, float>
     */
    protected function idf(array $passages, array $terms): array
    {
        $total = count($passages);
        $idf = [];

        foreach ($terms as $term) {
            $hits = 0;
            foreach ($passages as $p) {
                if ($this->contains($p['tokens'], $term)) {
                    $hits++;
                }
            }
            $idf[$term] = log(1 + ($total / max(1, $hits)));
        }

        return $idf;
    }

    /**
     * @param  list<string>  $terms
     * @param  array<string, float>  $idf
     */
    protected function score(array $passage, array $terms, array $idf): float
    {
        $tokens = $passage['tokens'];
        if ($tokens === []) {
            return 0.0;
        }

        $counts = array_count_values($tokens);
        $score = 0.0;
        $distinct = 0;

        foreach ($terms as $term) {
            $tf = 0;

            if (isset($counts[$term])) {
                $tf = $counts[$term];
            } else {
                // Kecocokan awalan menangkap imbuhan: "cuti" ~ "cutinya",
                // "ambil" ~ "pengambilan". Bobotnya separuh kecocokan penuh.
                foreach ($counts as $token => $n) {
                    if ($this->prefixMatch((string) $token, $term)) {
                        $tf += $n * 0.5;
                    }
                }
            }

            if ($tf > 0) {
                $distinct++;
                // Peredaman logaritmik: pengulangan tidak boleh mendominasi.
                $score += (1 + log($tf)) * ($idf[$term] ?? 1.0);
            }
        }

        if ($distinct === 0) {
            return 0.0;
        }

        // Potongan yang memuat lebih banyak kata kunci berbeda lebih meyakinkan.
        $coverage = $distinct / max(1, count($terms));
        $score *= (0.5 + $coverage);

        // Normalisasi panjang ringan agar potongan panjang tidak otomatis menang.
        return $score / sqrt(max(1, count($tokens) / 60));
    }

    /** @param list<string> $tokens */
    protected function contains(array $tokens, string $term): bool
    {
        if (in_array($term, $tokens, true)) {
            return true;
        }

        foreach ($tokens as $token) {
            if ($this->prefixMatch($token, $term)) {
                return true;
            }
        }

        return false;
    }

    protected function prefixMatch(string $token, string $term): bool
    {
        if (mb_strlen($term) < 5 || mb_strlen($token) < 5) {
            return false;
        }

        return str_contains($token, $term) || str_contains($term, $token);
    }

    /** @return list<string> */
    protected function tokenize(string $text): array
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;

        $tokens = [];
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $token) {
            if ($token === '' || mb_strlen($token) < 3) {
                continue;
            }
            if (in_array($token, self::STOPWORDS, true)) {
                continue;
            }
            $tokens[] = $token;
        }

        return $tokens;
    }
}
