# Backend Laravel — Ethoz Chat

Panduan implementasi backend agar chatbot bisa dipakai pegawai **cukup dengan login Ethoz**, tanpa akun AI apa pun. API key rahasia perusahaan tersimpan di server dan tidak pernah dikirim ke aplikasi pegawai.

## Alur permintaan

```
Pegawai (login Ethoz)
      │  POST /chatbot/send  (kirim cookie/token sesi, TANPA API key)
      ▼
Laravel  ── cek sesi login (auth) ──► tolak jika belum login
      │  ── ChatbotService: susun system prompt dari DB
      │       (identitas + gaya + batasan + pengetahuan sesuai PERAN user)
      │  ── tempel ANTHROPIC_API_KEY (dari .env, di server)
      ▼
Claude API  ──► jawaban ──► Laravel ──► ditampilkan di Ethoz
```

Admin mengelola isi lewat halaman admin → tersimpan di database → otomatis dipakai saat menyusun system prompt. Tidak perlu ubah kode untuk mengganti kebijakan/gaya bahasa.

---

## 1. Kunci API & konfigurasi

`.env`
```env
ANTHROPIC_API_KEY=sk-ant-xxxxxxxx
ANTHROPIC_MODEL=claude-sonnet-5
ANTHROPIC_REWRITE_MODEL=claude-haiku-5-5
```

`config/services.php`
```php
'anthropic' => [
    'key'   => env('ANTHROPIC_API_KEY'),
    'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5'),
    'rewrite_model' => env('ANTHROPIC_REWRITE_MODEL', 'claude-haiku-5-5'),
],
```
> Untuk menekan biaya, `claude-haiku-4-5-20251001` jauh lebih murah dan tetap memadai untuk Q&A helpdesk.

> `ANTHROPIC_REWRITE_MODEL` hanya dipakai untuk menulis ulang pertanyaan lanjutan ("ya boleh", "kalau wewenangnya?") menjadi kueri pencarian dokumen — bukan untuk menjawab. Pertanyaan yang berdiri sendiri tidak memanggilnya sama sekali. Pengaturannya di `config/chatbot.php` bagian `followup`; lihat `App\Services\FollowUpResolver`.

---

## 2. Migrasi database

`php artisan make:migration create_chatbot_tables`

```php
public function up(): void
{
    // Pengaturan bot — satu baris konfigurasi
    Schema::create('chatbot_settings', function (Blueprint $t) {
        $t->id();
        $t->string('bot_name')->default('Ethoz Chat');
        $t->string('company')->default('PT BDP');
        $t->text('role')->nullable();
        $t->string('tone')->default('ramah');        // formal | ramah | santai
        $t->string('address')->default('Anda');       // Anda | Kamu
        $t->boolean('emoji')->default(false);
        $t->boolean('allow_bullets')->default(true);
        $t->text('extra')->nullable();
        $t->boolean('no_hallucination')->default(true);
        $t->boolean('protect_sensitive')->default(true);
        $t->string('max_length')->default('sedang');  // singkat | sedang | detail
        $t->string('language')->default('id');        // id | en | follow
        $t->text('blocked_topics')->nullable();
        $t->timestamps();
    });

    // Basis pengetahuan
    Schema::create('chatbot_knowledge', function (Blueprint $t) {
        $t->id();
        $t->string('title');
        $t->text('content');
        // Kolom `scope` (akses per peran) pernah ada di sini dan dihapus lewat
        // migrasi drop_scope_from_chatbot_knowledge: seluruh basis pengetahuan
        // berlaku untuk semua pegawai.
        $t->boolean('is_active')->default(true);
        $t->timestamps();
    });
}
```

---

## 3. Model

`app/Models/ChatbotSetting.php`
```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatbotSetting extends Model
{
    protected $guarded = [];
    protected $casts = [
        'emoji' => 'boolean',
        'allow_bullets' => 'boolean',
        'no_hallucination' => 'boolean',
        'protect_sensitive' => 'boolean',
    ];

    public static function current(): self
    {
        return static::firstOrCreate([]); // selalu ada 1 baris
    }
}
```

`app/Models/ChatbotKnowledge.php`
```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatbotKnowledge extends Model
{
    protected $table = 'chatbot_knowledge';
    protected $guarded = [];
    protected $casts = ['is_active' => 'boolean'];
}
```

---

## 4. Service — penyusun system prompt

Inilah versi PHP dari logika yang ada di prototipe (identitas + gaya + batasan + filter pengetahuan berdasarkan peran).

