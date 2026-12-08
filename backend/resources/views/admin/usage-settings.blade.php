{{-- Pengaturan biaya — route: GET /admin/chatbot/usage/pengaturan (auth + can:manage-chatbot).
     Struktur organisasi biaya, pemetaan unit kerja, tarif berversi, kurs, dan
     anggaran. Setiap perubahan tercatat di jejak audit. --}}
@extends('layouts.app')

@use('App\Services\Usage\UsageFormat', 'F')
@use('App\Services\Usage\Money')
@use('App\Models\ChatbotTenant')
@use('App\Models\ChatbotModelPrice')
@use('App\Models\ChatbotTenantBudget')

@section('head')
    <meta name="theme-color" content="#0A2A55">
@endsection

@section('title', 'Pengaturan Biaya — Ethoz Chat')
@section('body-class', 'page-monitor page-usage')

@section('content')
    @include('admin.usage._topbar', ['sub' => 'Pengaturan biaya'])

    <div class="wrap">
        @include('admin.usage._back', ['href' => route('admin.usage.index')])

        @include('admin.usage._flash')

        <nav class="u-row u-toc" aria-label="Bagian pengaturan">
            <a class="chip" href="#struktur">Struktur organisasi</a>
            <a class="chip" href="#pemetaan">Pemetaan unit kerja</a>
            <a class="chip" href="#tarif">Tarif model</a>
            <a class="chip" href="#kurs">Kurs</a>
            <a class="chip" href="#anggaran">Anggaran</a>
        </nav>

        {{-- ── Struktur organisasi ──────────────────────────────── --}}
        <section class="card" id="struktur">
            <h2>Struktur Organisasi</h2>
            <p class="desc">Dua tingkat saja: <b>Group</b>, lalu <b>Department</b> di bawahnya — biaya Department ikut terhitung di
                Group-nya. Memindahkan Department ke Group lain hanya berlaku untuk pertanyaan berikutnya; riwayatnya tetap di Group
                lama. Unit yang belum pernah tercatat biaya bisa dihapus. Impor sekaligus dengan
                <code>php artisan chatbot:import-tenants berkas.csv</code>.</p>

            <div class="tablewrap">
                <table>
                    <thead><tr><th>Unit</th><th>Kode</th><th>Tipe</th><th class="num">Pemetaan</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($tenants as $tenant)
                            <tr>
                                <td class="u-name" style="--depth: {{ $tenant->depth() }}">
                                    @if ($tenant->isGroup())
                                        <strong>{{ $tenant->nama }}</strong>
                                    @else
                                        {{ $tenant->nama }}
                                    @endif
                                </td>
                                <td><code>{{ $tenant->kode }}</code></td>
                                <td>{{ $tenant->isSystem() ? 'Sistem' : $tenant->typeLabel() }}</td>
                                <td class="num">{{ $tenant->aliases_count }}</td>
                                <td>{!! $tenant->is_active ? '<span class="pill ok">aktif</span>' : '<span class="pill gap">nonaktif</span>' !!}</td>
                                <td class="u-act">
                                    {{-- Aturan lengkapnya di ChatbotTenant::deletionBlocker(); ini hanya penandanya. --}}
                                    @unless ($tenant->isSystem())
                                        @if ($tenant->children_count > 0)
                                            <span class="muted small" title="Pindahkan Department-nya ke Group lain atau hapus dulu.">Ada Department di bawahnya</span>
                                        @elseif (isset($withHistory[$tenant->id]))
                                            <span class="muted small" title="Riwayat biaya harus tetap utuh. Nonaktifkan saja bila unit ini tidak dipakai lagi.">Ada riwayat biaya</span>
                                        @else
                                            @php
                                                $confirm = "Hapus {$tenant->typeLabel()} {$tenant->nama} ({$tenant->kode})?";

                                                if ($tenant->aliases_count > 0) {
                                                    $confirm .= " {$tenant->aliases_count} pemetaan unit kerjanya ikut dihapus, jadi pegawainya tercatat di Belum Terpetakan sampai dipetakan ulang.";
                                                }
                                            @endphp
                                            @include('admin.usage._delete', [
                                                'action' => route('admin.usage.tenants.destroy', $tenant),
                                                'confirm' => $confirm,
                                                'label' => "Hapus {$tenant->typeLabel()} {$tenant->nama}",
                                            ])
                                        @endif
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="cols u-forms">
                {{-- old() hanya milik formulir ini bila kodenya ikut terkirim — formulir ubah tidak punya kode. --}}
                @php($adding = old('kode') !== null)
                <form method="POST" action="{{ route('admin.usage.tenants.store') }}" class="u-stack" data-level-form>
                    @csrf
                    <h3 class="u-subhead">Tambah Group atau Department</h3>
                    @include('admin.usage._level-fields', [
                        'tipe' => $adding ? old('tipe', ChatbotTenant::GROUP) : ChatbotTenant::GROUP,
                        'parent' => $adding ? old('parent_id') : null,
                    ])
                    <label class="u-field">Kode <input name="kode" required maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9._\-]*" placeholder="mis. FIN" value="{{ old('kode') }}"></label>
                    <label class="u-field">Nama <input name="nama" required maxlength="150" placeholder="mis. Finance & Accounting" value="{{ $adding ? old('nama') : '' }}"></label>
                    <button class="btn" type="submit">Tambah</button>
                </form>

                <form method="POST" class="u-stack" id="ubah-tenant" data-level-form
                    action="{{ $orgTenants->isEmpty() ? '#' : route('admin.usage.tenants.update', $orgTenants->first()) }}"
                    data-action-template="{{ route('admin.usage.tenants.update', 0) }}">
                    @csrf
                    @method('PUT')
                    <h3 class="u-subhead">Ubah atau pindahkan</h3>
                    @if ($orgTenants->isEmpty())
                        <p class="muted small">Belum ada Group atau Department.</p>
                    @else
                        @php($first = $orgTenants->first())
                        <label class="u-field">Unit
                            <select data-tenant-picker>
                                @foreach ($orgTenants as $tenant)
                                    <option value="{{ $tenant->id }}" data-nama="{{ $tenant->nama }}" data-tipe="{{ $tenant->tipe }}"
                                        data-parent="{{ $tenant->parent_id }}" data-active="{{ $tenant->is_active ? 1 : 0 }}">
                                        {{ str_repeat('— ', $tenant->depth()) }}{{ $tenant->nama }} ({{ $tenant->kode }})
                                    </option>
                                @endforeach
                            </select>
                        </label>
                        @include('admin.usage._level-fields', ['tipe' => $first->tipe, 'parent' => $first->parent_id])
                        <label class="u-field">Nama <input name="nama" required maxlength="150" value="{{ $first->nama }}"></label>
                        <label class="u-check"><input type="checkbox" name="is_active" value="1" @checked($first->is_active)> Aktif</label>
                        <button class="btn" type="submit">Simpan</button>
                    @endif
                </form>
            </div>
        </section>

        {{-- ── Pemetaan unit kerja ──────────────────────────────── --}}
        <section class="card" id="pemetaan">
            <h2>Pemetaan Unit Kerja</h2>
            <p class="desc">Setiap ejaan unit kerja dari data HC dipetakan ke satu unit organisasi — “Finance &amp; Accounting” dan
                “Finance and Accounting” cukup dua pemetaan ke unit yang sama. Huruf besar-kecil tidak dibedakan. Daftar lengkap yang
                belum terpetakan: <code>php artisan chatbot:usage-unmapped</code>.</p>

            @if ($unmapped !== [])
                <h3 class="u-subhead">Belum terpetakan ({{ count($unmapped) }})</h3>
                <div class="u-quality">
                    @foreach (array_slice($unmapped, 0, 30) as $item)
                        <form method="POST" action="{{ route('admin.usage.aliases.store') }}" class="gap-item u-inline">
                            @csrf
                            <input type="hidden" name="unit_kerja_value" value="{{ $item['value'] }}">
                            <span><strong>{{ $item['value'] }}</strong> <span class="muted small">{{ F::number($item['employees']) }} pegawai</span></span>
                            <select name="tenant_id" required aria-label="Unit untuk {{ $item['value'] }}">
                                <option value="">Pilih unit…</option>
                                @foreach ($orgTenants as $tenant)
                                    <option value="{{ $tenant->id }}">{{ str_repeat('— ', $tenant->depth()) }}{{ $tenant->nama }}</option>
                                @endforeach
                            </select>
                            <button class="btn btn-sm" type="submit">Petakan</button>
                        </form>
                    @endforeach
                </div>
            @endif

            <form method="POST" action="{{ route('admin.usage.aliases.store') }}" class="u-inline u-row">
                @csrf
                <label class="u-field">Unit kerja (ejaan di data HC) <input name="unit_kerja_value" required maxlength="255" value="{{ old('unit_kerja_value') }}"></label>
                <label class="u-field">Unit organisasi
                    <select name="tenant_id" required>
                        <option value="">Pilih unit…</option>
                        @foreach ($orgTenants as $tenant)
                            <option value="{{ $tenant->id }}">{{ str_repeat('— ', $tenant->depth()) }}{{ $tenant->nama }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="btn" type="submit">Tambah pemetaan</button>
            </form>

            @if ($aliases->isNotEmpty())
                <div class="tablewrap">
                    <table>
                        <thead><tr><th>Unit kerja</th><th>Unit organisasi</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($aliases as $alias)
                                <tr>
                                    <td>{{ $alias->unit_kerja_value }}</td>
                                    <td>{{ $alias->tenant?->nama }} <span class="muted small">{{ $alias->tenant?->kode }}</span></td>
                                    <td>
                                        @include('admin.usage._delete', [
                                            'action' => route('admin.usage.aliases.destroy', $alias),
                                            'confirm' => 'Hapus pemetaan ini? Pertanyaan berikutnya tercatat di Belum Terpetakan; riwayatnya tidak berubah.',
                                            'label' => "Hapus pemetaan {$alias->unit_kerja_value}",
                                        ])
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        {{-- ── Tarif ────────────────────────────────────────────── --}}
        <section class="card" id="tarif">
            <h2>Tarif Model</h2>
            <p class="desc">Dalam US$ per 1 juta token. Perubahan harga ditambahkan sebagai versi baru dengan tanggal berlaku
                (pukul 00.00 UTC); biaya sebelum tanggal itu tetap memakai tarif lama. Versi yang sudah dipakai terkunci. Sumber
                resmi: <a href="https://platform.claude.com/docs/en/about-claude/pricing" target="_blank" rel="noopener">halaman harga Anthropic</a>.</p>

            @forelse ($prices as $model => $versions)
                <h3 class="u-subhead"><code>{{ $model }}</code></h3>
                <div class="tablewrap">
                    <table class="u-rates">
                        <thead>
                            <tr>
                                <th>Berlaku sejak</th>
                                @foreach (ChatbotModelPrice::RATES as $label)<th class="num">{{ $label }}</th>@endforeach
                                <th>Harga berjenjang</th><th>Sumber</th><th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($versions as $price)
                                <tr>
                                    <td>{{ F::date($price->effective_from) }}</td>
                                    @foreach (array_keys(ChatbotModelPrice::RATES) as $column)
                                        <td class="num">{{ Money::format(Money::of($price->{$column}, 6), 3) }}</td>
                                    @endforeach
                                    <td class="small">
                                        @if ($price->hasTier())
                                            prompt &gt; {{ F::number($price->tier_threshold_tokens) }} token:
                                            {{ Money::format(Money::of($price->tier_input_per_mtok, 6), 3) }} / {{ Money::format(Money::of($price->tier_output_per_mtok, 6), 3) }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="muted small">{{ $price->source }}</td>
                                    <td>
                                        @if (isset($referenced[$price->id]))
                                            <span class="pill ok" title="Sudah dipakai untuk menghitung biaya">terkunci</span>
                                        @else
                                            @include('admin.usage._delete', [
                                                'action' => route('admin.usage.prices.destroy', $price),
                                                'confirm' => 'Hapus versi tarif yang belum pernah dipakai ini?',
                                                'label' => "Hapus tarif {$price->model} sejak ".F::date($price->effective_from),
                                            ])
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @empty
                <div class="empty">Belum ada tarif. Semua panggilan tercatat dengan biaya 0.</div>
            @endforelse

            <form method="POST" action="{{ route('admin.usage.prices.store') }}" class="u-stack u-price-form">
                @csrf
                <h3 class="u-subhead">Tambah versi tarif</h3>
                <div class="u-grid">
                    <label class="u-field">Model <input name="model" required maxlength="100" placeholder="mis. claude-sonnet-5" value="{{ old('model') }}"></label>
                    <label class="u-field">Berlaku sejak (00.00 UTC) <input type="date" name="effective_from" required value="{{ old('effective_from') }}"></label>
                    @foreach (ChatbotModelPrice::RATES as $column => $label)
                        <label class="u-field">{{ $label }} <input name="{{ $column }}" required inputmode="decimal" value="{{ old($column) }}"></label>
                    @endforeach
                </div>
                <details class="u-details">
                    <summary>Harga berjenjang menurut panjang prompt (opsional)</summary>
                    <div class="u-grid">
                        <label class="u-field">Ambang (token prompt, termasuk cache) <input name="tier_threshold_tokens" inputmode="numeric" value="{{ old('tier_threshold_tokens') }}"></label>
                        @foreach (ChatbotModelPrice::RATES as $column => $label)
                            <label class="u-field">{{ $label }} di atas ambang <input name="tier_{{ $column }}" inputmode="decimal" value="{{ old('tier_'.$column) }}"></label>
                        @endforeach
                    </div>
                </details>
                <label class="u-field">Sumber <input name="source" maxlength="255" placeholder="URL atau catatan" value="{{ old('source') }}"></label>
                <button class="btn" type="submit">Tambah versi</button>
            </form>
        </section>

        {{-- ── Kurs ─────────────────────────────────────────────── --}}
        <section class="card" id="kurs">
            <h2>Kurs USD→IDR</h2>
            <p class="desc">Biaya disimpan dalam US$; rupiah memakai kurs bulan masing-masing. Bulan tanpa kurs memakai kurs terbaru
                dan ditandai sementara. Kurs bulan yang sudah ditutup terkunci.</p>

            <form method="POST" action="{{ route('admin.usage.fx.store') }}" class="u-inline u-row">
                @csrf
                <label class="u-field">Periode <input type="month" name="periode" required value="{{ old('periode', now()->timezone(config('chatbot.timezone'))->format('Y-m')) }}"></label>
                <label class="u-field">Rp per US$1 <input name="usd_to_idr" required inputmode="decimal" placeholder="mis. 16250" value="{{ old('usd_to_idr') }}"></label>
                <label class="u-field">Sumber <input name="source" maxlength="255" placeholder="mis. JISDOR BI rata-rata" value="{{ old('source') }}"></label>
                <button class="btn" type="submit">Simpan kurs</button>
            </form>

            @if ($rates->isNotEmpty())
                <div class="tablewrap">
                    <table>
                        <thead><tr><th>Periode</th><th class="num">Rp per US$1</th><th>Sumber</th><th>Diubah</th></tr></thead>
                        <tbody>
                            @foreach ($rates as $rate)
                                <tr>
                                    <td>{{ F::periode($rate->periode) }}</td>
                                    <td class="num">{{ Money::format(Money::of($rate->usd_to_idr, 4), 2) }}</td>
                                    <td class="muted small">{{ $rate->source }}</td>
                                    <td class="muted small">{{ F::datetime($rate->updated_at) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        {{-- ── Anggaran ─────────────────────────────────────────── --}}
        <section class="card" id="anggaran">
            <h2>Anggaran {{ F::periode($periode) }}</h2>
            <p class="desc">Anggaran sebuah Group juga mencakup seluruh Department di bawahnya. Peringatan terkirim sekali per ambang per bulan
                ({{ $config['recipients'] > 0 ? $config['recipients'].' penerima' : 'belum ada penerima — atur CHATBOT_BUDGET_ALERT_EMAILS' }}).
                Mode <b>{{ ChatbotTenantBudget::MODES['downgrade'] }}</b> memakai <code>{{ $config['fallback'] ?: '—' }}</code> setelah
                anggaran habis; mode <b>{{ ChatbotTenantBudget::MODES['block'] }}</b> membalas pegawai dengan pesan baku yang mengarahkan
                ke Tim Support HCMS.</p>

            <form method="GET" action="{{ route('admin.usage.settings') }}" class="u-inline u-row">
                <label class="u-field">Lihat periode <input type="month" name="periode" value="{{ $periode }}"></label>
                <button class="btn btn-sm" type="submit">Tampilkan</button>
            </form>

            @if ($budgets->isNotEmpty())
                <div class="tablewrap">
                    <table>
                        <thead><tr><th>Unit</th><th class="num">Batas</th><th>Ambang peringatan</th><th>Setelah habis</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($budgets as $budget)
                                <tr>
                                    <td>{{ $budget->tenant?->nama }} <span class="muted small">{{ $budget->tenant?->kode }}</span></td>
                                    <td class="num">{{ F::money(Money::of($budget->limit_usd, 4), 'USD') }}</td>
                                    <td>{{ implode(', ', array_map(fn ($t) => $t.'%', $budget->thresholds ?? [])) }}</td>
                                    <td>{{ $budget->modeLabel() }}</td>
                                    <td>
                                        @include('admin.usage._delete', [
                                            'action' => route('admin.usage.budgets.destroy', $budget),
                                            'confirm' => 'Hapus anggaran ini?',
                                            'label' => 'Hapus anggaran '.($budget->tenant?->nama ?? ''),
                                        ])
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="empty">Belum ada anggaran untuk {{ F::periode($periode) }}.</div>
            @endif

            <div class="cols u-forms">
                <form method="POST" action="{{ route('admin.usage.budgets.store') }}" class="u-stack">
                    @csrf
                    <h3 class="u-subhead">Atur anggaran</h3>
                    <input type="hidden" name="periode" value="{{ $periode }}">
                    <label class="u-field">Unit
                        <select name="tenant_id" required>
                            @foreach ($tenants as $tenant)
                                <option value="{{ $tenant->id }}">{{ str_repeat('— ', $tenant->depth()) }}{{ $tenant->nama }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="u-field">Batas (US$) <input name="limit_usd" required inputmode="decimal" placeholder="mis. 250" value="{{ old('limit_usd') }}"></label>
                    <label class="u-field">Ambang peringatan (%) <input name="thresholds" required value="{{ old('thresholds', '80,100') }}"></label>
                    <label class="u-field">Setelah anggaran habis
                        <select name="mode">
                            @foreach (ChatbotTenantBudget::MODES as $value => $label)
                                <option value="{{ $value }}" @selected(old('mode', 'alert_only') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="btn" type="submit">Simpan anggaran</button>
                </form>

                <form method="POST" action="{{ route('admin.usage.budgets.copy') }}" class="u-stack">
                    @csrf
                    <h3 class="u-subhead">Salin dari bulan sebelumnya</h3>
                    <input type="hidden" name="periode" value="{{ $periode }}">
                    <p class="muted small">Anggaran yang sudah ada di {{ F::periode($periode) }} tidak ditimpa.</p>
                    <button class="btn" type="submit">Salin anggaran</button>
                </form>
            </div>
        </section>

        <section class="card">
            <h2>Konfigurasi Server</h2>
            <dl class="u-dl">
                <dt>Rekonsiliasi otomatis (ANTHROPIC_ADMIN_KEY)</dt>
                <dd>{!! $config['admin_key'] ? '<span class="pill ok">dikonfigurasi</span>' : '<span class="pill gap">belum dikonfigurasi</span>' !!}</dd>
                <dt>Toleransi selisih</dt><dd>{{ $config['tolerance'] }}%</dd>
                <dt>Penerima peringatan anggaran</dt><dd>{{ $config['recipients'] }}</dd>
                <dt>Admin yang boleh melihat data per pegawai</dt><dd>{{ $config['viewers'] }}</dd>
                <dt>Model cadangan saat anggaran habis</dt><dd><code>{{ $config['fallback'] ?: '—' }}</code></dd>
            </dl>
        </section>
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            // Tipe menentukan isian Group: Group selalu di tingkat teratas, jadi
            // pilihan Group hanya tampil (dan wajib) untuk Department.
            const syncLevel = (form) => {
                const field = form.querySelector('[data-group-field]');
                if (!field || !form.elements.tipe) return;

                const department = form.elements.tipe.value === 'department';
                const select = field.querySelector('select');
                field.hidden = !department;
                select.disabled = !department;
                select.required = department;
            };

            document.querySelectorAll('[data-level-form]').forEach((form) => {
                form.addEventListener('change', (e) => {
                    if (e.target.name === 'tipe') syncLevel(form);
                });
                syncLevel(form);
            });

            // Formulir "Ubah atau pindahkan": pilih unit → isian dan alamat formulir mengikuti.
            const form = document.getElementById('ubah-tenant');
            const picker = form?.querySelector('[data-tenant-picker]');
            if (!picker) return;

            const sync = () => {
                const o = picker.selectedOptions[0];
                form.action = form.dataset.actionTemplate.replace(/0$/, o.value);
                form.elements.nama.value = o.dataset.nama;
                form.elements.tipe.value = o.dataset.tipe;
                form.elements.parent_id.value = o.dataset.parent;
                form.elements.is_active.checked = o.dataset.active === '1';
                syncLevel(form);
            };

            picker.addEventListener('change', sync);
            sync();
        })();
    </script>
@endpush
