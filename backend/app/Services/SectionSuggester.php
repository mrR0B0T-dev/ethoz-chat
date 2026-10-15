<?php

namespace App\Services;

use App\Models\ChatbotKnowledge;
use Illuminate\Support\Collection;

/**
 * Saran pertanyaan lanjutan ("chip") dari JUDUL BAGIAN dokumen yang baru saja
 * dipakai menjawab — tanpa panggilan model tambahan.
 *
 * Setiap saran adalah bagian yang benar-benar ada, dan berisi, di entri yang
 * ditemukan pencarian. Chip karena itu tidak mungkin menawarkan sesuatu yang
 * tidak ada di basis pengetahuan — kegagalan yang dulu terjadi saat model
 * sendiri menawarkan topik ("tinggal bilang ya") lalu menolak begitu pengguna
 * menerimanya.
 *
 * Setiap saran membawa pertanyaan UTUH yang menyebut subjeknya ("Apa wewenang
 * Staff Driver?"), bukan satu kata, sehingga mengetuk chip tidak pernah
 * membutuhkan resolusi pesan lanjutan.
 */
class SectionSuggester
{
    /**
     * Baris judul bagian, disetel pada isi basis pengetahuan yang tersimpan:
     *
     *   D. WEWENANG — Staff Driver (Aditia Pradana)               job description
     *   II.C. RANGE NILAI — Pedoman Pelaksanaan BDP Easy PT …     pedoman
     *   2. FASILITAS PINJAMAN DARURAT                             surat edaran, memo
     *
     * Wajib penomoran (A. / 1. / II. / II.C. / II.B.1.) DAN judul berhuruf
     * kapital. Salah satunya saja terlalu longgar untuk data ini: baris kapital
     * tanpa nomor kebanyakan sisa tata letak ("MEMO", "PIHAK PERTAMA",
     * "- SPK"), dan baris bernomor berhuruf campuran kebanyakan butir daftar
     * ("1. Direktur Utama — Ronny Amir"). Batas 80 karakter berlaku pada
     * JUDULNYA saja — konteks " — Pedoman Pelaksanaan …" membuat banyak baris
     * pedoman melewati 80. Judul tanpa angka, supaya kode kompetensi
     * ("1. MKK-CAF-001 — …") tidak ikut.
     *
     * Ditambah tiga syarat di heading() dan sections(): baris tidak diakhiri
     * titik, judulnya memuat kata sungguhan (bukan singkatan belaka seperti
     * baris bagan "1. DIR BFA — Nama"), dan bagiannya berisi. Hasilnya pada
     * basis pengetahuan per Oktober 2026: tepat enam bagian (A–F) pada ke-426
     * job description, 134 bagian pedoman, 10 bagian memo dan surat edaran.
     */
    public const HEADING = '/^(?<enum>(?:[IVXLC]+|[A-Z]|\d{1,3})(?:\.(?:[IVXLC]+|[A-Z]|\d{1,3}))*\.)[ \t]+'
        .'(?<title>\p{Lu}[\p{Lu}\s&\/,()\'’\-]{2,79}?)(?:[ \t]+[—–][ \t]+(?<context>.+))?$/u';

    /**
     * Bagian kerangka dokumen: ada di hampir setiap dokumen dan nyaris tidak
     * pernah ditanyakan, padahal jatah chip hanya MAX.
     */
    public const SKIP = [
        'PENDAHULUAN', 'PENUTUP', 'KETENTUAN PENUTUP', 'KETENTUAN PERALIHAN',
        'DASAR PELAKSANAAN', 'MAKSUD', 'TUJUAN', 'MAKSUD DAN TUJUAN',
        'ISTILAH DAN DEFINISI', 'PERNYATAAN DAN PENANDATANGAN',
    ];

    /**
     * Bagian dianggap sudah ditanyakan bila sebanyak ini kata judulnya ada di
     * kueri. Bukan harus semua: "PENERBITAN SLIP GAJI" sudah dijawab oleh
     * "kapan e-slip terbit?". Bukan pula separuh: "CUTI SAKIT" belum dijawab
     * oleh "berapa lama cuti haid?".
     */
    private const ADDRESSED_SHARE = 2 / 3;

    /** Batas jumlah chip. */
    public const MAX = 4;

    /** Panjang label di chip; pertanyaannya tetap memakai judul utuh. */
    private const LABEL_CHARS = 32;

    /** Garis bawah judul ("=====") dan pemisah lain — bukan isi bagian. */
    private const SEPARATOR = '/^[=\-_*·•]{3,}$/u';