`app/Services/ChatbotService.php`
```php
namespace App\Services;

use App\Models\ChatbotSetting;
use App\Models\ChatbotKnowledge;

class ChatbotService
{
    public function buildSystemPrompt(): string
    {
        $cfg = ChatbotSetting::current();

        // Tidak ada penyaringan per peran: seluruh entri aktif berlaku untuk
        // semua pegawai. Peran user (kolom `role`) hanya dipakai untuk
        // membuka konsol admin, bukan untuk membatasi isi jawaban.
        $allowed = ChatbotKnowledge::where('is_active', true)->get();

        $kb = $allowed->count()
            ? $allowed->map(fn ($k) => "[{$k->title}]\n{$k->content}")->implode("\n\n")
            : '(Belum ada informasi yang tersedia.)';

        $lengthMap = [
            'singkat' => 'Jawab sangat ringkas, 1–3 kalimat.',
            'sedang'  => 'Jawab ringkas dan secukupnya.',
            'detail'  => 'Boleh menjawab lebih lengkap bila diperlukan.',
        ];
        $langMap = [
            'id'     => 'Selalu jawab dalam Bahasa Indonesia.',
            'en'     => 'Always answer in English.',
            'follow' => 'Jawab mengikuti bahasa yang dipakai pengguna.',
        ];
        $toneMap = [
            'formal' => 'Gunakan nada formal dan resmi.',
            'ramah'  => 'Gunakan nada ramah namun profesional.',
            'santai' => 'Gunakan nada santai dan akrab.',
        ];

        $L = [];
        $L[] = "Kamu adalah \"{$cfg->bot_name}\", asisten AI di dalam aplikasi {$cfg->company}.";
        if (trim($cfg->role)) $L[] = trim($cfg->role);
        $L[] = "Pengguna yang sedang bertanya berperan sebagai: {$roleLabel}.";
        $L[] = "";
        $L[] = "GAYA & PERILAKU:";
        $L[] = "- {$toneMap[$cfg->tone]}";
        $L[] = "- Sapa pengguna dengan \"{$cfg->address}\".";
        $L[] = "- {$langMap[$cfg->language]}";
        $L[] = "- {$lengthMap[$cfg->max_length]}";
        $L[] = "- " . ($cfg->emoji ? "Boleh memakai emoji secukupnya." : "Jangan memakai emoji.");
        $L[] = "- " . ($cfg->allow_bullets ? "Boleh memakai daftar berpoin dengan tanda \"-\"." : "Jawab dalam paragraf, hindari daftar berpoin.");
        $L[] = "- Jawab dalam teks biasa tanpa format markdown.";
        if (trim($cfg->extra)) $L[] = "- " . trim($cfg->extra);
        $L[] = "";
        $L[] = "BATASAN:";
        if ($cfg->no_hallucination)
            $L[] = "- Jangan mengarang informasi yang tidak ada di BASIS PENGETAHUAN. Jika tidak tahu, arahkan ke HC/atasan.";
        if ($cfg->protect_sensitive)
            $L[] = "- Jangan menampilkan data pribadi sensitif (gaji spesifik, NIK, data medis). Arahkan ke kanal resmi HC.";
        $L[] = "- Hanya jawab berdasarkan informasi yang tersedia untuk peran pengguna ini.";
        $blocked = collect(preg_split('/[\n,]+/', $cfg->blocked_topics ?? ''))
            ->map(fn ($s) => trim($s))->filter()->values();
        if ($blocked->count())
            $L[] = "- Tolak dengan sopan bila ditanya soal: " . $blocked->implode(', ') . ".";
        $L[] = "";
        $L[] = "BASIS PENGETAHUAN (hanya yang boleh diakses peran ini):";
        $L[] = $kb;

        return implode("\n", $L);
    }
}
```

---

## 5. Controller sisi pegawai (proxy aman)

`app/Http/Controllers/ChatbotController.php`
```php
namespace App\Http\Controllers;

use App\Services\ChatbotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ChatbotController extends Controller
{
    public function send(Request $request, ChatbotService $service)
    {
        $data = $request->validate([
            'messages'             => 'required|array|min:1|max:40',
            'messages.*.role'      => 'required|in:user,assistant',
            'messages.*.content'   => 'required|string|max:4000',
        ]);

        // Pastikan riwayat diawali giliran user
        $messages = collect($data['messages'])
            ->skipUntil(fn ($m) => $m['role'] === 'user')
            ->values()->all();

        $response = Http::withHeaders([
            'x-api-key'         => config('services.anthropic.key'),
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ])->timeout(60)->post('https://api.anthropic.com/v1/messages', [
            'model'      => config('services.anthropic.model'),
            'max_tokens' => 1000,
            'system'     => $service->buildSystemPrompt($request->user()),
            'messages'   => $messages,
        ]);

        if ($response->failed()) {
            return response()->json(['reply' => 'Maaf, asisten sedang sibuk. Coba lagi sebentar.'], 200);
        }

        $reply = collect($response->json('content'))
            ->where('type', 'text')->pluck('text')->implode("\n");

        return response()->json(['reply' => trim($reply) ?: 'Maaf, saya belum bisa memproses itu.']);
    }
}
```

