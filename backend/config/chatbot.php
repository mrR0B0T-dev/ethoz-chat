<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ekstraksi dokumen
    |--------------------------------------------------------------------------
    |
    | Batas ukuran unggahan (KB) dan panjang teks yang boleh disimpan sebagai
    | satu entri pengetahuan. Kolom `content` memakai LONGTEXT, jadi batas di
    | sini murni pengaman aplikasi, bukan batas basis data.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Zona waktu tampilan
    |--------------------------------------------------------------------------
    |
    | Waktu TETAP disimpan dalam UTC — itu yang membuat data lama tidak perlu
    | ditulis ulang dan tetap benar bila suatu saat ada cabang di zona lain.
    | Yang berubah hanya penyajiannya: setiap waktu yang dibaca manusia
    | dikonversi ke zona ini lebih dulu.
    |
    | Termasuk pengelompokan harian pada grafik pemantauan: pertanyaan pukul
    | 06.00 WIB tersimpan sebagai 23.00 UTC hari sebelumnya, jadi tanpa
    | konversi ia akan terhitung pada batang hari yang keliru.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Simulasi perhitungan
    |--------------------------------------------------------------------------
    |
    | Angkanya dihitung PHP, bukan model — lihat App\Services\PayrollSimulator.
    | Tetapan di bawah disalin dari PEDOMAN PELAKSANAAN dan ditaruh di sini
    | supaya bisa diperiksa dan dikoreksi tanpa mengubah kode bila aturannya
    | direvisi.
    |
    */

    'simulasi' => [
        'enabled' => (bool) env('CHATBOT_SIMULASI', true),

        'lembur' => [
            // "Perhitungan upah lembur biasa sejam adalah 1/173 x Gaji sebulan."
            'pembagi' => (int) env('CHATBOT_LEMBUR_PEMBAGI', 173),

            // Hari kerja: jam pertama 1½ kali, selebihnya 2 kali.
            'pengali_jam_pertama' => (float) env('CHATBOT_LEMBUR_JAM1', 1.5),
            'pengali_jam_berikutnya' => (float) env('CHATBOT_LEMBUR_JAM2', 2),

            // Sabtu/Minggu/Hari Raya: jam ke-1 s.d. ke-8 dihitung 2 kali.
            'pengali_libur' => (float) env('CHATBOT_LEMBUR_LIBUR', 2),

            // "paling banyak 3 (tiga) jam dalam 1 (satu) hari" (hari kerja),
            // "maksimal lembur selama 8 jam" (Sabtu/Minggu/Hari Raya).
            'maks_jam_kerja' => (int) env('CHATBOT_LEMBUR_MAKS_KERJA', 3),
            'maks_jam_libur' => (int) env('CHATBOT_LEMBUR_MAKS_LIBUR', 8),
        ],

        /*
         | Pencarian untuk pertanyaan simulasi (App\Services\SimulationIntent).
         |
         | Model hanya bisa menghitung dari aturan yang ikut ditemukan. Pegawai
         | bertanya "sisa cuti saya berapa?", sedangkan aturannya berbunyi
         | "Jumlah Hari Cuti … Staff/Section Head: 15 Hari Kerja" — kata "sisa"
         | yang langka justru mengangkat potongan lain, dan tabel hak cuti tidak
         | ikut. Untuk pertanyaan yang jelas meminta salah satu dari lima
         | simulasi, kosakata aturan dasarnya ditambahkan ke kueri pencarian.
         |
         | Terpicu hanya bila pertanyaan menyebut TOPIK simulasinya DAN memuat
         | kata hitung — "bagaimana kalau lupa absen?" tetap pencarian biasa.
         | Kosakatanya diambil dari dokumen sendiri; perbarui bila dokumennya
         | diganti.
         */
        'pencarian' => [
            // Tambahan atas retrieval.max_passages untuk pertanyaan simulasi:
            // simulasi perjalanan dinas saja butuh ±7 potongan aturan sekaligus.
            'potongan_tambahan' => (int) env('CHATBOT_SIMULASI_POTONGAN_TAMBAHAN', 2),

            'kata_hitung' => [
                'berapa', 'hitung', 'hitungkan', 'menghitung', 'simulasi', 'simulasikan',
                'sisa', 'saldo', 'tinggal', 'jatah', 'dapat', 'dapet', 'kena', 'dipotong',
                'potongan', 'potong', 'total', 'nominal', 'besaran',
            ],
            'jenis' => [
                'cuti_tahunan' => [
                    'topik' => ['cuti tahunan', 'sisa cuti', 'saldo cuti', 'jatah cuti', 'hak cuti',
                        'cuti saya', 'cutiku', 'cuti aku', 'cuti bersama'],
                    'kata' => 'jumlah hari cuti tahunan menurut level jabatan hari kerja cuti bersama',
                ],
                'cuti_besar' => [
                    'topik' => ['cuti besar'],
                    'kata' => 'cuti besar setiap periode 3 tahun tambahan hari cuti hari kerja setiap tahunnya',
                ],
                'lembur' => [
                    'topik' => ['lembur'],
                    'kata' => 'perhitungan upah lembur sejam gaji sebulan jam pertama',
                ],
                // Pedoman Presensi, Jenis Sanksi: "Rumus potongan gaji
                // keterlambatan waktu kerja: { [ Tunjangan Transport / (22 - 2) ] …".
                'potongan_absensi' => [
                    'topik' => ['terlambat', 'telat', 'keterlambatan', 'mangkir', 'bolos', 'alpa', 'alfa',
                        'tidak absen', 'lupa absen', 'absen pulang', 'absen datang', 'absen masuk',
                        'pulang cepat', 'pulang lebih awal', 'pulang sebelum', 'tidak masuk'],
                    'kata' => 'rumus potongan gaji keterlambatan waktu kerja tunjangan transport',
                ],
                // Pedoman Perjalanan Dinas: matriks fasilitas per jenis perjalanan,
                // lalu tabel "Plafon biaya uang makan / uang saku / penginapan
                // dalam negeri per wilayah" (Indonesia Barat/Tengah/Timur) dan
                // biaya transportasi di lokasi tujuan.
                'perjalanan_dinas' => [
                    'topik' => ['perjalanan dinas', 'perdin', 'dinas luar', 'dinas ke', 'dinas di', 'sppd',
                        'skpd', 'uang harian', 'uang saku', 'uang makan dinas', 'biaya dinas',
                        'tunjangan dinas', 'detasering'],
                    'kata' => 'plafon biaya uang makan uang saku penginapan transportasi rumah menuju moda '
                        .'lokasi tujuan wilayah indonesia barat tengah timur',
                ],
            ],
        ],
    ],

    'timezone' => env('CHATBOT_TIMEZONE', 'Asia/Jakarta'),

    'upload_max_kb' => (int) env('CHATBOT_UPLOAD_MAX_KB', 51200), // 50 MB

    'content_max_chars' => (int) env('CHATBOT_CONTENT_MAX_CHARS', 2000000),

    /*
    |--------------------------------------------------------------------------
    | Berkas unggahan & antrean ekstraksi
    |--------------------------------------------------------------------------
    |
    | Ekstraksi (terutama OCR PDF hasil pindai) bisa berjalan menit-menitan,
    | jadi berkasnya disimpan lebih dulu lalu diproses oleh queue worker —
    | permintaan HTTP tidak ikut menunggu. Berkas dihapus setelah selesai.
    |
    | Jalankan worker-nya: `php artisan queue:work` (lihat IMPLEMENTATION.md §9g).
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Pembacaan PDF
    |--------------------------------------------------------------------------
    */

    'pdf' => [
        /*
         | Batas mengembangnya SATU aliran terkompresi di dalam PDF (byte).
         | Bawaan pustaka 0 = tanpa batas, dan satu objek gambar raksasa cukup
         | untuk menghabiskan memori proses lalu mematikan pekerja antrean.
         | Tetap harus lebih kecil daripada memory_limit PHP.
         */
        'decode_memory_limit' => (int) env('CHATBOT_PDF_DECODE_MEMORY', 128 * 1024 * 1024),
    ],

    'uploads' => [
        // Cakram penyimpanan sementara. Bawaan 'local' = storage/app/private.
        'disk' => env('CHATBOT_UPLOAD_DISK', 'local'),

        'directory' => env('CHATBOT_UPLOAD_DIR', 'chatbot-documents'),
    ],

    'extraction' => [
        // Antrean khusus agar unggahan besar tidak menahan pekerjaan lain.
        'queue' => env('CHATBOT_EXTRACT_QUEUE', 'default'),

        // Berapa kali pekerjaan diulang bila gagal karena hal sementara.
        'tries' => (int) env('CHATBOT_EXTRACT_TRIES', 2),

        // Batas waktu satu pekerjaan (detik). PDF pindai tebal butuh lama.
        //
        // CATATAN: queue.connections.database.retry_after diturunkan dari nilai
        // ini + 60 detik. Jangan menyetel retry_after lebih kecil daripada
        // timeout — antrean akan mengira pekerjaan yang masih berjalan sudah
        // macet lalu menjalankannya ulang secara bersamaan.
        'timeout' => (int) env('CHATBOT_EXTRACT_TIMEOUT', 1800),

        // Seberapa lama pekerjaan boleh menunggu tanpa ada pekerja yang
        // mengambilnya sebelum konsol menganggap antreannya macet (detik).
        'stalled_after' => (int) env('CHATBOT_EXTRACT_STALLED_AFTER', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pekerja antrean otomatis
    |--------------------------------------------------------------------------
    |
    | Aplikasi menyalakan sendiri `queue:work --stop-when-empty` saat ada
    | dokumen menunggu, jadi unggahan berjalan tanpa perlu ada yang mengetik
    | perintah itu lebih dulu. Pekerjanya berumur pendek: berhenti sendiri
    | begitu antrean habis.
    |
    | MATIKAN (CHATBOT_AUTO_WORKER=false) bila di produksi sudah ada
    | supervisor/systemd yang menjaga pekerja tetap hidup — biar tidak ada dua
    | pihak yang menyalakan proses.
    |
    */

    'auto_worker' => [
        'enabled' => (bool) env('CHATBOT_AUTO_WORKER', true),

        // Jendela peredam (detik): beberapa unggahan sekaligus hanya memicu
        // satu proses, karena satu pekerja menguras seluruh antrean.
        'spawn_window' => (int) env('CHATBOT_AUTO_WORKER_WINDOW', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | OCR (teks di dalam gambar / PDF hasil pindai)
    |--------------------------------------------------------------------------
    |
    | OCR memakai Tesseract lewat pembungkus thiagoalessio/tesseract_ocr. Yang
    | dipasang lewat Composer hanya pembungkusnya — biner `tesseract` beserta
    | data bahasanya tetap harus ada di host:
    |
    |   Windows : winget install -e --id UB-Mannheim.TesseractOCR
    |             (centang "Additional language data" → Indonesian, atau salin
    |              ind.traineddata ke C:\Program Files\Tesseract-OCR\tessdata)
    |   Linux   : apt-get install -y tesseract-ocr tesseract-ocr-ind \
    |                                tesseract-ocr-eng poppler-utils
    |
    | Basis pengetahuan berbahasa Indonesia, jadi OCR dijalankan dengan
    | 'ind+eng' — data bahasa `ind` DAN `eng` keduanya wajib terpasang.
    |
    | Bila binernya tidak terpasang, ekstraksi tetap berjalan untuk dokumen
    | ber-teks dan OCR dilewati dengan pesan yang jelas ke admin.
    |
    */

    'ocr' => [
        'enabled' => (bool) env('OCR_ENABLED', true),

        'tesseract' => env('TESSERACT_PATH', 'tesseract'),
        'pdftoppm' => env('PDFTOPPM_PATH', 'pdftoppm'),

        // Bahasa Tesseract. 'ind+eng' menangani dokumen campuran.
        'lang' => env('OCR_LANG', 'ind+eng'),

        // Folder tessdata non-standar (mis. pemasangan portabel). Kosong = bawaan.
        'tessdata_dir' => env('OCR_TESSDATA_DIR'),

        /*
         | Tata letak halaman Tesseract (--psm). 3 = deteksi otomatis penuh,
         | cocok untuk memo/surat. 6 dipakai bila halaman berupa satu blok
         | teks rata, 4 untuk kolom.
         */
        'psm' => (int) env('OCR_PSM', 3),

        // Batas halaman PDF yang di-OCR — mencegah proses berjalan sangat lama.
        'max_pages' => (int) env('OCR_MAX_PAGES', 40),

        // Detik per pemanggilan biner.
        'timeout' => (int) env('OCR_TIMEOUT', 120),

        // DPI rasterisasi. 300 adalah titik seimbang akurasi vs kecepatan.
        'dpi' => (int) env('OCR_DPI', 300),

        /*
         | Cara halaman PDF diubah menjadi gambar sebelum di-OCR:
         |   auto     — pdftoppm bila ada, selain itu Imagick (butuh Ghostscript)
         |   pdftoppm — paksa poppler
         |   imagick  — paksa ekstensi Imagick
         */
        'pdf_driver' => env('OCR_PDF_DRIVER', 'auto'),

        /*
         | Ambang "PDF ini kemungkinan hasil pindai": bila rata-rata karakter
         | per halaman di bawah angka ini, halaman dianggap tanpa lapisan teks
         | sehingga OCR dijalankan sebagai cadangan.
         */
        'min_chars_per_page' => (int) env('OCR_MIN_CHARS_PER_PAGE', 80),

        /*
         | Pra-pemrosesan gambar sebelum OCR (butuh ekstensi Imagick).
         | Hasil pindai kantor kerap miring, redup, dan berbayang — tiga
         | langkah di bawah ini yang paling berpengaruh pada akurasi.
         | Matikan bila sumbernya sudah bersih atau Imagick tidak tersedia.
         */
        'preprocess' => [
            'enabled' => (bool) env('OCR_PREPROCESS', true),

            // Warna tidak membantu OCR, tetapi menambah derau.
            'grayscale' => (bool) env('OCR_PREPROCESS_GRAYSCALE', true),

            // Regangkan kontras: pindaian redup jadi tegas.
            'normalize' => (bool) env('OCR_PREPROCESS_NORMALIZE', true),

            // Luruskan halaman miring. Persen ambang; 0 = mati.
            'deskew' => (float) env('OCR_PREPROCESS_DESKEW', 40),

            // Ambang hitam-putih. Persen; 0 = mati (biarkan abu-abu).
            'threshold' => (float) env('OCR_PREPROCESS_THRESHOLD', 55),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Anggaran ukuran system prompt
    |--------------------------------------------------------------------------
    |
    | Seluruh basis pengetahuan yang boleh diakses ikut dikirim pada SETIAP
    | pertanyaan. Tanpa batas, satu dokumen besar membuat tiap permintaan mahal
    | dan berisiko melebihi jendela konteks model.
    |
    | Bila total melebihi anggaran, entri disertakan sampai batas lalu diberi
    | penanda — jauh lebih baik daripada permintaan gagal seluruhnya. Untuk
    | basis pengetahuan besar, tingkatkan ke pola retrieval (IMPLEMENTATION.md §10).
    |
    */

    'prompt_char_budget' => (int) env('CHATBOT_PROMPT_CHAR_BUDGET', 240000),

    /*
    |--------------------------------------------------------------------------
    | Pencarian pengetahuan (retrieval)
    |--------------------------------------------------------------------------
    |
    | Hanya bagian dokumen yang relevan dengan pertanyaan yang dikirim ke model,
    | bukan seluruh basis pengetahuan. Hemat biaya, lebih cepat, dan jawabannya
    | lebih fokus. Matikan untuk kembali ke perilaku lama (kirim semuanya).
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Mode ekstraktif (grounded)
    |--------------------------------------------------------------------------
    |
    | Asisten hanya boleh menampilkan teks yang benar-benar ada di dokumen,
    | dikutip apa adanya, lengkap dengan sumbernya — dan wajib menolak bila
    | tidak menemukan bahannya.
    |
    */

    'grounded' => [
        /*
         | Kalimat penolakan baku (Aturan 6). Dipakai dua kali: di dalam prompt,
         | dan sebagai balasan langsung saat pencarian tidak menemukan apa pun
         | (model tidak dipanggil sama sekali).
         |
         | Seluruh basis pengetahuan berlaku untuk semua pegawai, jadi kalimatnya
         | tidak lagi menyinggung "akses" — yang tidak ditemukan memang tidak
         | ada di dokumen, bukan disembunyikan dari peran tertentu.
         */
        'refusal' => env(
            'CHATBOT_REFUSAL',
            'Maaf, informasi tersebut tidak saya temukan pada dokumen perusahaan yang tersedia. '
            .'Silakan hubungi Tim Support HCMS untuk kepastiannya.',
        ),

        // Modul opsional §5: ringkasan bahasa sederhana setelah kutipan.
        'plain_language' => (bool) env('CHATBOT_PLAIN_LANGUAGE', false),

        /*
         | Cukup longgar untuk beberapa kutipan panjang sekaligus. Kutipan yang
         | terpotong di tengah kalimat melanggar Aturan 2 secara tidak sengaja,
         | jadi batas ini sengaja tidak pelit.
         */
        /*
         | Jawaban jobdesc lengkap memuat sepuluh bagian sekaligus (tugas,
         | indikator, wewenang, kompetensi, persyaratan) dan mudah menembus
         | 3.000 token — batas lama memotong jawaban di tengah bagian.
         */
        'max_tokens' => (int) env('CHATBOT_MAX_TOKENS', 16000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Dokumen Job Description
    |--------------------------------------------------------------------------
    |
    | Berkas jobdesc memuat ratusan jabatan, masing-masing beberapa halaman
    | dengan kepala "Nama Jabatan : X". Pertanyaan tentang satu jabatan
    | dijawab dari blok jabatan itu secara utuh, bukan dari potongan hasil
    | pencarian — lihat App\Services\JobdescLocator untuk alasan terukurnya.
    |
    */

    'jobdesc' => [
        'enabled' => (bool) env('CHATBOT_JOBDESC', true),

        /*
         | Anggaran karakter satu jawaban jabatan. Satu jabatan ±6.400
         | karakter (median), dan blok terbesar yang terukur ±32.000 karena
         | beberapa unit memakai judul jabatan yang sama berturut-turut.
         | 40.000 membuat blok terbesar pun tetap masuk utuh.
         */
        'char_budget' => (int) env('CHATBOT_JOBDESC_BUDGET', 40000),

        // Berapa jabatan boleh ikut sekaligus — memungkinkan pertanyaan
        // pembanding ("bedanya Staff Driver dan Staff Messenger").
        'max_positions' => (int) env('CHATBOT_JOBDESC_MAX_POSITIONS', 3),
    ],

    'retrieval' => [
        'enabled' => (bool) env('CHATBOT_RETRIEVAL', true),

        /*
         | Berapa entri yang diambil dari indeks FULLTEXT untuk dinilai lebih
         | lanjut. Sejak berkas jobdesc dipecah per jabatan (±430 entri,
         | ±3,25 juta karakter), memuat semuanya pada tiap pertanyaan memakan
         | ±1,8 detik — kandidat 20 entri terbaik cukup dan hanya puluhan
         | milidetik.
         */
        'candidate_rows' => (int) env('CHATBOT_CANDIDATE_ROWS', 20),

        // Ukuran potongan dokumen saat dipecah untuk dicari.
        'passage_chars' => (int) env('CHATBOT_PASSAGE_CHARS', 1200),

        // Berapa potongan teratas yang boleh ikut.
        'max_passages' => (int) env('CHATBOT_MAX_PASSAGES', 8),

        // Batas total karakter konteks yang ditempel ke prompt.
        'context_char_budget' => (int) env('CHATBOT_CONTEXT_BUDGET', 12000),

        /*
         | Ambang relevansi relatif terhadap potongan terbaik. Satu kata umum
         | yang kebetulan sama (mis. "kerja" pada "12 hari kerja") tidak boleh
         | menyeret dokumen yang tidak berkaitan ikut ke dalam prompt.
         */
        'min_score_ratio' => (float) env('CHATBOT_MIN_SCORE_RATIO', 0.30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pertanyaan lanjutan
    |--------------------------------------------------------------------------
    |
    | Balasan seperti "ya boleh" atau "kalau wewenangnya?" tidak memuat kata
    | yang bisa dicari — maksudnya ada di giliran sebelumnya. Pesan seperti itu
    | ditulis ulang menjadi pertanyaan utuh sebelum dokumen dicari (lihat
    | App\Services\FollowUpResolver). Pertanyaan yang berdiri sendiri tidak
    | tersentuh dan tidak memicu panggilan API tambahan.
    |
    | Modelnya diatur di services.anthropic.rewrite_model
    | (ANTHROPIC_REWRITE_MODEL), terpisah dari model penjawab.
    |
    */

    'followup' => [
        // Mati = langsung heuristik dari riwayat, tanpa panggilan API sama sekali.
        'rewrite' => (bool) env('CHATBOT_FOLLOWUP_REWRITE', true),

        // Keluarannya satu kalimat pertanyaan.
        'max_tokens' => (int) env('CHATBOT_REWRITE_MAX_TOKENS', 150),

        // Detik. Lewat dari ini heuristik yang dipakai.
        'timeout' => (int) env('CHATBOT_REWRITE_TIMEOUT', 10),

        // Berapa pesan riwayat terakhir yang ikut dikirim ke model penulis ulang.
        'history_messages' => (int) env('CHATBOT_REWRITE_HISTORY', 6),

        // Batas satu pesan riwayat yang dikirim; sisanya dipotong kepala + ekor.
        'message_chars' => (int) env('CHATBOT_REWRITE_MESSAGE_CHARS', 1500),

        // Heuristik: berapa karakter TERAKHIR jawaban asisten yang dipakai.
        'tail_chars' => (int) env('CHATBOT_FOLLOWUP_TAIL_CHARS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Riwayat percakapan
    |--------------------------------------------------------------------------
    */

    'history' => [
        /*
         | Jumlah pesan terakhir yang ikut sebagai konteks percakapan.
         |
         | Sengaja pendek: pada mode ekstraktif, jawaban lama TIDAK boleh
         | menjadi sumber jawaban baru — tiap giliran harus dicari ulang dari
         | dokumen. Riwayat panjang justru memancing model mendaur ulang
         | kutipan lama yang belum tentu masih relevan.
         */
        'max_turns' => (int) env('CHATBOT_MAX_TURNS', 6),

        /*
         | Batas panjang SATU pesan, berbeda menurut penulisnya.
         |
         | Dulu keduanya 4.000. Giliran "assistant" adalah jawaban kita
         | sendiri yang dikirim balik sebagai riwayat, dan jawaban jobdesc
         | lengkap wajar menembus 8.000 karakter — batas lama menolaknya
         | dengan 422 sehingga seluruh percakapan lanjutan mati.
         */
        'user_max_chars' => (int) env('CHATBOT_USER_MAX_CHARS', 4000),
        'assistant_max_chars' => (int) env('CHATBOT_ASSISTANT_MAX_CHARS', 100000),

        /*
         | Anggaran total riwayat yang ikut ke model. Giliran tertua dibuang
         | lebih dulu supaya pertanyaan lanjutan atas jawaban terakhir tetap
         | punya konteks penuh. 0 = tanpa batas.
         */
        'char_budget' => (int) env('CHATBOT_HISTORY_CHARS', 16000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Perkiraan biaya (USD per 1 juta token) — untuk halaman pemantauan
    |--------------------------------------------------------------------------
    |
    | Sesuaikan bila model atau harga berubah. Angka bawaan mengikuti Haiku 4.5.
    |
    */

    'pricing' => [
        'input_per_mtok' => (float) env('CHATBOT_PRICE_INPUT', 1.00),
        'output_per_mtok' => (float) env('CHATBOT_PRICE_OUTPUT', 5.00),
    ],

    /*
    |--------------------------------------------------------------------------
    | Atribusi biaya (buku besar pemakaian)
    |--------------------------------------------------------------------------
    |
    | Setiap panggilan Anthropic tercatat di chatbot_usage_ledger dan
    | diatribusikan ke tenant (unit kerja) saat panggilan terjadi — lihat
    | App\Services\AnthropicClient dan dasbor /admin/chatbot/usage. Tarif dan
    | kurs diatur di dasbor, bukan di sini: keduanya berversi.
    |
    */

    'usage' => [
        // Penerima email peringatan ambang anggaran, dipisah koma. Kosong =
        // peringatan tetap tercatat dan tampil di dasbor, tanpa email.
        'alert_recipients' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CHATBOT_BUDGET_ALERT_EMAILS', '')),
        ))),

        // Model untuk panggilan penjawab tenant yang anggarannya habis dengan
        // mode "downgrade". Harus model yang menerima permintaan penjawab apa
        // adanya (tanpa parameter sampling, tanpa `thinking`).
        'fallback_model' => env('CHATBOT_BUDGET_FALLBACK_MODEL', 'claude-haiku-5-5'),

        // Pesan untuk pegawai bila anggaran unitnya habis dengan mode "block".
        // Gayanya sama dengan kalimat penolakan baku, dan sapaan "Kamu" diganti
        // mengikuti pengaturan sapaan di Konsol (Kamu | Anda).
        'block_message' => env(
            'CHATBOT_BUDGET_BLOCK_MESSAGE',
            'Maaf, kuota Ethoz Chat untuk unit kerja Kamu bulan ini sudah habis, jadi pertanyaan ini '
            .'belum bisa saya jawab sampai awal bulan depan. Silakan hubungi Tim Support HCMS untuk '
            .'bantuan lebih lanjut.',
        ),

        // Email admin yang boleh membuka rincian biaya PER PEGAWAI (gate
        // view-usage-per-user). Kosong = tidak ada yang boleh. Setiap akses
        // tercatat di chatbot_usage_audit_log.
        'per_user_viewers' => array_values(array_filter(array_map(
            fn ($email) => mb_strtolower(trim($email)),
            explode(',', (string) env('CHATBOT_USAGE_PER_USER_VIEWERS', '')),
        ))),

        // Selisih buku besar vs laporan Anthropic yang masih wajar (persen).
        'reconcile_tolerance_pct' => (string) env('CHATBOT_RECONCILE_TOLERANCE', '5'),

        // Jumlah pertanyaan termahal yang ditampilkan dasbor.
        'top_turns' => (int) env('CHATBOT_USAGE_TOP_TURNS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Kategori dokumen
    |--------------------------------------------------------------------------
    |
    | Pilihan kategori entri basis pengetahuan — dipilih admin di konsol dan
    | dihitung di halaman pemantauan. Urutannya urutan tampil.
    |
    | `patterns` dipakai untuk menebak kategori saat admin tidak memilih:
    | dicocokkan (tanpa peduli huruf besar-kecil) pada judul maupun nama
    | berkas, dan kategori pertama yang cocok menang. Karena itu yang spesifik
    | ditaruh di atas yang umum — "MEMO - Panduan Pakaian Kerja" adalah memo,
    | walaupun memuat kata "panduan".
    |
    */

    'categories' => [
        'jobdesc' => [
            'label' => 'Job Description',
            'patterns' => ['/job\s*desc|uraian jabatan/iu'],
        ],
        'memo' => [
            'label' => 'Memo',
            'patterns' => ['/\bmemo\b/iu'],
        ],
        'surat_edaran' => [
            'label' => 'Surat Edaran',
            'patterns' => ['/surat edaran|^SE\b/iu'],
        ],
        'pedoman' => [
            'label' => 'Pedoman Pelaksanaan',
            'patterns' => ['/pedoman|^PP\b|panduan|kebijakan|peraturan|prosedur|\bSOP\b/iu'],
        ],
        'struktur' => [
            'label' => 'Struktur Organisasi',
            'patterns' => ['/struktur|organisasi/iu'],
        ],
        'lainnya' => [
            'label' => 'Lainnya',
            'patterns' => [],
        ],
    ],

];