    /** Kata tugas yang ditulis huruf kecil di tengah judul. */
    private const MINOR_WORDS = [
        'dan', 'atau', 'di', 'ke', 'dari', 'untuk', 'pada', 'dengan', 'yang',
        'dalam', 'serta', 'oleh', 'per', 'tentang', 'bagi', 'sebagai',
    ];

    public function __construct(protected KnowledgeRetriever $retriever) {}

    /**
     * Saran untuk jawaban yang disusun dari $passages.
     *
     * $query adalah kueri yang dicari — hasil resolusi bila pesannya lanjutan
     * ("ya" → "Berapa range nilai Competency?") — dan dipakai untuk menyisihkan
     * bagian yang sudah ditanyakan.
     *
     * @param  list<array{id:string,title:string,text:string}>  $passages
     * @return list<array{label:string, question:string}>
     */
    public function suggest(string $query, array $passages): array
    {
        if ($passages === []) {
            return [];
        }

        $asked = $this->retriever->terms($query);
        $entries = $this->entries($passages);
        $candidates = [];

        foreach ($this->groupByEntry($passages) as $entryId => $group) {
            $entry = $entries->get($entryId);

            if ($entry === null) {
                continue;
            }

            $found = $this->isJobdesc($group[0])
                ? $this->fromPositions($group, $asked)
                : $this->fromDocument($entry, $group, $asked);

            array_push($candidates, ...$found);
        }

        // Bagian yang ikut terambil pencarian lebih dulu, lalu yang terdekat
        // dengannya; usort() stabil, jadi yang setara tetap urut dokumen.
        usort($candidates, fn (array $a, array $b) => $a['distance'] <=> $b['distance']);

        $out = [];

        foreach ($candidates as $candidate) {
            // Satu label cukup sekali: beberapa pemegang jabatan yang sama
            // memuat bagian yang sama persis, dan tiga chip "Wewenang" untuk
            // jabatan berbeda tidak bisa dibedakan pengguna.
            $key = mb_strtolower($candidate['label']);
            $out[$key] ??= ['label' => $candidate['label'], 'question' => $candidate['question']];

            if (count($out) === self::MAX) {
                break;
            }
        }

        return array_values($out);
    }

    /**
     * Job description: setiap potongan adalah blok SATU jabatan utuh, jadi
     * bagiannya dibaca dari teks potongan itu sendiri — berkas lama memuat
     * ratusan jabatan dalam satu entri. Blok utuh berarti tidak ada bagian
     * yang "sudah tampil" sebagian; yang disisihkan hanya bagian yang
     * ditanyakan.
     *
     * @param  list<array{id:string,title:string,text:string}>  $group
     * @param  list<string>  $asked
     * @return list<array{label:string, question:string, distance:int}>
     */
    protected function fromPositions(array $group, array $asked): array
    {
        $out = [];

        foreach ($group as $passage) {
            $text = (string) $passage['text'];
            $position = DocumentBlocks::positionName($text);
            $sections = $this->sections($text);
            $titles = array_column($sections, 'title');

            foreach ($sections as $section) {
                if ($this->skipped($section['title']) || $this->addressed($section['title'], $asked, $titles)) {
                    continue;
                }

                $subject = $position ?? $this->contextSubject($section['context'], $text) ?? (string) $passage['title'];
                [$label, $phrase] = $this->label($section['title'], $text);

                $out[] = [
                    'label' => $label,
                    'question' => "Apa {$phrase} {$subject}?",
                    'distance' => 0,
                ];
            }
        }

        return $out;
    }