---

## 6. Controller sisi admin

`app/Http/Controllers/Admin/ChatbotKnowledgeController.php`
```php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatbotKnowledge;
use Illuminate\Http\Request;

class ChatbotKnowledgeController extends Controller
{
    public function index()
    {
        return ChatbotKnowledge::latest()->get();
    }

    public function store(Request $r)
    {
        return ChatbotKnowledge::create($this->rules($r));
    }

    public function update(Request $r, ChatbotKnowledge $knowledge)
    {
        $knowledge->update($this->rules($r));
        return $knowledge;
    }

    public function destroy(ChatbotKnowledge $knowledge)
    {
        $knowledge->delete();
        return response()->noContent();
    }

    protected function rules(Request $r): array
    {
        return $r->validate([
            'title'     => 'required|string|max:120',
            'content'   => 'required|string|max:5000',
            'is_active' => 'boolean',
        ]);
    }
}
```

`app/Http/Controllers/Admin/ChatbotSettingController.php`
```php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatbotSetting;
use Illuminate\Http\Request;

class ChatbotSettingController extends Controller
{
    public function show()
    {
        return ChatbotSetting::current();
    }

    public function update(Request $r)
    {
        $data = $r->validate([
            'bot_name'          => 'required|string|max:80',
            'company'           => 'required|string|max:120',
            'role'              => 'nullable|string|max:500',
            'tone'              => 'required|in:formal,ramah,santai',
            'address'           => 'required|in:Anda,Kamu',
            'emoji'             => 'boolean',
            'allow_bullets'     => 'boolean',
            'extra'             => 'nullable|string|max:500',
            'no_hallucination'  => 'boolean',
            'protect_sensitive' => 'boolean',
            'max_length'        => 'required|in:singkat,sedang,detail',
            'language'          => 'required|in:id,en,follow',
            'blocked_topics'    => 'nullable|string|max:1000',
        ]);

        $setting = ChatbotSetting::current();
        $setting->update($data);
        return $setting;
    }
}
```

---

## 7. Routes

`routes/web.php` (atau `api.php` untuk mobile dengan Sanctum)
```php
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\Admin\ChatbotKnowledgeController;
use App\Http\Controllers\Admin\ChatbotSettingController;

// Sisi pegawai — cukup login Ethoz. throttle mencegah penyalahgunaan.
Route::middleware(['auth', 'throttle:30,1'])->group(function () {
    Route::post('/chatbot/send', [ChatbotController::class, 'send']);
});

// Sisi admin — login + izin kelola chatbot.
Route::middleware(['auth', 'can:manage-chatbot'])->prefix('admin/chatbot')->group(function () {
    Route::get('settings',  [ChatbotSettingController::class, 'show']);
    Route::put('settings',  [ChatbotSettingController::class, 'update']);
    Route::apiResource('knowledge', ChatbotKnowledgeController::class)
        ->only(['index', 'store', 'update', 'destroy']);
});
```

Gate `manage-chatbot` di `app/Providers/AppServiceProvider.php` (boot):
```php
use Illuminate\Support\Facades\Gate;

Gate::define('manage-chatbot', fn ($user) => in_array($user->role, ['hr', 'admin']));
```

---

## 8. Cara Ethoz memanggilnya (sisi klien)

Aplikasi Ethoz **tidak pernah** menyentuh API key. Cukup kirim ke backend sendiri dengan sesi login yang sudah ada:

```js
const res = await fetch('/chatbot/send', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  credentials: 'include', // ikutkan cookie sesi Ethoz (atau Bearer token utk mobile)
  body: JSON.stringify({ messages }),
});
const { reply } = await res.json();
```

Untuk aplikasi mobile, gunakan **Laravel Sanctum**: token yang sama untuk login Ethoz dipakai sebagai `Authorization: Bearer <token>`, dan route dipindah ke `auth:sanctum`.

### 8a. Jawaban mengalir (SSE)

