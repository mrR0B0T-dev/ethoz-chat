<?php

namespace App\Services;

use App\Models\ChatbotKnowledge;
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
 * Karena itu jabatan diambil sebagai satu blok utuh. Dua bentuk berkas
 * dikenali (lihat spans()): berkas teks terstruktur yang memisahkan jabatan
 * dengan "=====" dan baris "Nama jabatan: X" — sejak KnowledgeSplitter, satu
 * entri per jabatan — serta berkas lama yang dipotong pada kepala halaman
 * "Nama Jabatan : X". Model menerima dokumen jabatan itu apa adanya, tanpa
 * ada bagian yang hilang dan tanpa kebocoran dari jabatan lain.
 *
 * $allowed yang diterima adalah kandidat dari KnowledgeRetriever::candidates()
 * — entri yang memuat kata-kata pertanyaan — bukan seluruh basis pengetahuan.
 * Jabatan yang namanya disebut tetapi entrinya tidak ikut kandidat dicari
 * lewat judulnya, lihat withTitledPositions().
 */
class JobdescLocator
{
    /** Kepala halaman Job Description format lama — lihat DocumentBlocks. */
    private const HEADER = DocumentBlocks::LEGACY_HEADER;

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

        $spans = $this->spans($this->withTitledPositions($question, $allowed));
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
     * Tambahkan entri jabatan yang NAMANYA disebut di pertanyaan walau tidak
     * termasuk kandidat FULLTEXT.
     *
     * Kandidat dipilih dari kata yang bisa diindeks. Nama seperti "Staff
     * Administrasi BO MM" hampir seluruhnya kata umum ditambah singkatan dua
     * huruf yang tidak diindeks (innodb_ft_min_token_size = 3), sehingga
     * entrinya kalah peringkat dari puluhan "Staff Administrasi" lain dan
     * pertanyaannya jatuh ke pencarian potongan — persis kegagalan yang
     * mau dihindari kelas ini.
     *
     * Judul entri hasil pemecahan memuat namanya, dan judul SEMUA entri
     * ringan untuk dimuat. Jadi nama dicocokkan dari judul dengan aturan
     * yang sama seperti matchNames(), lalu hanya entri yang cocok yang
     * dimuat isinya.
     *
     * @param  Collection<int, ChatbotKnowledge>  $allowed
     * @return Collection<int, ChatbotKnowledge>
     */
    protected function withTitledPositions(string $question, Collection $allowed): Collection
    {
        $asked = $this->tokens($this->normalize($question));
        if ($asked === []) {
            return $allowed;
        }

        $ids = [];

        foreach (ChatbotKnowledge::ready()->get(['id', 'title']) as $row) {
            $name = DocumentBlocks::positionFromTitle((string) $row->title);

            if ($name !== null && $this->nameScore($name, $asked) !== null) {
                $ids[] = $row->id;
            }
        }

        $ids = array_diff($ids, $allowed->pluck('id')->all());
        if ($ids === []) {
            return $allowed;
        }

        return $allowed->concat(ChatbotKnowledge::ready()->whereIn('id', $ids)->orderBy('id')->get());
    }

    /**
     * Pecah setiap entri menjadi blok per jabatan.
     *
     * Entri dipotong dulu pada baris "=====" (DocumentBlocks). Entri hasil
     * pemecahan KnowledgeSplitter hanya punya satu blok; berkas utuh yang
     * belum dipecah punya ratusan — keduanya jalan. Isi tiap blok lalu
     * dibaca menurut formatnya, lihat positionsIn().
     *
     * @param  Collection<int, \App\Models\ChatbotKnowledge>  $allowed
     * @return list<array{id:string,title:string,version:string,name:string,norm:string,text:string}>
     */
    protected function spans(Collection $allowed): array
    {
        $out = [];

        foreach ($allowed as $entry) {
            $version = optional($entry->updated_at)->toDateString() ?? '-';
            $n = 0;

            foreach (DocumentBlocks::split((string) $entry->content) as $block) {
                foreach ($this->positionsIn($block) as $position) {
                    $n++;

                    $out[] = [
                        'id' => sprintf('doc_%d_jd%02d', $entry->id, $n),
                        'title' => (string) $entry->title,
                        'version' => $version,
                    ] + $position;
                }
            }
        }

        return $out;
    }