    /**
     * Dokumen biasa: potongannya hanya sebagian entri, jadi bagian dibaca dari
     * isi entri utuh dan diurutkan menurut jaraknya dari potongan. Bagian yang
     * ikut terambil pencarian (jarak 0) justru yang paling berkaitan dengan
     * pertanyaan, jadi tidak disisihkan — yang disisihkan hanya bagian yang
     * ditanyakan. Menyisihkan semua yang terambil pernah menyisakan bagian
     * yang jauh dan tidak berkaitan ("Maksud", "Tujuan").
     *
     * Entri job description yang terambil sebagai potongan biasa (pertanyaan
     * tidak menyebut nama jabatan) tetap ditanyakan dengan nama jabatannya,
     * bukan "… (Nama Pemegang)" dari konteks judulnya.
     *
     * @param  list<array{id:string,title:string,text:string}>  $group
     * @param  list<string>  $asked
     * @return list<array{label:string, question:string, distance:int}>
     */
    protected function fromDocument(ChatbotKnowledge $entry, array $group, array $asked): array
    {
        $content = (string) $entry->content;
        $position = DocumentBlocks::positionName($content);
        $spans = array_values(array_filter(array_map(fn ($p) => $this->locate($content, (string) $p['text']), $group)));
        $sections = $this->sections($content);
        $titles = array_column($sections, 'title');
        $out = [];

        foreach ($sections as $section) {
            if ($this->skipped($section['title']) || $this->addressed($section['title'], $asked, $titles)) {
                continue;
            }

            [$label, $phrase, $title] = $this->label($section['title'], $content);

            if ($position !== null) {
                $question = "Apa {$phrase} {$position}?";
            } else {
                $subject = $this->contextSubject($section['context'], $content) ?? (string) $entry->title;
                $question = "Apa isi bagian {$title} dalam {$subject}?";
            }

            $out[] = [
                'label' => $label,
                'question' => $question,
                'distance' => $this->distance($section, $spans),
            ];
        }

        return $out;
    }