`POST /api/chatbot/stream` — badan permintaan sama dengan `/chatbot/send`, middleware sama (`auth:sanctum`, `throttle:30,1`). `/chatbot/send` tetap ada dan bentuk JSON-nya tidak berubah, untuk klien yang tidak bisa mengalirkan.

| Peristiwa | Data | Kapan |
|---|---|---|
| `meta` | `{conversation_id, message_id, sources}` | paling awal |
| `delta` | `{text}` | berulang, hanya teks jawaban |
| `sources` | `{sources: [judul …]}` | setelah teks selesai |
| `suggestions` | `{suggestions: [{label, question} …]}` | setelah teks selesai |
| `error` | `{message, reply}` | bila gagal; menggantikan `sources`/`suggestions` |
| `done` | `{message_id, latency_ms}` | selalu terakhir |

- `meta`, `error.reply`, dan isi `done` dipertahankan untuk aplikasi versi lama yang sudah terpasang.
- `question` pada chip selalu pertanyaan utuh ("Apa wewenang Staff Driver?") — kirim apa adanya sebagai pesan pengguna.
- Komentar SSE (`: keepalive`) dikirim saat model lama berpikir; abaikan.
- Aliran tanpa `done` berarti koneksi putus di tengah jalan.

**Memeriksa aliran tidak tertahan buffer** (lokal atau Railway) — setiap baris harus tiba bertahap, bukan sekaligus di akhir:

```bash
curl -sN -X POST https://<host>/api/chatbot/stream \
  -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"messages":[{"role":"user","content":"Apa wewenang Staff Driver?"}]}' \
| while IFS= read -r l; do printf '%s %s\n' "$(date +%T.%N | cut -c1-12)" "$l"; done
```

**Memeriksa bentuk jawaban** dengan model sungguhan (memakai kredit API): tanyakan "kapan e-slip terbit?" (harus 1–3 kalimat, tanpa judul bagian, tanpa basa-basi penutup) dan "apa job description Staff Driver?" (judul bagian tebal, Ringkasan Pekerjaan lebih dulu, bagian yang tidak ada disebut sekali di satu kalimat penutup).

---

## Catatan keamanan & biaya

- **API key hanya di server** (`.env`). Jangan pernah menaruhnya di kode frontend atau aplikasi mobile.
- **`throttle:30,1`** membatasi 30 permintaan/menit per pegawai — cegah spam & lonjakan tagihan.
- **Filter peran** di `ChatbotService` memastikan pegawai biasa tidak bisa memancing info khusus HC/Manager, karena info itu tidak ikut dikirim ke AI.
- **Biaya per token** — untuk menghemat, pakai model Haiku dan batasi `max_tokens`. Simpan log pemakaian bila perlu memantau biaya.
- **Data real-time** (mis. sisa cuti pribadi) sebaiknya diarahkan lewat pemanggilan API internal Ethoz, bukan ditaruh di prompt — bisa ditambahkan sebagai langkah berikutnya (tool/function calling).

---

## 9. Inject informasi lewat unggah dokumen

Alih-alih mengetik manual, admin mengunggah file (kebijakan, jobdesc, struktur organisasi). Backend mengekstrak teksnya lalu menyimpannya sebagai entri basis pengetahuan — jadi bot langsung bisa memakainya.

### 9a. Kolom tambahan

`php artisan make:migration add_source_to_chatbot_knowledge`
```php
public function up(): void
{
    Schema::table('chatbot_knowledge', function (Blueprint $t) {
        $t->string('source')->default('manual');   // manual | document
        $t->string('file_name')->nullable();
        $t->integer('char_count')->default(0);
    });
}
```

### 9b. Dependensi ekstraksi

```bash
composer require smalot/pdfparser              # PDF ber-teks
composer require phpoffice/phpword             # DOCX
composer require thiagoalessio/tesseract_ocr   # OCR (pembungkus biner Tesseract)
```

> `thiagoalessio/tesseract_ocr` **hanya pembungkus PHP**. Biner `tesseract`
> beserta data bahasanya tetap harus dipasang di host — lihat di bawah.

#### Kemampuan ekstraksi saat ini

