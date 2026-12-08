{{-- Konsol Admin Ethoz Chat — resources/views/admin/chatbot.blade.php
     Route: GET /admin/chatbot (auth + can:manage-chatbot). Lihat IMPLEMENTATION.md §11.
     Seluruh gaya berada di resources/css/app.css (bagian .page-console);
     tampilan ini tidak lagi memuat <style> maupun style="..." statis. --}}
@extends('layouts.app')

@section('head')
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0A2A55">
@endsection

@section('title', 'Konsol Admin — Ethoz Chat')
@section('body-class', 'page-console')

@section('content')
    <header class="topbar">
        <div class="brand">
            <div class="dot">
                <img src="{{ asset('favicon.svg') }}" alt="Logo Ethoz" width="34" height="34">
            </div>
            <div>
                <h1>Ethoz Chat</h1>
                <div class="sub"><span class="live"></span><span id="brandSub">Konsol Admin</span></div>
            </div>
        </div>

        <nav class="seg">
            <a href="{{ route('admin.chatbot') }}" class="on" aria-current="page">Konsol</a>
            <a href="{{ route('admin.chatbot.monitor') }}">Pemantauan</a>
            <a href="{{ route('admin.usage.index') }}">Biaya</a>
        </nav>

        <div class="bar-actions">
            <span class="who" title="{{ auth()->user()->email }}">
                <span class="av">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
                {{ auth()->user()->name }}
            </span>
            <button class="btn ghost" id="saveSettings">Simpan Pengaturan</button>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn quiet" type="submit">Keluar</button>
            </form>
        </div>
    </header>

    <div class="shell">
        {{-- Navigasi bagian. Tautan jangkar biasa — tidak ada skrip baru,
             jadi tidak ada perilaku yang bertambah maupun berubah. --}}
        {{-- Navigasi bagian, dikelompokkan menurut pekerjaan yang sedang
             dilakukan admin: mengisi pengetahuan, mengatur perilaku, lalu
             memeriksa hasilnya. Tautan jangkar biasa — tidak ada skrip baru,
             jadi tidak ada perilaku yang bertambah maupun berubah. --}}
        <aside class="side">
            <nav aria-label="Bagian konsol">
                <div class="side-h">Pengetahuan</div>
                <a href="#sec-kb">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6.5c0-1.4 3.6-2.5 8-2.5s8 1.1 8 2.5v11c0 1.4-3.6 2.5-8 2.5s-8-1.1-8-2.5z"/><path d="M4 12c0 1.4 3.6 2.5 8 2.5s8-1.1 8-2.5"/></svg>
                    <span>Basis Pengetahuan</span>
                </a>
                <a href="#sec-docs">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 10h16"/></svg>
                    <span>Dokumen &amp; Masa Berlaku</span>
                </a>

                <div class="side-h">Pengaturan</div>
                <a href="#sec-identitas">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="3.2"/><path d="M5 20c.8-3.4 3.5-5 7-5s6.2 1.6 7 5"/></svg>
                    <span>Identitas &amp; Peran</span>
                </a>
                <a href="#sec-batasan">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3.5 19 6v5.5c0 4-2.9 7.4-7 8.9-4.1-1.5-7-4.9-7-8.9V6z"/></svg>
                    <span>Batasan</span>
                </a>
                <a href="#sec-gaya">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12.5c0 3.6-3.6 6.5-8 6.5-1 0-2-.2-2.9-.5L4 20l1.4-3.7C4.5 15.2 4 13.9 4 12.5 4 8.9 7.6 6 12 6s8 2.9 8 6.5z"/></svg>
                    <span>Behaviour &amp; Gaya</span>
                </a>

                <div class="side-h">Periksa</div>
                <a href="#sec-pratinjau">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.6"/></svg>
                    <span>Pratinjau Instruksi</span>
                </a>
            </nav>
        </aside>

        <div class="main">
            <div class="page-head">
                <h2>Konsol Admin</h2>
                <p>Atur identitas, basis pengetahuan, dan gaya bahasa asisten — lalu periksa
                    instruksi yang benar-benar diterima AI.</p>
            </div>

        <div class="wrap">
        <!-- Identitas -->
            <div class="col">
            <section class="card card--kb" id="sec-kb">
                <h2>Basis Pengetahuan</h2>
                <p class="desc">Unggah dokumen (kebijakan, jobdesc, struktur organisasi) atau tambah manual. Semua yang
                    tercantum di sini bisa ditanyakan oleh seluruh pegawai.</p>

                <input type="file" id="fileInput" accept=".pdf,.docx,.txt,.md,.csv,.png,.jpg,.jpeg,.webp,.bmp,.tif,.tiff"
                    multiple class="is-hidden">
                <div class="dropzone" id="dropzone" role="button" tabindex="0">
                    <div class="dropIcon">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <path d="M12 16V5m0 0L8 9m4-4 4 4" stroke="#1B6FD8" stroke-width="1.9" stroke-linecap="round"
                                stroke-linejoin="round" />
                            <path d="M5 15v3a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-3" stroke="#1B6FD8" stroke-width="1.9"
                                stroke-linecap="round" />
                        </svg>
                    </div>
                    <div class="dropzone-title">Unggah dokumen</div>
                    <div class="muted small dropzone-hint">Klik atau seret ke sini · PDF, DOCX, TXT, MD, CSV,
                        gambar
                    </div>
                    <div class="muted small dropzone-note">Tabel dan rumus Equation Word ikut terbaca — rumus
                        bertingkat ditulis ulang menjadi satu baris berkurung. Dokumen hasil pindai dan gambar
                        dibaca lewat OCR — prosesnya berjalan di latar, statusnya muncul di daftar.
                    </div>
                    <div class="muted small dropzone-note">Untuk dokumen berumus, utamakan berkas <b>.docx</b>
                        aslinya: pada PDF dan hasil pindai, garis pecahan berupa gambar sehingga pembilang dan
                        penyebutnya terbaca sebagai baris terpisah.
                    </div>
                </div>

                {{-- Kategori untuk berkas yang diunggah berikutnya. Kosong = ditebak
                     dari judul/nama berkas (ChatbotKnowledge::inferCategory); tiap
                     entri tetap bisa diubah kategorinya dari kartunya. --}}
                <div class="upload-cat">
                    <label class="lbl" for="uploadCategory">Kategori unggahan berikutnya</label>
                    <select class="in" id="uploadCategory">
                        <option value="">Otomatis — tebak dari nama berkas</option>
                        @foreach (\App\Models\ChatbotKnowledge::categories() as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>

                {{-- Masa berlaku untuk berkas yang diunggah berikutnya. Semuanya
                     opsional dan bisa diisi kemudian di kartu "Dokumen & Masa
                     Berlaku"; dikosongkan lagi setelah dipakai, supaya tidak
                     terbawa ke berkas lain. --}}
                <details class="upload-meta" id="uploadMeta">
                    <summary>Detail dokumen (opsional) — nomor, versi, masa berlaku</summary>
                    <div class="meta-grid">
                        <div>
                            <label class="lbl" for="um_nomor">Nomor dokumen</label>
                            <input class="in" id="um_nomor" placeholder="mis. No. 02/PP/HCS-HCM/I/2024">
                        </div>
                        <div>
                            <label class="lbl" for="um_versi">Versi</label>
                            <input class="in" id="um_versi" placeholder="mis. 2026">
                        </div>
                        <div>
                            <label class="lbl" for="um_sejak">Berlaku sejak</label>
                            <input class="in" type="date" id="um_sejak">
                        </div>
                        <div>
                            <label class="lbl" for="um_sampai">Berlaku sampai</label>
                            <input class="in" type="date" id="um_sampai">
                        </div>
                        <div class="span2">
                            <label class="lbl" for="um_status">Status</label>
                            <select class="in" id="um_status">
                                <option value="aktif">Aktif — langsung dipakai bot</option>
                                <option value="draf">Draf — belum dipakai bot</option>
                            </select>
                        </div>
                    </div>
                    <p class="muted small meta-hint">Dipakai untuk satu berkas yang diunggah berikutnya, lalu dikosongkan.</p>
                </details>

                <div id="queueWarning" class="queue-warning" role="alert" hidden></div>

                {{-- Saringan kategori; diisi renderFilters() dengan jumlah per kategori. --}}
                <div class="kb-filters" id="kbFilters" role="group" aria-label="Saring kategori" hidden></div>

                <div id="kbList"></div>
                <button class="add" id="addManual">+ Tambah manual</button>
            </section>
            <section class="card card--gaya" id="sec-gaya">
                <h2>Behaviour &amp; Gaya Bahasa</h2>
                <p class="desc">Kepribadian dan cara bot menjawab. Disimpan bersama tombol Simpan Pengaturan.</p>
                <label class="lbl" for="f_tone">Nada bicara</label>
                <select class="in" id="f_tone">
                    <option value="formal">Formal &amp; resmi</option>
                    <option value="ramah">Ramah profesional</option>
                    <option value="santai">Santai &amp; akrab</option>
                </select>
                <label class="lbl" for="f_address">Sapaan</label>
                <select class="in" id="f_address">
                    <option value="Anda">Anda</option>
                    <option value="Kamu">Kamu</option>
                </select>
                <label class="toggle"><span>Boleh memakai emoji</span>
                    <span class="sw"><input type="checkbox" id="f_emoji"><span class="tr"><span
                                class="kn"></span></span></span></label>
                <label class="toggle"><span>Boleh menjawab dengan poin</span>
                    <span class="sw"><input type="checkbox" id="f_allow_bullets"><span class="tr"><span
                                class="kn"></span></span></span></label>
                <label class="lbl" for="f_extra">Instruksi tambahan (opsional)</label>
                <textarea class="in" id="f_extra" rows="2"
                    placeholder="mis. selalu tutup jawaban dengan menawarkan bantuan lanjutan"></textarea>
            </section>
            </div>

            <div class="col">
            <section class="card card--docs" id="sec-docs">
                <h2>Dokumen &amp; Masa Berlaku</h2>
                <p class="desc">Setiap berkas unggahan adalah satu dokumen dengan masa berlakunya sendiri. Dokumen
                    yang kedaluwarsa, digantikan, belum berlaku, atau masih draf <b>tidak dipakai bot</b> — entrinya
                    tetap tersimpan untuk pertanyaan historis dan audit.</p>
                <div id="docList"></div>
            </section>
            <section class="card card--identitas" id="sec-identitas">
                <h2>Identitas &amp; Peran Bot</h2>
                <p class="desc">Nama, perusahaan, dan peran asisten.</p>
                <label class="lbl" for="f_bot_name">Nama asisten</label>
                <input class="in" id="f_bot_name" placeholder="Ethoz Chat">
                <label class="lbl" for="f_company">Perusahaan</label>
                <input class="in" id="f_company" placeholder="PT Bumi Daya Plaza">
                <label class="lbl" for="f_role">Peran / deskripsi singkat</label>
                <textarea class="in" id="f_role" rows="2"
                    placeholder="mis. Asisten HC &amp; informasi perusahaan untuk pegawai PT Bumi Daya Plaza."></textarea>
            </section>
            <section class="card card--batasan" id="sec-batasan">
                <h2>Batasan</h2>
                <p class="desc">Aturan main dan pagar pengaman bot. Disimpan bersama tombol Simpan Pengaturan.</p>
                <label class="toggle"><span>Larang mengarang (hanya jawab dari basis pengetahuan)</span>
                    <span class="sw"><input type="checkbox" id="f_no_hallucination"><span class="tr"><span
                                class="kn"></span></span></span></label>
                <label class="toggle"><span>Lindungi data pribadi sensitif</span>
                    <span class="sw"><input type="checkbox" id="f_protect_sensitive"><span class="tr"><span
                                class="kn"></span></span></span></label>
                <label class="lbl" for="f_max_length">Panjang jawaban</label>
                <select class="in" id="f_max_length">
                    <option value="singkat">Singkat</option>
                    <option value="sedang">Sedang</option>
                    <option value="detail">Detail</option>
                </select>
                <label class="lbl" for="f_language">Bahasa</label>
                <select class="in" id="f_language">
                    <option value="id">Bahasa Indonesia</option>
                    <option value="en">English</option>
                    <option value="follow">Ikuti bahasa pengguna</option>
                </select>
                <label class="lbl" for="f_blocked_topics">Topik yang dilarang (pisahkan dengan koma / baris
                    baru)</label>
                <textarea class="in" id="f_blocked_topics" rows="2" placeholder="mis. gaji karyawan lain, gosip kantor"></textarea>
            </section>
            </div>

        <section class="card card--pratinjau" id="sec-pratinjau">
            <h2>Pratinjau Instruksi AI</h2>
            <p class="desc">Instruksi yang benar-benar diterima AI, dirakit dari data yang sudah tersimpan.
                Simpan pengaturan lebih dulu agar perubahan terbaru ikut terlihat.</p>
            <div class="row">
                <button class="btn sm" id="pvBtn">Muat pratinjau</button>
            </div>
            <pre class="out idle" id="pvOut">Belum dimuat — klik “Muat pratinjau”.</pre>
        </section>
        </div>
        </div>
    </div>

    <div id="toast" role="status" aria-live="polite"></div>
@endsection

@push('scripts')
    <script>
            const CSRF = document.querySelector('meta[name=csrf-token]').content;
            const base = '/admin/chatbot';
            const J = {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': CSRF
            };
            const ACCEPT = {
                'Accept': 'application/json'
            };
            let KB = [];

            // Kategori dokumen: kunci => label, urutan tampil dari config.
            const CATEGORIES = @json(\App\Models\ChatbotKnowledge::categories());
            const CATEGORY_DEFAULT = @json(\App\Models\ChatbotKnowledge::CATEGORY_DEFAULT);
            // '' = semua kategori.
            let kbFilter = '';

            const escHtml = s => String(s).replace(/[&<>]/g, c => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;'
            } [c]));
            const escAttr = s => String(s).replace(/"/g, '&quot;').replace(/</g, '&lt;');
            const shorten = m => String(m).slice(0, 180);

            let toastTimer;

            function toast(msg, ok = true) {
                const t = document.getElementById('toast');
                t.textContent = msg;
                t.className = 'show' + (ok ? '' : ' err');
                clearTimeout(toastTimer);
                toastTimer = setTimeout(() => t.className = t.className.replace('show', '').trim(), 2600);
            }

            /* Kunci tombol selama permintaan berjalan agar tidak terkirim dua kali. */
            async function busy(btn, label, fn) {
                const original = btn.textContent;
                btn.disabled = true;
                btn.textContent = label;
                try {
                    return await fn();
                } finally {
                    btn.disabled = false;
                    btn.textContent = original;
                }
            }

            async function api(url, opts = {}) {
                const res = await fetch(url, opts);
                if (!res.ok) {
                    let msg = res.status;
                    try {
                        const j = await res.json();
                        // Pesan galat validasi pertama, bukan ringkasan bawaan
                        // Laravel ("… (and 1 more error)") yang berbahasa Inggris.
                        const first = j.errors ? Object.values(j.errors)[0]?.[0] : null;
                        msg = first || j.message || JSON.stringify(j.errors || j);
                    } catch (e) {}
                    throw new Error(msg);
                }
                return res.status === 204 ? null : res.json();
            }

            // ---- Settings ----
            const TEXT_FIELDS = ['bot_name', 'company', 'role', 'extra', 'blocked_topics', 'tone', 'address', 'max_length',
                'language'
            ];
            const BOOL_FIELDS = ['emoji', 'allow_bullets', 'no_hallucination', 'protect_sensitive'];

            function fillSettings(s) {
                TEXT_FIELDS.forEach(k => {
                    const el = document.getElementById('f_' + k);
                    if (el) el.value = s[k] ?? '';
                });
                BOOL_FIELDS.forEach(k => {
                    const el = document.getElementById('f_' + k);
                    if (el) el.checked = !!s[k];
                });
                // Cerminkan perusahaan di header — sejajar dengan "Online • PT BDP" di aplikasi.
                const sub = document.getElementById('brandSub');
                sub.textContent = s.company ? `Konsol Admin · ${s.company}` : 'Konsol Admin';
            }

            function readSettings() {
                const o = {};
                TEXT_FIELDS.forEach(k => o[k] = document.getElementById('f_' + k).value);
                BOOL_FIELDS.forEach(k => o[k] = document.getElementById('f_' + k).checked);
                return o;
            }

            async function loadSettings() {
                try {
                    fillSettings(await api(base + '/settings', {
                        headers: ACCEPT
                    }));
                } catch (e) {
                    toast('Gagal memuat pengaturan: ' + shorten(e.message), false);
                }
            }

            async function saveSettings(ev) {
                await busy(ev.currentTarget, 'Menyimpan…', async () => {
                    try {
                        fillSettings(await api(base + '/settings', {
                            method: 'PUT',
                            headers: J,
                            body: JSON.stringify(readSettings())
                        }));
                        toast('Pengaturan tersimpan');
                    } catch (e) {
                        toast('Gagal menyimpan: ' + shorten(e.message), false);
                    }
                });
            }

            // ---- Knowledge ----
            async function loadKnowledge() {
                try {
                    KB = await api(base + '/knowledge', {
                        headers: ACCEPT
                    });
                    renderKB();
                    // Unggahan dari sesi/tab lain bisa saja masih berjalan.
                    if (KB.some(isPending)) watchStatuses();
                } catch (e) {
                    toast('Gagal memuat pengetahuan: ' + shorten(e.message), false);
                }
            }

            function badge(src) {
                return src === 'document' ?
                    '<span class="badge doc">Dokumen</span>' : '<span class="badge man">Manual</span>';
            }

            const catLabel = k => CATEGORIES[k] ?? (k || CATEGORY_DEFAULT);

            /* Pilihan kategori satu entri. Entri baru (belum punya id) boleh
               memilih "Otomatis": server menebak dari judulnya saat disimpan. */
            function catOptions(e) {
                const current = e.category ?? CATEGORY_DEFAULT;
                const auto = e.id ? '' : '<option value="">Otomatis (dari judul)</option>';
                return auto + Object.entries(CATEGORIES).map(([k, label]) =>
                    `<option value="${escAttr(k)}" ${k === current ? 'selected' : ''}>${escHtml(label)}</option>`
                ).join('');
            }

            /* Keping saringan dengan jumlah per kategori — hanya kategori yang
               terisi. Dengan ratusan entri jabatan, tanpa ini daftar kebijakan
               tenggelam di bawahnya. */
            function renderFilters() {
                const box = document.getElementById('kbFilters');
                const counts = {};
                KB.forEach(e => {
                    const k = e.category || CATEGORY_DEFAULT;
                    counts[k] = (counts[k] || 0) + 1;
                });
                const keys = Object.keys(CATEGORIES).filter(k => counts[k]);
                Object.keys(counts).filter(k => !CATEGORIES[k]).forEach(k => keys.push(k));

                if (keys.length < 2) {
                    box.hidden = true;
                    kbFilter = '';
                    return;
                }
                if (kbFilter && !counts[kbFilter]) kbFilter = '';

                const chip = (k, label, n) =>
                    `<button type="button" class="chip ${kbFilter === k ? 'on' : ''}" data-cat="${escAttr(k)}">${escHtml(label)}<span class="n">${n}</span></button>`;
                box.innerHTML = chip('', 'Semua', KB.length) + keys.map(k => chip(k, catLabel(k), counts[k])).join('');
                box.hidden = false;
            }

            /* Status ekstraksi — dokumen besar/hasil pindai diproses di antrean,
               jadi entri bisa terlihat sebelum isinya siap. */
            const STATUS = {
                queued: {
                    label: 'Antre',
                    cls: 'st-wait'
                },
                processing: {
                    label: 'Diproses',
                    cls: 'st-run'
                },
                failed: {
                    label: 'Gagal',
                    cls: 'st-fail'
                },
            };

            const isPending = e => e.status === 'queued' || e.status === 'processing';

            function statusBadge(e) {
                const s = STATUS[e.status];
                return s ? `<span class="badge ${s.cls}">${s.label}</span>` : '';
            }

            function skeleton(rows = 3) {
                return '<div>' + Array.from({
                        length: rows
                    },
                    () => '<div class="skel skel-row"></div>').join('') + '</div>';
            }

            function renderKB() {
                const list = document.getElementById('kbList');
                renderFilters();
                if (!KB.length) {
                    list.innerHTML =
                        '<div class="empty">Belum ada informasi tersimpan.<br>Unggah dokumen di atas atau tambah manual — bot hanya menjawab dari yang tercantum di sini.</div>';
                    return;
                }

                // data-idx tetap menunjuk ke posisi di KB, bukan posisi setelah
                // disaring — saveEntry/delEntry membaca KB[idx].
                const rows = KB.map((e, i) => ({ e, i }))
                    .filter(({ e }) => !kbFilter || (e.category || CATEGORY_DEFAULT) === kbFilter);

                if (!rows.length) {
                    list.innerHTML = '<div class="empty">Tidak ada entri pada kategori ini.</div>';
                    return;
                }

                list.innerHTML = rows.map(({ e, i }) => `
            <div class="kb" data-idx="${i}">
              <div class="kb-head">
                ${badge(e.source || 'manual')}
                ${statusBadge(e)}
                <select class="in kb-cat" aria-label="Kategori" title="Kategori — tersimpan bersama tombol Simpan" ${isPending(e) ? 'disabled' : ''}>${catOptions(e)}</select>
                <input class="in kb-title" value="${escAttr(e.title || '')}" placeholder="Judul informasi">
                <button class="del kb-del" title="Hapus" aria-label="Hapus informasi">&#10005;</button>
              </div>
              ${e.source === 'document' ? `<div class="muted small kb-meta">${escHtml(e.file_name || '')} · ${(e.content || '').length} karakter</div>` : ''}
              ${e.status_message ? `<div class="small kb-note ${e.status === 'failed' ? 'bad' : ''}">${escHtml(e.status_message)}</div>` : ''}
              ${isPending(e)
                  ? `<div class="proc"><span class="spin"></span>Teks sedang diambil dari berkas — daftar ini menyegarkan sendiri.</div>`
                  : `<textarea class="in kb-content" rows="${e.source === 'document' ? 4 : 3}" placeholder="${e.status === 'failed' ? 'Ekstraksi gagal — tempel teksnya di sini bila ingin tetap dipakai…' : 'Isi informasi…'}">${escHtml(e.content || '')}</textarea>
                     <div class="row end"><button class="btn sm kb-save">Simpan</button></div>`}
            </div>`).join('');
            }

            async function saveEntry(idx, card, btn) {
                const e = KB[idx];
                const payload = {
                    title: card.querySelector('.kb-title').value.trim(),
                    content: card.querySelector('.kb-content').value,
                    is_active: true,
                    // '' (Otomatis) hanya ada pada entri baru: server menebaknya.
                    category: card.querySelector('.kb-cat').value,
                };
                await busy(btn, 'Menyimpan…', async () => {
                    try {
                        if (e.id) await api(`${base}/knowledge/${e.id}`, {
                            method: 'PUT',
                            headers: J,
                            body: JSON.stringify(payload)
                        });
                        else await api(`${base}/knowledge`, {
                            method: 'POST',
                            headers: J,
                            body: JSON.stringify(payload)
                        });
                        await loadKnowledge();
                        toast('Informasi tersimpan');
                    } catch (err) {
                        toast('Gagal menyimpan: ' + shorten(err.message), false);
                    }
                });
            }

            async function delEntry(idx) {
                const e = KB[idx];
                if (!e.id) {
                    KB.splice(idx, 1);
                    renderKB();
                    return;
                }
                if (!confirm('Hapus informasi ini?')) return;
                try {
                    await api(`${base}/knowledge/${e.id}`, {
                        method: 'DELETE',
                        headers: {
                            'X-CSRF-TOKEN': CSRF,
                            ...ACCEPT
                        }
                    });
                    await loadKnowledge();
                    toast('Dihapus');
                } catch (err) {
                    toast('Gagal menghapus: ' + shorten(err.message), false);
                }
            }

            // ---- Masa berlaku untuk unggahan berikutnya ----
            const UPLOAD_META = {
                nomor_dokumen: 'um_nomor',
                versi: 'um_versi',
                berlaku_sejak: 'um_sejak',
                berlaku_sampai: 'um_sampai',
                status: 'um_status'
            };

            function readUploadMeta() {
                const meta = {};
                Object.entries(UPLOAD_META).forEach(([k, id]) => meta[k] = document.getElementById(id).value.trim());
                return meta;
            }

            /* Terisi = ada bidang selain status bawaan "aktif". */
            const hasUploadMeta = m => Object.entries(m).some(([k, v]) => v && !(k === 'status' && v === 'aktif'));

            function clearUploadMeta() {
                Object.entries(UPLOAD_META).forEach(([k, id]) =>
                    document.getElementById(id).value = k === 'status' ? 'aktif' : '');
                document.getElementById('uploadMeta').open = false;
            }

            /* Detail dokumen milik SATU berkas: dua berkas berbeda tidak mungkin
               bernomor dan bermasa berlaku sama. Unggahan banyak berkas dengan
               detail terisi ditolak, alih-alih detailnya diam-diam disalin ke
               semuanya. Detail dikosongkan setelah unggahan berhasil saja —
               bila gagal (mis. tanggal keliru), admin tidak perlu mengetik ulang. */
            function uploadFiles(files) {
                const list = [...files];
                if (!list.length) return;
                const meta = readUploadMeta();
                if (list.length > 1 && hasUploadMeta(meta)) {
                    toast('Detail dokumen hanya untuk satu berkas — unggah berkasnya satu per satu.', false);
                    return;
                }
                list.forEach(f => uploadDoc(f, meta).then(ok => {
                    if (ok && hasUploadMeta(meta)) clearUploadMeta();
                }));
            }

            async function uploadDoc(file, meta = {}) {
                const fd = new FormData();
                fd.append('file', file);
                const category = document.getElementById('uploadCategory').value;
                if (category) fd.append('category', category);
                Object.entries(meta).forEach(([k, v]) => {
                    if (v) fd.append(k, v);
                });
                toast('Mengunggah ' + file.name + '…');
                try {
                    const res = await fetch(`${base}/documents`, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': CSRF,
                            ...ACCEPT
                        },
                        body: fd
                    });
                    if (!res.ok) {
                        let m = res.status;
                        try {
                            const j = await res.json();
                            m = (j.errors ? Object.values(j.errors)[0]?.[0] : null) || j.message || m;
                        } catch (e) {}
                        throw new Error(m);
                    }
                    await loadKnowledge();
                    loadDocuments();
                    // Ekstraksi (dan OCR) berjalan di antrean — hasilnya menyusul.
                    toast(`${file.name} diantrekan · teksnya diambil di latar belakang`);
                    watchStatuses();
                    return true;
                } catch (err) {
                    toast('Gagal unggah: ' + shorten(err.message), false);
                    return false;
                }
            }

            // ---- Dokumen & masa berlaku ----
            // Satu berkas unggahan = satu dokumen. Yang tidak berlaku (kedaluwarsa,
            // digantikan, belum mulai, draf) tidak dipakai bot; entrinya tetap ada.
            let DOCS = [];
            const DOC_STATE = {
                aktif: {
                    label: 'Aktif',
                    cls: 'doc-aktif'
                },
                segera_berakhir: {
                    label: 'Segera berakhir',
                    cls: 'doc-soon'
                },
                belum_berlaku: {
                    label: 'Belum berlaku',
                    cls: 'doc-future'
                },
                kedaluwarsa: {
                    label: 'Kedaluwarsa',
                    cls: 'doc-exp'
                },
                draf: {
                    label: 'Draf',
                    cls: 'doc-draf'
                },
            };
            const DOC_STATUS_LABEL = {
                aktif: 'Aktif',
                draf: 'Draf',
                kedaluwarsa: 'Kedaluwarsa'
            };
            const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

            /* "2026-01-01" → "1 Jan 2026". Dibaca sebagai teks, bukan Date(),
               supaya zona waktu peramban tidak menggeser harinya. */
            function tgl(s) {
                if (!s) return '';
                const [y, m, d] = s.split('-').map(Number);
                return `${d} ${BULAN[m - 1]} ${y}`;
            }

            function docPeriod(d) {
                if (d.berlaku_sejak && d.berlaku_sampai) return `Berlaku ${tgl(d.berlaku_sejak)} – ${tgl(d.berlaku_sampai)}`;
                if (d.berlaku_sejak) return `Berlaku sejak ${tgl(d.berlaku_sejak)}`;
                if (d.berlaku_sampai) return `Berlaku sampai ${tgl(d.berlaku_sampai)}`;
                return 'Masa berlaku belum diisi';
            }

            async function loadDocuments() {
                try {
                    DOCS = (await api(`${base}/documents`, {
                        headers: ACCEPT
                    })).documents;
                    renderDocs();
                } catch (e) {
                    toast('Gagal memuat dokumen: ' + shorten(e.message), false);
                }
            }

            function renderDocs() {
                const el = document.getElementById('docList');
                if (!DOCS.length) {
                    el.innerHTML =
                        '<div class="empty">Belum ada dokumen. Setiap berkas yang diunggah di Basis Pengetahuan menjadi satu dokumen di sini.</div>';
                    return;
                }
                el.innerHTML = DOCS.map(d => {
                    const st = DOC_STATE[d.state] ?? DOC_STATE.aktif;
                    const meta = [d.nomor_dokumen, d.versi ? `Versi ${d.versi}` : '', docPeriod(d), `${d.entries} entri`]
                        .filter(Boolean).map(escHtml).join(' · ');
                    return `
            <div class="doc" data-id="${d.id}">
              <div class="doc-head">
                <span class="badge ${st.cls}">${st.label}</span>
                <span class="doc-name">${escHtml(d.nama)}</span>
              </div>
              <div class="muted small doc-meta">${meta}</div>
              ${docReplacementNote(d)}
              <div class="row doc-actions">
                <button class="btn sm outline doc-edit">Ubah</button>
                ${d.status !== 'kedaluwarsa' ? '<button class="btn sm outline doc-supersede">Tandai digantikan…</button>' : ''}
              </div>
              <div class="doc-panel" hidden></div>
            </div>`;
                }).join('');
            }

            /* Penggantian yang dijadwalkan (pengganti baru berlaku kelak) belum
               membuat dokumen ini kedaluwarsa — bot masih memakainya sampai
               tanggal berlakunya habis. */
            function docReplacementNote(d) {
                if (!d.digantikan_oleh) return '';
                const name = `<b>${escHtml(d.digantikan_oleh.nama)}</b>`;
                return d.status === 'kedaluwarsa' ?
                    `<div class="small doc-note">Digantikan oleh ${name}</div>` :
                    `<div class="small doc-note">Akan digantikan oleh ${name} — masih dipakai bot${d.berlaku_sampai ? ' sampai ' + tgl(d.berlaku_sampai) : ''}</div>`;
            }

            function docEditForm(d) {
                return `
              <div class="meta-grid">
                <div class="span2"><label class="lbl">Nama dokumen</label>
                  <input class="in de-nama" value="${escAttr(d.nama)}"></div>
                <div><label class="lbl">Nomor dokumen</label>
                  <input class="in de-nomor" value="${escAttr(d.nomor_dokumen ?? '')}"></div>
                <div><label class="lbl">Versi</label>
                  <input class="in de-versi" value="${escAttr(d.versi ?? '')}"></div>
                <div><label class="lbl">Berlaku sejak</label>
                  <input type="date" class="in de-sejak" value="${escAttr(d.berlaku_sejak ?? '')}"></div>
                <div><label class="lbl">Berlaku sampai</label>
                  <input type="date" class="in de-sampai" value="${escAttr(d.berlaku_sampai ?? '')}"></div>
                <div class="span2"><label class="lbl">Status</label>
                  <select class="in de-status">${Object.entries(DOC_STATUS_LABEL).map(([v, l]) =>
                      `<option value="${v}" ${v === d.status ? 'selected' : ''}>${l}</option>`).join('')}</select></div>
              </div>
              <div class="row end"><button class="btn sm outline doc-cancel">Batal</button><button class="btn sm doc-save">Simpan</button></div>`;
            }

            function docSupersedeForm(d) {
                // Pengganti harus bisa dipakai bot, sekarang atau kelak.
                const options = DOCS.filter(x => x.id !== d.id && !['kedaluwarsa', 'draf'].includes(x.state));
                if (!options.length) {
                    return `<div class="small muted">Belum ada dokumen lain yang masih berlaku untuk dijadikan pengganti — unggah revisinya lebih dulu.</div>
              <div class="row end"><button class="btn sm outline doc-cancel">Tutup</button></div>`;
                }
                return `
              <label class="lbl">Digantikan oleh</label>
              <select class="in ds-replacement">${options.map(x =>
                  `<option value="${x.id}">${escHtml(x.nama)}${x.berlaku_sejak ? ' — berlaku sejak ' + tgl(x.berlaku_sejak) : ''}</option>`).join('')}</select>
              <p class="small muted doc-warn">Dokumen ini <b>tidak dipakai bot lagi</b> begitu penggantinya berlaku — seketika bila pengganti sudah berlaku, atau sehari sebelum tanggal mulainya bila belum. Entrinya tetap tersimpan untuk pertanyaan historis dan audit.</p>
              <div class="row end"><button class="btn sm outline doc-cancel">Batal</button><button class="btn sm doc-confirm">Tandai digantikan</button></div>`;
            }

            async function docSave(d, panel, btn) {
                const v = sel => panel.querySelector(sel).value.trim();
                const payload = {
                    nama: v('.de-nama'),
                    nomor_dokumen: v('.de-nomor'),
                    versi: v('.de-versi'),
                    berlaku_sejak: v('.de-sejak'),
                    berlaku_sampai: v('.de-sampai'),
                    status: v('.de-status'),
                };
                await busy(btn, 'Menyimpan…', async () => {
                    try {
                        await api(`${base}/documents/${d.id}`, {
                            method: 'PUT',
                            headers: J,
                            body: JSON.stringify(payload)
                        });
                        await loadDocuments();
                        toast('Dokumen tersimpan');
                    } catch (err) {
                        toast('Gagal menyimpan: ' + shorten(err.message), false);
                    }
                });
            }

            async function docSupersede(d, panel, btn) {
                const replacement = +panel.querySelector('.ds-replacement').value;
                await busy(btn, 'Memproses…', async () => {
                    try {
                        await api(`${base}/documents/${d.id}/supersede`, {
                            method: 'POST',
                            headers: J,
                            body: JSON.stringify({
                                replacement_id: replacement
                            })
                        });
                        await loadDocuments();
                        toast(`${d.nama} ditandai digantikan`);
                    } catch (err) {
                        toast('Gagal: ' + shorten(err.message), false);
                    }
                });
            }

            // ---- Pemantauan status ekstraksi ----
            // Entri hasil unggahan tidak langsung berisi: PDF pindai harus
            // dirasterkan lalu di-OCR halaman per halaman. Selama masih ada yang
            // berjalan, statusnya ditanyakan berkala sampai selesai/gagal.
            let statusTimer = null;

            function stopWatching() {
                clearInterval(statusTimer);
                statusTimer = null;
            }

            /* Antrean macet: pekerjaan menumpuk tetapi tidak ada pekerja yang
               mengambilnya. Tanpa pemberitahuan ini, dokumen tampil "Antre"
               tanpa batas dan admin tidak punya petunjuk apa pun. */
            function renderQueueWarning(q) {
                const box = document.getElementById('queueWarning');
                if (!box) return;

                if (!q || !q.stalled) {
                    box.hidden = true;
                    return;
                }

                const menit = Math.max(1, Math.round((q.oldest_seconds || 0) / 60));

                // Pekerja antrean dinyalakan sendiri oleh aplikasi. Kalau
                // pekerjaan tetap menumpuk, berarti proses itu gagal berjalan —
                // barulah admin perlu turun tangan.
                box.innerHTML = q.auto_worker
                    ? `<strong>Pemrosesan tertahan.</strong> ${q.pending} dokumen menunggu ` +
                      `(terlama ${menit} menit). Pekerja antrean seharusnya menyala sendiri; ` +
                      `karena belum jalan juga, periksa <code>storage/logs/laravel.log</code> ` +
                      `atau jalankan <code>php artisan queue:work</code> secara manual.`
                    : `<strong>Antrean tidak berjalan.</strong> ${q.pending} dokumen menunggu ` +
                      `(terlama ${menit} menit) dan pekerja otomatis dimatikan ` +
                      `(<code>CHATBOT_AUTO_WORKER=false</code>). Pastikan supervisor/systemd ` +
                      `menjalankan <code>php artisan queue:work</code>.`;
                box.hidden = false;
            }

            function watchStatuses() {
                if (statusTimer) return;
                statusTimer = setInterval(pollStatuses, 3000);
            }

            async function pollStatuses() {
                let rows;
                try {
                    const res = await api(`${base}/documents/status`, {
                        headers: ACCEPT
                    });
                    rows = res.documents;
                    renderQueueWarning(res.queue);
                } catch (e) {
                    // Jangan membanjiri admin dengan galat jaringan berulang.
                    stopWatching();
                    return;
                }

                const known = new Map(KB.map(e => [e.id, e.status]));
                const settled = rows.filter(r => known.has(r.id) && known.get(r.id) !== r.status &&
                    !['queued', 'processing'].includes(r.status));

                if (settled.length) {
                    await loadKnowledge();
                    loadDocuments();
                    settled.forEach(r => {
                        const name = r.file_name || r.title;
                        if (r.status === 'failed') toast(`${name}: ${shorten(r.status_message || 'ekstraksi gagal')}`, false);
                        else toast(`${name} selesai diproses · ${r.char_count ?? 0} karakter`);
                    });
                } else if (rows.some(r => known.has(r.id) && known.get(r.id) !== r.status)) {
                    // Perpindahan antre → diproses: cukup perbarui lencananya.
                    await loadKnowledge();
                }

                if (!KB.some(isPending)) stopWatching();
            }

            // ---- Pratinjau ----
            async function preview(ev) {
                const out = document.getElementById('pvOut');
                await busy(ev.currentTarget, 'Memuat…', async () => {
                    try {
                        const r = await api(`${base}/preview`, {
                            headers: ACCEPT
                        });
                        out.textContent = r.prompt;
                        out.classList.remove('idle');
                    } catch (err) {
                        out.textContent = 'Gagal memuat pratinjau: ' + shorten(err.message);
                        out.classList.add('idle');
                    }
                });
            }

            // ---- Wiring ----
            document.getElementById('saveSettings').addEventListener('click', saveSettings);

            // Ctrl/Cmd+S menyimpan pengaturan — kebiasaan yang diharapkan di konsol
            // yang banyak diisi dengan mengetik.
            addEventListener('keydown', e => {
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                    e.preventDefault();
                    document.getElementById('saveSettings').click();
                }
            });
            document.getElementById('docList').addEventListener('click', async e => {
                const card = e.target.closest('.doc');
                if (!card) return;
                const d = DOCS.find(x => x.id === +card.dataset.id);
                if (!d) return;
                const panel = card.querySelector('.doc-panel');
                if (e.target.classList.contains('doc-edit')) {
                    panel.innerHTML = docEditForm(d);
                    panel.hidden = false;
                }
                if (e.target.classList.contains('doc-supersede')) {
                    panel.innerHTML = docSupersedeForm(d);
                    panel.hidden = false;
                }
                if (e.target.classList.contains('doc-cancel')) {
                    panel.hidden = true;
                    panel.innerHTML = '';
                }
                if (e.target.classList.contains('doc-save')) await docSave(d, panel, e.target);
                if (e.target.classList.contains('doc-confirm')) await docSupersede(d, panel, e.target);
            });
            document.getElementById('kbFilters').addEventListener('click', e => {
                const chip = e.target.closest('.chip');
                if (!chip) return;
                kbFilter = chip.dataset.cat;
                renderKB();
            });
            document.getElementById('addManual').addEventListener('click', () => {
                // Entri baru selalu terlihat: saringan dilepas dulu.
                kbFilter = '';
                KB.push({
                    id: null,
                    title: '',
                    content: '',
                    source: 'manual',
                    category: ''
                });
                renderKB();
                const last = document.querySelector('#kbList .kb:last-child .kb-title');
                if (last) last.focus({
                    preventScroll: false
                });
            });
            document.getElementById('kbList').addEventListener('click', e => {
                const card = e.target.closest('.kb');
                if (!card) return;
                const idx = +card.dataset.idx;
                if (e.target.classList.contains('kb-save')) saveEntry(idx, card, e.target);
                if (e.target.classList.contains('kb-del')) delEntry(idx);
            });

            const fileInput = document.getElementById('fileInput');
            const dropzone = document.getElementById('dropzone');
            dropzone.addEventListener('click', () => fileInput.click());
            dropzone.addEventListener('keydown', e => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    fileInput.click();
                }
            });
            dropzone.addEventListener('dragover', e => {
                e.preventDefault();
                dropzone.classList.add('over');
            });
            dropzone.addEventListener('dragleave', () => dropzone.classList.remove('over'));
            dropzone.addEventListener('drop', e => {
                e.preventDefault();
                dropzone.classList.remove('over');
                uploadFiles(e.dataTransfer.files);
            });
            fileInput.addEventListener('change', e => {
                uploadFiles(e.target.files);
                e.target.value = '';
            });
            document.getElementById('pvBtn').addEventListener('click', preview);

            document.getElementById('kbList').innerHTML = skeleton();
            loadSettings();
            loadKnowledge();
            loadDocuments();

            // Sekali saat konsol dibuka: kalau antrean sedang macet, admin
            // langsung tahu — tanpa menunggu ada dokumen tertahan lebih dulu.
            pollStatuses();
    </script>
@endpush