    /**
     * Bagian-bagian sebuah teks dalam urutan dokumen, hanya yang BERISI.
     *
     * Judul induk yang langsung disusul judul anak ("III. KETENTUAN
     * PELAKSANAAN" lalu "III.A. …") tidak punya isi sendiri, dan chip-nya
     * hanya akan menanyakan seluruh bab.
     *
     * @return list<array{title:string, context:string, start:int, end:int}> rentang dalam offset byte
     */
    protected function sections(string $text): array
    {
        $lines = preg_split('/\R/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        $heads = [];

        foreach ($lines as $i => [$raw, $offset]) {
            $m = $this->heading(trim($raw));

            if ($m !== null) {
                $heads[] = ['i' => $i, 'offset' => $offset, 'title' => trim($m['title']), 'context' => trim($m['context'] ?? '')];
            }
        }

        $sections = [];

        foreach ($heads as $n => $head) {
            $next = $heads[$n + 1] ?? null;
            $stop = $next['i'] ?? count($lines);
            $hasBody = false;

            for ($j = $head['i'] + 1; $j < $stop; $j++) {
                $line = trim($lines[$j][0]);

                if ($line !== '' && ! preg_match(self::SEPARATOR, $line)) {
                    $hasBody = true;

                    break;
                }
            }

            if ($hasBody) {
                $sections[] = [
                    'title' => $head['title'],
                    'context' => $head['context'],
                    'start' => $head['offset'],
                    'end' => $next['offset'] ?? strlen($text),
                ];
            }
        }

        return $sections;
    }

    /**
     * Bagian-bagian judul bila baris ini judul bagian, selain itu null.
     *
     * @return array<string, string>|null
     */
    protected function heading(string $line): ?array
    {
        if (! preg_match(self::HEADING, $line, $m) || str_ends_with($line, '.') || ! $this->hasRealWord($m['title'])) {
            return null;
        }

        return $m;
    }

    /**
     * Judul bagian memuat setidaknya satu kata sungguhan: 4 huruf atau lebih
     * dengan sepertiga huruf vokal. Baris bagan organisasi berisi singkatan
     * belaka ("1. DIR BFA — Nama", "2. SEVP — Nama") dan gugur di sini,
     * sedangkan "CUTI HAID" dan "WEWENANG" lolos.
     */
    protected function hasRealWord(string $title): bool
    {
        foreach (preg_split('/[^\p{L}]+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $length = mb_strlen($word);

            if ($length >= 4 && preg_match_all('/[AIUEO]/u', mb_strtoupper($word)) / $length >= 0.3) {
                return true;
            }
        }

        return false;
    }

    protected function skipped(string $title): bool
    {
        return in_array(preg_replace('/\s+/u', ' ', $title), self::SKIP, true);
    }

    /**
     * Bagian yang sudah ditanyakan.
     *
     * Kata judul yang juga dipakai judul bagian lain di teks yang sama
     * ("FASILITAS PINJAMAN" pada tiga bagian surat edaran) tidak membedakan
     * apa pun — yang menentukan kata KHAS-nya ("DARURAT"). Bagian dianggap
     * ditanyakan bila:
     *   - kata pertamanya khas dan ada di kueri ("apa tugas Staff Driver?" →
     *     TUGAS DAN TANGGUNG JAWAB), atau
     *   - sebagian besar katanya (ADDRESSED_SHARE) ada di kueri, termasuk
     *     setidaknya satu kata khasnya bila judulnya punya.
     *
     * @param  list<string>  $asked
     * @param  list<string>  $siblings  judul semua bagian di teks yang sama
     */
    protected function addressed(string $title, array $asked, array $siblings): bool
    {
        $words = $this->retriever->terms($title);

        if ($words === []) {
            return false;
        }

        $shared = [];

        foreach ($siblings as $other) {
            if ($other !== $title) {
                foreach ($this->retriever->terms($other) as $word) {
                    $shared[$word] = true;
                }
            }
        }

        $distinctive = array_values(array_filter($words, fn (string $word) => ! isset($shared[$word])));
        $mentioned = fn (string $word) => $this->mentioned($word, $asked);

        if ($distinctive !== [] && $distinctive[0] === $words[0] && $mentioned($words[0])) {
            return true;
        }

        return count(array_filter($words, $mentioned)) / count($words) >= self::ADDRESSED_SHARE
            && ($distinctive === [] || array_filter($distinctive, $mentioned) !== []);
    }

    /**
     * Kata ini ada di kueri, dengan toleransi imbuhan yang sama seperti penilai
     * potongan ("wewenangnya" ~ "wewenang", "terbit" ~ "penerbitan").
     *
     * @param  list<string>  $asked
     */
    protected function mentioned(string $word, array $asked): bool
    {
        foreach ($asked as $term) {
            if ($term === $word || (mb_strlen($term) >= 5 && mb_strlen($word) >= 5
                && (str_contains($term, $word) || str_contains($word, $term)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Judul berhuruf kapital menjadi label, frasa pertanyaan, dan judul utuh.
     *
     * Singkatan dibiarkan kapital ("KPI", "HCMS"): kata pendek, paling banyak
     * satu vokal (KPI 0,33; HCMS 0; SEVP 0,25 — kata Indonesia sependek itu
     * minimal 0,4: TUGAS, JAWAB, ASPEK, UMUM), dan di dokumennya lebih sering
     * ditulis kapital daripada tidak. Ketiganya perlu — "TUGAS" bisa saja
     * tidak pernah muncul dalam huruf kecil di sebuah job description,
     * sedangkan "HCMS" sesekali muncul huruf kecil di alamat situs. Selebihnya
     * huruf besar di awal kata dan kata tugas huruf kecil ("Tata Cara
     * Pengisian KPI di HCMS").
     *
     * @return array{0: string, 1: string, 2: string} [label chip, frasa huruf kecil, judul utuh]
     */
    protected function label(string $title, string $source): array
    {
        [$cased, $phrase] = $this->recase($title, $source);

        return [$this->shorten($cased), $phrase, $cased];
    }

    /**
     * @return array{0: string, 1: string} [huruf judul, huruf kecil kecuali singkatan]
     */
    protected function recase(string $text, string $source): array
    {
        $forms = $this->wordForms($source);
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? $text;
        $first = true;
        $phraseParts = [];

        $cased = preg_replace_callback('/\p{L}+/u', function (array $m) use ($forms, &$first, &$phraseParts) {
            $word = $m[0];
            $lower = mb_strtolower($word, 'UTF-8');
            $length = mb_strlen($word);
            $minor = ! $first && in_array($lower, self::MINOR_WORDS, true);
            $form = $forms[$lower] ?? ['upper' => 0, 'other' => 0];
            $acronym = ! $minor && $length <= 5 && mb_strtoupper($word, 'UTF-8') === $word
                && preg_match_all('/[aiueo]/u', $lower) / $length < 0.35
                && $form['upper'] > $form['other'];

            $out = match (true) {
                $acronym => $word,
                $minor => $lower,
                default => mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8'),
            };

            $phraseParts[] = $acronym ? $word : $lower;
            $first = false;

            return $out;
        }, $text) ?? $text;

        // Frasa pertanyaan: susunan yang sama, huruf kecil kecuali singkatan.
        $i = 0;
        $phrase = preg_replace_callback('/\p{L}+/u', function () use ($phraseParts, &$i) {
            return $phraseParts[$i++];
        }, $text) ?? mb_strtolower($text);

        return [$cased, $phrase];
    }

    /**
     * Berapa kali setiap kata ditulis kapital semua, dan berapa kali dalam
     * bentuk lain, di sebuah teks.
     *
     * @return array<string, array{upper: int, other: int}>
     */
    protected function wordForms(string $text): array
    {
        $forms = [];

        preg_match_all('/\p{L}+/u', $text, $words);

        foreach ($words[0] as $word) {
            $key = mb_strtolower($word, 'UTF-8');
            $forms[$key] ??= ['upper' => 0, 'other' => 0];
            $forms[$key][mb_strtoupper($word, 'UTF-8') === $word ? 'upper' : 'other']++;
        }

        return $forms;
    }

    protected function shorten(string $label): string
    {
        if (mb_strlen($label) <= self::LABEL_CHARS) {
            return $label;
        }

        $cut = mb_substr($label, 0, self::LABEL_CHARS - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > self::LABEL_CHARS / 2 ? mb_substr($cut, 0, $space) : $cut, ' ,&/-').'…';
    }

    /**
     * Subjek dari konteks judul: "Pedoman Pelaksanaan BDP Easy PT Bumi Daya
     * Plaza" → "Pedoman Pelaksanaan BDP Easy" (nama perusahaan tidak membantu
     * pencarian, hanya memanjangkan pertanyaan). Konteks yang ditulis kapital
     * semua ("PEDOMAN PELAKSANAAN PRESENSI") dirapikan seperti label.
     */
    protected function contextSubject(string $context, string $source): ?string
    {
        $subject = trim(preg_replace('/\s+PT\s+.+$/u', '', $context) ?? $context);

        if ($subject === '') {
            return null;
        }

        return mb_strtoupper($subject, 'UTF-8') === $subject ? $this->recase($subject, $source)[0] : $subject;
    }

    /**
     * Rentang sebuah potongan di dalam isi entrinya (offset byte), dicari dari
     * baris pertama dan terakhirnya yang cukup khas. Potongan disusun ulang
     * per paragraf, jadi teksnya utuh belum tentu ada apa adanya di isi.
     *
     * @return array{0: int, 1: int}|null
     */
    protected function locate(string $content, string $passage): ?array
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/u', $passage) ?: []),
            fn (string $line) => mb_strlen($line) >= 12 && ! preg_match(self::SEPARATOR, $line),
        ));

        if ($lines === []) {
            return null;
        }

        $start = strpos($content, $lines[0]);

        if ($start === false) {
            return null;
        }

        $last = end($lines);
        $end = strpos($content, $last, $start);

        return [$start, $end === false ? $start + strlen($lines[0]) : $end + strlen($last)];
    }

    /**
     * Jarak sebuah bagian dari potongan terdekat; 0 berarti bagian itu sudah
     * (sebagian) tampil di jawaban.
     *
     * @param  array{start:int, end:int}  $section
     * @param  list<array{0:int, 1:int}>  $spans
     */
    protected function distance(array $section, array $spans): int
    {
        if ($spans === []) {
            return PHP_INT_MAX;
        }

        $best = PHP_INT_MAX;

        foreach ($spans as [$start, $end]) {
            if ($section['start'] < $end && $start < $section['end']) {
                return 0;
            }

            $best = min($best, $section['end'] <= $start ? $start - $section['end'] + 1 : $section['start'] - $end + 1);
        }

        return $best;
    }

    /**
     * Potongan job description berasal dari JobdescLocator (id "doc_12_jd01");
     * potongan biasa dari KnowledgeRetriever (id "doc_12_c03").
     *
     * @param  array{id:string}  $passage
     */
    protected function isJobdesc(array $passage): bool
    {
        return (bool) preg_match('/^doc_\d+_jd\d+$/', (string) $passage['id']);
    }

    /**
     * Kelompokkan potongan per entri, dalam urutan kemunculannya. Id entri
     * dibaca dari id potongan ("doc_<id>_…") — format yang dibentuk
     * KnowledgeRetriever::passages() dan JobdescLocator::spans().
     *
     * @param  list<array{id:string}>  $passages
     * @return array<int, list<array{id:string,title:string,text:string}>>
     */
    protected function groupByEntry(array $passages): array
    {
        $groups = [];

        foreach ($passages as $passage) {
            if (preg_match('/^doc_(\d+)_/', (string) $passage['id'], $m)) {
                $groups[(int) $m[1]][] = $passage;
            }
        }

        return $groups;
    }

    /**
     * Entri asal potongan — tetap lewat ready(), seperti setiap jalur lain.
     *
     * @param  list<array{id:string}>  $passages
     * @return Collection<int, ChatbotKnowledge>
     */
    protected function entries(array $passages): Collection
    {
        $ids = array_keys($this->groupByEntry($passages));

        return $ids === []
            ? collect()
            : ChatbotKnowledge::ready()->whereIn('id', $ids)->get(['id', 'title', 'content'])->keyBy('id');
    }
}