| Isi dokumen | Status | Catatan |
|---|---|---|
| Paragraf & daftar berpoin | ✅ | Satu paragraf tetap satu baris walau banyak gaya huruf |
| **Tabel Word** | ✅ | Ditulis sebagai `\| sel \| sel \|` agar hubungan antar kolom terbaca |
| Kotak pembingkai (tabel 1 sel) | ✅ | Ditulis sebagai baris biasa — kotak Word bukan kolom |
| **Rumus Equation Word (OMML)** | ✅ | Pecahan bertingkat → satu baris berkurung, mis. `(Tunjangan Transport / (22 - 2))` |
| Rumus pada PDF / hasil pindai | ⚠️ | Garis pecahannya gambar, jadi pembilang & penyebut terpisah — admin diperingatkan, **tidak** ditebak |
| Kop & kaki halaman | ✅ | Kerap memuat nomor memo dan unit kerja |
| Karakter khusus (`&`, `<`) | ✅ | Entitas XML dikembalikan ke bentuk aslinya |
| PDF ber-teks | ✅ | Diberi penanda `[Halaman n]` — **tidak** di-OCR |
| **PDF hasil pindai** | ✅ | Halaman dirasterkan lalu di-OCR satu per satu |
| **Gambar (JPG/PNG/TIFF/BMP/WEBP)** | ✅ | Langsung di-OCR |
| Gambar di dalam DOCX | ✅ | Bagan/tabel hasil tempel ikut di-OCR |
| DOCX dengan XML tidak sah | ✅ | Ada jalur cadangan pembacaan XML mentah |
| Berkas non-UTF-8 | ✅ | Dideteksi lalu dikonversi |

#### Rumus Equation Word (`App\Services\FormulaReader`)

Rumus potongan gaji di dokumen HC ditulis memakai Equation Word (OMML), bukan
teks biasa — pembilang di atas garis, penyebut di bawah, seluruhnya dikurung
`{ [ ... ] }`. Sebelum ada `FormulaReader`, rumusnya **tidak pernah** sampai ke
bot, lewat dua jalan yang sama-sama diam:

| Bentuk di dalam DOCX | Yang terjadi dulu |
|---|---|
| `<m:oMath>` anak langsung `<w:p>` | `IOFactory::load()` melempar → **seluruh dokumen** batal terbaca, bukan rumusnya saja |
| `<m:oMath>` di dalam `<m:oMathPara>` (rumus terpampang) | Luput dari pemeriksaan PhpWord → hilang tanpa pesan; dokumen tampak berhasil |
| Jalur cadangan XML mentah | Hanya memungut `<w:t>`; naskah rumus ada di `<m:t>` |

Sekarang setiap `<m:oMath>` diterjemahkan lebih dulu menjadi teks dan ditulis
balik ke dalam XML sebagai `<w:t>` biasa, sebelum dokumen dibaca. Kedua jalur
pembacaan lalu melihat rumus sebagai teks di posisi semula — di dalam sel yang
benar, di bawah butir daftar yang benar.

```
{ [ Tunjangan Transport ÷ (22-2) ] × (n-2) } × 50%   (bentuk di Word)
    ↓
{[(Tunjangan Transport / (22 - 2)) x (n – 2)]} x 50%
```

**Pecahan selalu dikurung, dan itu disengaja.** Garis pecahan menyatakan batas
operand secara visual, dan batas itu hilang begitu ditulis satu baris: tanpa
kurung, `Gaji x 25% / 22 - 2` membaca penyebutnya sebagai `25%/22` saja. Angka
potongan gaji yang keliru karena salah baca batas operand adalah kesalahan
paling mahal di sini, jadi kurungnya sedikit berlebih.

Konstruksi yang belum punya padanan satu baris (`m:borderBox`, `m:acc`, …)
**diteruskan ke isinya**, bukan dibuang — rumusnya kehilangan hiasan, tidak
kehilangan naskah.

Jumlah rumus yang terbaca dilaporkan ke konsol lewat `status_message`.

**PDF dan hasil pindai berbeda.** Di sana garis pecahan adalah *gambar*, bukan
karakter, jadi pembilang dan penyebut sampai ke ekstraktor sebagai dua baris
yang berdiri sendiri. Menebak hubungannya memang mungkin dan sengaja **tidak**
dilakukan: tebakan yang meleset menghasilkan rumus yang tampak sah, dan pegawai
memakainya untuk memperkirakan gajinya. Yang dilakukan `warnAboutFlattenedFractions()`
adalah menandainya — admin diberi tahu bagian mana yang perlu diperiksa dan
diminta mengunggah versi `.docx`-nya.

#### Memasang OCR (teks di dalam gambar & PDF hasil pindai)

Basis pengetahuan berbahasa Indonesia, jadi OCR dijalankan dengan `ind+eng` —
data bahasa **`ind` dan `eng` dua-duanya wajib ada**. Tanpa data `ind`, angka
dan huruf masih terbaca tetapi kata berimbuhan banyak yang meleset.

**Linux (produksi):**