    /**
     * Jabatan-jabatan di dalam satu blok, beserta teks masing-masing.
     *
     * Format lama: SATU blok memuat banyak jabatan, masing-masing dibuka
     * kepala halaman "Nama Jabatan : X No. Dok …". Kepala itu berulang di
     * SETIAP halaman jabatan yang sama, jadi kepala yang namanya sama dengan
     * sebelumnya dianggap halaman lanjutan, bukan jabatan baru.
     *
     * Format baru: satu blok = satu jabatan, dinamai pada baris
     * "Nama jabatan: X". Blok tanpa baris itu (mis. daftar isi berkas)
     * bukan jabatan dan dilewati.
     *
     * @return list<array{name:string, norm:string, text:string}>
     */
    protected function positionsIn(string $block): array
    {
        if (! preg_match_all(self::HEADER, $block, $m, PREG_OFFSET_CAPTURE)) {
            $name = DocumentBlocks::positionName($block);
            $norm = $name === null ? '' : $this->normalize($name);

            return $norm === '' ? [] : [['name' => $name, 'norm' => $norm, 'text' => $block]];
        }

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

        $out = [];
        foreach ($starts as $i => $start) {
            $end = $starts[$i + 1]['at'] ?? strlen($block);

            $out[] = [
                'name' => $start['name'],
                'norm' => $start['norm'],
                'text' => substr($block, $start['at'], $end - $start['at']),
            ];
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
     * Keterangan dalam kurung — "(HCS)", "(GM)", "(PPh)" — dikecualikan dari
     * syarat itu, lihat nameTokens(). Bila pengguna MENGETIK keterangannya,
     * varian lain dengan nama pokok yang sama disingkirkan: "Staff Tax PPh"
     * hanya membawa varian PPh, sedangkan "Staff Tax" membawa PPh dan PPN.
     *
     * Nama yang seluruh katanya terkandung di nama lain yang juga cocok
     * dibuang: "Secretary" ikut cocok pada "… Human Capital & Corporate
     * Secretary", "Direktur" pada "Direktur Utama" — itu bukan jabatan yang
     * ditanya, hanya ekor dari nama yang lebih panjang.
     *
     * @param  list<array{name:string, norm:string, ...}>  $spans
     * @return list<string>
     */
    protected function matchNames(string $question, array $spans): array
    {
        $asked = $this->tokens($this->normalize($question));
        if ($asked === []) {
            return [];
        }

        $candidates = [];
        $required = [];
        $groups = [];

        foreach ($spans as $span) {
            $norm = $span['norm'];
            if (array_key_exists($norm, $candidates)) {
                continue;
            }

            $score = $this->nameScore($span['name'], $asked);
            if ($score === null) {
                continue;
            }

            [$core] = $this->nameTokens($span['name']);
            $candidates[$norm] = $score;
            $required[$norm] = $core;
            $groups[implode(' ', $core)][$norm] = $score;
        }

        if ($candidates === []) {
            return [];
        }

        // Varian dengan nama pokok sama: yang keterangannya diketik menang.
        foreach ($groups as $variants) {
            $best = max($variants);
            foreach ($variants as $norm => $score) {
                if ($score < $best) {
                    unset($candidates[$norm]);
                }
            }
        }

        // Nama yang hanya ekor dari nama lain yang lebih panjang.
        foreach (array_keys($candidates) as $norm) {
            foreach (array_keys($candidates) as $other) {
                if ($other !== $norm
                    && count($required[$other]) > count($required[$norm])
                    && array_diff($required[$norm], $required[$other]) === []) {
                    unset($candidates[$norm]);

                    break;
                }
            }
        }

        arsort($candidates);

        $max = max(1, (int) config('chatbot.jobdesc.max_positions'));

        return array_slice(array_keys($candidates), 0, $max);
    }

    /**
     * Seberapa cocok sebuah nama jabatan dengan kata-kata pertanyaan, atau
     * null bila tidak disebut.
     *
     * Skor = jumlah kata pokok + jumlah keterangan yang ikut diketik, supaya
     * nama yang lebih panjang dan varian yang lebih spesifik menang.
     *
     * @param  list<string>  $asked
     */
    protected function nameScore(string $name, array $asked): ?int
    {
        [$required, $optional] = $this->nameTokens($name);

        if ($required === []) {
            return null;
        }

        if (count($required) === 1 && mb_strlen($required[0]) < self::MIN_SINGLE_TOKEN) {
            return null;
        }

        if (array_diff($required, $asked) !== []) {
            return null;
        }

        return count($required) + count(array_intersect($optional, $asked));
    }

    /**
     * Kata-kata sebuah nama jabatan: yang WAJIB ada di pertanyaan, dan yang
     * boleh tidak ada.
     *
     * Bagian dalam kurung adalah keterangan — singkatan unit ("(HCS)"),
     * gedung ("(GM)"/"(MM)"), atau pembeda ("(PPh)") — yang hampir tidak
     * pernah diketik pegawai. "Group Head Human Capital & Corporate Secretary
     * (HCS)" harus tetap ketemu tanpa "HCS".
     *
     * @return array{0: list<string>, 1: list<string>}  [wajib, opsional]
     */
    protected function nameTokens(string $name): array
    {
        $optional = [];

        $core = preg_replace_callback('/\(([^)]*)\)/u', function (array $m) use (&$optional) {
            $optional = array_merge($optional, $this->tokens($this->normalize($m[1])));

            return ' ';
        }, $name) ?? $name;

        $required = $this->tokens($this->normalize($core));

        // Kata yang sudah ada di nama pokok tidak dihitung dua kali:
        // "Staff Engineering (Staff Project)" tidak boleh unggul atas
        // "Staff Engineering (GM)" hanya karena "staff" terulang.
        return [$required, array_values(array_diff(array_unique($optional), $required))];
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