```bash
sudo apt-get update
sudo apt-get install -y tesseract-ocr tesseract-ocr-ind tesseract-ocr-eng \
                        poppler-utils            # pdftoppm: PDF → gambar
sudo apt-get install -y php-imagick ghostscript  # opsional: pra-pemrosesan + cadangan rasterisasi

tesseract --list-langs                           # harus memuat: eng, ind
```

**Windows / Laragon (lokal):**

```powershell
winget install -e --id UB-Mannheim.TesseractOCR
# Pada penginstal UB-Mannheim, buka "Additional language data" lalu centang
# Indonesian. Bila terlanjur dilewati, unduh ind.traineddata dari
# https://github.com/tesseract-ocr/tessdata dan salin ke:
#   C:\Program Files\Tesseract-OCR\tessdata\

winget install -e --id oschwartz10612.Poppler    # pdftoppm, untuk PDF pindai

# Imagick (opsional, untuk pra-pemrosesan gambar): unduh DLL yang cocok dengan
# PHP Laragon (versi + TS/NTS + x64), taruh php_imagick.dll di ext\, lalu
# tambahkan extension=imagick pada php.ini.
```

Bila binernya tidak berada di PATH, tunjuk langsung lewat `.env`:

```env
OCR_ENABLED=true
TESSERACT_PATH="C:\Program Files\Tesseract-OCR\tesseract.exe"
PDFTOPPM_PATH="C:\poppler\Library\bin\pdftoppm.exe"
OCR_LANG=ind+eng
OCR_MAX_PAGES=40          # batas halaman PDF yang di-OCR
OCR_DPI=300               # resolusi rasterisasi
OCR_MIN_CHARS_PER_PAGE=80 # ambang "PDF ini hasil pindai"
OCR_PREPROCESS=true       # abu-abu + kontras + pelurusan sebelum OCR (butuh Imagick)
```

Tanpa Tesseract, dokumen ber-teks tetap terbaca seperti biasa; hanya berkas
hasil pindai yang ditandai **gagal** beserta petunjuk pemasangannya — bukan
gagal diam-diam. Seluruh setelan lain ada di `config/chatbot.php`.

> **Penting:** perbaikan ekstraksi hanya berlaku saat dokumen **diunggah**.
> Entri yang sudah tersimpan memuat hasil ekstraksi lama — berkas aslinya tidak
> disimpan, jadi tidak bisa diproses ulang. Unggah ulang dokumen lama agar
> tabelnya ikut terbaca.

### 9c. Helper ekstraksi teks

`app/Services/DocumentTextExtractor.php`
```php
namespace App\Services;

use Smalot\PdfParser\Parser as PdfParser;
use PhpOffice\PhpWord\IOFactory;

class DocumentTextExtractor
{
    public function extract(string $path, string $ext): string
    {
        return match (strtolower($ext)) {
            'pdf'        => $this->pdf($path),
            'docx'       => $this->docx($path),
            'txt', 'md'  => (string) file_get_contents($path),
            default      => '',
        };
    }

    protected function pdf(string $path): string
    {
        return trim((new PdfParser())->parseFile($path)->getText());
    }

    protected function docx(string $path): string
    {
        $doc = IOFactory::load($path);
        $out = [];
        foreach ($doc->getSections() as $section) {
            $this->walk($section->getElements(), $out);
        }
        return trim(implode("\n", $out));
    }

    protected function walk($elements, array &$out): void
    {
        foreach ($elements as $el) {
            if (method_exists($el, 'getText')) {
                $t = $el->getText();
                if (is_string($t) && $t !== '') $out[] = $t;
            }
            if (method_exists($el, 'getElements')) {
                $this->walk($el->getElements(), $out);
            }
        }
    }
}
```
> Untuk PDF hasil scan (gambar), teks tidak akan terbaca — perlu langkah OCR (mis. Tesseract) sebelum ekstraksi.

### 9d. Controller unggah (sisi admin)

`app/Http/Controllers/Admin/ChatbotDocumentController.php`
```php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatbotKnowledge;
use App\Services\DocumentTextExtractor;
use Illuminate\Http\Request;

class ChatbotDocumentController extends Controller
{
    public function store(Request $r, DocumentTextExtractor $extractor)
    {
        $r->validate([
            'file'  => 'required|file|mimes:pdf,docx,txt,md|max:10240', // maks 10 MB
            'title' => 'nullable|string|max:120',
        ]);

        $file = $r->file('file');
        $text = $extractor->extract($file->getRealPath(), $file->getClientOriginalExtension());

        if (trim($text) === '') {
            return response()->json([
                'message' => 'Teks tidak terbaca dari dokumen (mungkin PDF hasil scan). Coba OCR atau input manual.',
            ], 422);
        }

        return ChatbotKnowledge::create([
            'title'      => $r->title ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'content'    => $text,
            'source'     => 'document',
            'file_name'  => $file->getClientOriginalName(),
            'char_count' => mb_strlen($text),
            'is_active'  => true,
        ]);
    }
}
```

### 9e. Route

Tambahkan di grup admin (`auth` + `can:manage-chatbot`):
```php
Route::post('documents', [ChatbotDocumentController::class, 'store']);
```

### 9f. Cara admin mengunggah dari halaman admin

```js
const form = new FormData();
form.append('file', selectedFile);

await fetch('/admin/chatbot/documents', {
  method: 'POST',
  credentials: 'include',           // sesi login admin — tanpa API key
  headers: { 'X-CSRF-TOKEN': csrfToken },
  body: form,
});
```

Setelah tersimpan, entri dokumen ikut terbaca oleh `ChatbotService::buildSystemPrompt()` yang sudah ada (karena mengambil dari tabel `chatbot_knowledge`) — tanpa perubahan lain.

### 9g. Ekstraksi berjalan di antrean (OCR)

OCR itu mahal: satu PDF pindai 40 halaman berarti 40 kali rasterisasi + 40 kali
Tesseract — hitungan menit. Karena itu unggahan **tidak** lagi diekstrak di
dalam permintaan HTTP.

```
POST /admin/chatbot/documents
   │
   ├─ berkas disimpan sementara (storage/app/private/chatbot-documents)
   ├─ entri dibuat: status = queued          ──► 202 Accepted (langsung balik)
   │
   └─ ExtractDocumentText (queue)
         status = processing
         ├─ pdf   → smalot/pdfparser
         │           └─ teks < OCR_MIN_CHARS_PER_PAGE per halaman?
         │              └─ pdftoppm/Imagick → gambar → Tesseract per halaman
         ├─ docx  → rumus OMML → teks, lalu PhpWord (+ OCR gambar di dalamnya)
         ├─ gambar→ Tesseract langsung
         └─ txt/md/csv → apa adanya
         │
         ├─ ada teks   → status = done,   isi masuk basis pengetahuan
         └─ tidak ada  → status = failed, alasannya tersimpan di status_message
                          berkas sementara dihapus di kedua kasus
```

Kolom baru pada `chatbot_knowledge` (migrasi
`add_processing_status_to_chatbot_knowledge`): `status` (`queued` `processing`
`done` `failed`, bawaan `done` agar entri lama & manual tetap terhitung siap),
`status_message`, dan `processed_at`.

Hanya entri `done` yang boleh ikut ke prompt — lihat `ChatbotKnowledge::ready()`
yang dipakai `ChatbotService`. Entri yang masih diproses belum punya isi, dan
entri gagal hanya memuat alasan kegagalan; keduanya tidak boleh sampai ke model.

**Pekerja antrean menyala sendiri.** Tidak ada langkah manual: begitu ada
dokumen diunggah, aplikasi menjalankan `queue:work --stop-when-empty` sebagai
proses terpisah, dan proses itu berhenti sendiri ketika antrean habis.

```
unggah  ──►  entri "queued" + job di antrean
             └─ QueueRunner::ensure()  ──►  spawn queue:work --stop-when-empty
                                            └─ selesai  ──►  proses keluar
```

Dua titik pemanggilan, supaya tidak ada pekerjaan yang tertinggal:

1. setelah unggahan mengantrekan pekerjaan;
2. setiap kali konsol menanyakan status — jaring pengaman bila pekerja
   sebelumnya sudah berhenti tepat sebelum unggahan berikutnya masuk.

Beberapa unggahan sekaligus hanya memicu **satu** proses
(`CHATBOT_AUTO_WORKER_WINDOW`, bawaan 15 detik), karena satu pekerja menguras
seluruh antrean.

> Prosesnya sengaja tidak memakai Symfony `Process`: destruktornya
> menghentikan proses anak begitu objeknya dibuang, sehingga pekerja ikut mati
> saat permintaan HTTP selesai. Yang dipakai `start /B` (Windows) dan
> `… &` (Unix) agar benar-benar terlepas.

**Di produksi dengan supervisor/systemd**, matikan agar tidak ada dua pihak
yang menyalakan proses:

```env
CHATBOT_AUTO_WORKER=false
```

lalu jalankan pekerja seperti biasa:

```bash
php artisan queue:work            # dijaga supervisor/systemd
composer dev                      # lokal: server + queue + log + vite sekaligus
```

Bila pekerja otomatis gagal dijalankan (mis. `exec`/`popen` dimatikan hosting),
kegagalannya dicatat di log dan dokumen tetap terlihat "Antre" di konsol
lengkap dengan peringatannya — bukan gagal diam-diam.

Konsol admin (`chatbot.blade.php`) memantau lewat
`GET /admin/chatbot/documents/status` selagi masih ada entri `queued`/
`processing`, lalu menyegarkan daftarnya begitu status berubah. Entri gagal
tetap bisa diselamatkan: admin menempel teksnya secara manual, dan entri itu
otomatis kembali berstatus `done`.

Setelan antreannya di `config/chatbot.php` → `extraction`
(`CHATBOT_EXTRACT_QUEUE`, `CHATBOT_EXTRACT_TRIES`, `CHATBOT_EXTRACT_TIMEOUT`)
dan `uploads` (`CHATBOT_UPLOAD_DISK`, `CHATBOT_UPLOAD_DIR`).

#### Peringatan "antrean tidak berjalan"

Konsol kini tidak lagi memutar spinner tanpa batas. Endpoint status ikut
mengembalikan kesehatan antrean, dan kartu Basis Pengetahuan memunculkan
peringatan bila:

- ada pekerjaan menunggu, tidak ada yang mengambilnya, dan yang tertua sudah
  lewat `CHATBOT_EXTRACT_STALLED_AFTER` (bawaan 60 detik); **atau**
- ada pekerjaan yang "dipegang" lebih lama daripada `CHATBOT_EXTRACT_TIMEOUT` —
  tanda pekerjanya mati di tengah jalan.

#### `retry_after` harus lebih besar daripada timeout

`queue.connections.database.retry_after` diturunkan dari
`CHATBOT_EXTRACT_TIMEOUT + 60`. Jangan menyetelnya lebih kecil daripada timeout:
antrean akan menganggap pekerjaan yang **masih berjalan** sudah macet lalu
melepasnya untuk dikerjakan ulang, sehingga satu PDF pindai di-OCR dua kali
sekaligus.

Konsekuensinya, pekerja yang mati mendadak membuat pekerjaannya terkunci sampai
`retry_after` lewat. Untuk melepasnya segera:

```bash
php artisan tinker --execute="DB::table('jobs')->whereNotNull('reserved_at')->update(['reserved_at' => null]);"
```

#### Memori pembacaan PDF

`smalot/pdfparser` secara bawaan **menahan seluruh isi gambar di memori** dan
membiarkan aliran terkompresi mengembang tanpa batas. Pada PDF hasil pindai,
itu menghabiskan `memory_limit` dan mematikan pekerja antrean dengan galat
fatal yang tidak bisa ditangkap `try/catch`.

`DocumentTextExtractor` karena itu selalu membaca PDF dengan
`setRetainImageContent(false)` (isi gambar tidak dipakai untuk mengambil teks —
halaman pindai ditangani OCR lewat perasteran tersendiri) dan
`setDecodeMemoryLimit(CHATBOT_PDF_DECODE_MEMORY)`. Dokumen 646 halaman yang
sebelumnya menghabiskan 512 MB kini selesai pada puncak ±100 MB.

---

## 10. Saat dokumen mulai banyak/besar (upgrade ke RAG)

Menempelkan seluruh isi dokumen ke system prompt hanya sanggup untuk volume kecil–sedang. Begitu total dokumen besar, biaya per pertanyaan membengkak dan bisa melebihi batas konteks. Solusinya: **jangan kirim semua, kirim yang relevan saja.**

Pola retrieval (RAG):

1. **Pecah (chunk)** teks tiap dokumen jadi potongan ~500–1.000 karakter. Simpan di tabel `chatbot_chunks` (kolom: knowledge_id, content, embedding).
2. **Embedding** tiap potongan jadi vektor lewat API embeddings, simpan (pakai `pgvector` di PostgreSQL, atau layanan vector DB).
3. **Saat pegawai bertanya:** ubah pertanyaan jadi vektor, ambil beberapa potongan paling mirip, lalu hanya potongan itu yang ditempel ke system prompt.

Alurnya:
```
Pertanyaan ──embed──► cari top-k chunk
        └─► tempel hanya chunk relevan ke prompt ──► Claude
```

Ini membuat jawaban tetap akurat, hemat token, dan skala ke ratusan halaman dokumen. Struktur `ChatbotService` tinggal diganti bagian "ambil semua knowledge" menjadi "ambil chunk relevan hasil pencarian".
