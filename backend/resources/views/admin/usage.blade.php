{{-- Biaya Ethoz Chat — resources/views/admin/usage.blade.php
     Route: GET /admin/chatbot/usage (auth + can:manage-chatbot).
     Seluruh angka dihitung server (App\Services\Usage\UsageReport); grafiknya
     batang CSS dan garis SVG inline — tanpa pustaka grafik dan tanpa skrip
     CDN. Warnanya dari token .page-usage di resources/css/app.css, jadi ikut
     berganti di mode gelap.
     Bahasa halaman ini untuk HC: "unit organisasi", "catatan biaya", dan
     "panggilan AI" — bukan istilah teknis tenant/ledger/API. --}}
@extends('layouts.app')

@use('App\Services\Usage\UsageFormat', 'F')
@use('App\Services\Usage\UsagePurpose')
@use('App\Models\ChatbotTenant')

@section('head')
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0A2A55">
@endsection

@section('title', 'Biaya — Ethoz Chat')
@section('body-class', 'page-monitor page-usage')

@php
    $cur = $currency;
    $money = fn (?string $v, bool $precise = false) => $v === null ? '—' : F::money($v, $cur, $precise);
    $singleMonth = $filter->singleMonth();
    $budgetLabel = F::periode($filter->budgetPeriode());
    $scopeName = $filter->tenant?->nama ?? 'seluruh organisasi';
    $dialokasikan = $filter->mode === 'dialokasikan';
    $today = now()->timezone(config('chatbot.timezone'));
    $zone = $today->format('T');
@endphp

@section('content')
    @include('admin.usage._topbar')

    <div class="wrap">
        @include('admin.usage._flash')

        {{-- ── Penyaring ─────────────────────────────────────────── --}}
        <form class="card u-filters" method="GET" action="{{ route('admin.usage.index') }}">
            <label class="u-field">Dari
                <input type="date" name="dari" value="{{ $filter->from->toDateString() }}">
            </label>
            <label class="u-field">Sampai
                <input type="date" name="sampai" value="{{ $filter->to->toDateString() }}">
            </label>
            <label class="u-field u-wide">Unit organisasi
                <select name="tenant">
                    <option value="">Seluruh organisasi</option>
                    @foreach ($tenantOptions as $option)
                        <option value="{{ $option['id'] }}" @selected($filter->tenant?->id === $option['id'])>{{ $option['label'] }}</option>
                    @endforeach
                </select>
            </label>
            <label class="u-field">Model
                <select name="model">
                    <option value="">Semua model</option>
                    @foreach ($modelOptions as $model)
                        <option value="{{ $model }}" @selected($filter->model === $model)>{{ $model }}</option>
                    @endforeach
                </select>
            </label>
            <label class="u-field">Jenis panggilan
                <select name="tujuan">
                    <option value="">Semua jenis</option>
                    @foreach (UsagePurpose::cases() as $purpose)
                        <option value="{{ $purpose->value }}" @selected($filter->purpose === $purpose->value)>{{ $purpose->label() }}</option>
                    @endforeach
                </select>
            </label>
            {{-- Baris bawah: pilihan tampilan, lalu tombol. "Bulan ini" hanya mengganti
                 rentang tanggal — unit, model, dan mata uang yang dipilih tetap. --}}
            <div class="u-filter-bar">
                <fieldset class="u-field">
                    <legend>Mata uang</legend>
                    <div class="u-seg">
                        @foreach (['USD' => 'USD', 'IDR' => 'Rupiah'] as $value => $label)
                            <label><input type="radio" name="mata_uang" value="{{ $value }}" @checked($filter->currency === $value)><span>{{ $label }}</span></label>
                        @endforeach
                    </div>
                </fieldset>
                <fieldset class="u-field">
                    <legend>Biaya bersama</legend>
                    <div class="u-seg">
                        @foreach (\App\Services\Usage\UsageFilter::MODES as $value => $label)
                            <label><input type="radio" name="biaya_bersama" value="{{ $value }}" @checked($filter->mode === $value)><span>{{ $label }}</span></label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="u-actions">
                    <button class="btn" type="submit">Terapkan</button>
                    <a class="btn outline" href="{{ route('admin.usage.index', $filter->query(['dari' => $today->copy()->startOfMonth()->toDateString(), 'sampai' => $today->copy()->endOfMonth()->toDateString()])) }}">Bulan ini</a>
                    <a class="btn outline u-settings" href="{{ route('admin.usage.settings') }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/></svg>
                        Pengaturan
                    </a>
                </div>
            </div>
        </form>

        {{-- ── Catatan keadaan data ─────────────────────────────── --}}
        @if ($closed)
            <div class="u-note">
                <strong>{{ F::periode($closed->periode) }} sudah ditutup</strong> pada {{ F::datetime($closed->closed_at) }}.
                Tabel unit dan total di bawah memakai angka yang dibekukan saat penutupan, termasuk kursnya
                (Rp{{ \App\Services\Usage\Money::format(\App\Services\Usage\Money::of($closed->usd_to_idr, 4), 2) }} per US$1),
                jadi tidak berubah lagi.
            </div>
        @elseif ($period && $period['status'] === 'closed' && $filter->hasCallFilters())
            <div class="u-note warn">Penyaring model atau jenis panggilan sedang aktif, jadi angka dihitung langsung — bukan angka
                yang dibekukan saat periode ditutup.</div>
        @endif

        @if ($currencyFallback)
            <div class="u-note warn">Kurs USD→IDR belum diisi, jadi angka ditampilkan dalam USD. Isi kursnya di
                <a href="{{ route('admin.usage.settings') }}#kurs">Pengaturan</a>.</div>
        @endif

        @foreach ($fx['provisional'] as $periode => $source)
            <div class="u-note warn">
                Angka rupiah {{ F::periode($periode) }} masih <strong>sementara</strong>: kurs bulan itu belum diisi, jadi dipakai
                kurs {{ F::periode($source) }}.
            </div>
        @endforeach

        @if ($quality['stale_days'] !== [])
            <div class="u-note warn">
                Ringkasan harian untuk {{ count($quality['stale_days']) }} hari
                ({{ F::date($quality['stale_days'][0]) }}@if (count($quality['stale_days']) > 1) – {{ F::date(end($quality['stale_days'])) }}@endif)
                belum dibuat, jadi hari itu dibaca langsung dari catatan biaya dan halaman ini sedikit lebih lambat. Jalankan
                <code>php artisan chatbot:usage-rollup --from={{ $quality['stale_days'][0] }}</code>.
            </div>
        @endif

        @if ($quality['unpriced'] !== [])
            <div class="u-note crit">
                Model tanpa tarif:
                @foreach ($quality['unpriced'] as $model)
                    <strong>{{ $model['key'] }}</strong> ({{ F::number($model['unpriced']) }} panggilan)@if (! $loop->last), @endif
                @endforeach
                — panggilannya tercatat dengan biaya 0. <a href="{{ route('admin.usage.settings') }}#tarif">Tambahkan tarifnya</a>.
            </div>
        @endif

        {{-- ── Angka utama ──────────────────────────────────────── --}}
        <div class="tiles">
            <div class="tile">
                <div class="k">Total biaya · {{ $scopeName }}</div>
                <div class="v">{{ $money($headline['cost']) }}</div>
                <div class="n">{{ F::number($headline['calls']) }} panggilan AI
                    @if ($headline['errors'] > 0) · {{ F::number($headline['errors']) }} gagal @endif</div>
            </div>
            <div class="tile">
                <div class="k">Token</div>
                <div class="v">{{ F::compact($headline['tokens']['total']) }}</div>
                <div class="n">masuk {{ F::compact($headline['tokens']['input']) }} · keluar {{ F::compact($headline['tokens']['output']) }} · cache {{ F::compact($headline['tokens']['cache_read'] + $headline['tokens']['cache_write']) }}</div>
            </div>
            <div class="tile">
                <div class="k">Pertanyaan pegawai</div>
                <div class="v">{{ F::number($headline['questions']) }}</div>
                <div class="n">dihitung sekali per pertanyaan, berapa pun panggilan AI-nya</div>
            </div>
            <div class="tile">
                <div class="k">Rata-rata per pertanyaan</div>
                <div class="v">{{ $money($headline['avg'], true) }}</div>
                <div class="n">{{ $dialokasikan ? 'termasuk bagian biaya bersama' : 'tanpa proses latar' }}</div>
            </div>
            <div class="tile">
                <div class="k">p95 per pertanyaan</div>
                <div class="v">{{ $money($headline['p95'], true) }}</div>
                <div class="n">95% pertanyaan biayanya di bawah angka ini</div>
            </div>
            <div class="tile">
                <div class="k">Penghematan cache</div>
                <div class="v">{{ $money($headline['savings']) }}</div>
                <div class="n">dibanding membaca ulang instruksi yang sama tanpa cache</div>
            </div>
        </div>

        {{-- ── Pohon unit organisasi ────────────────────────────── --}}
        <section class="card">
            <h2>Biaya per Unit Organisasi</h2>
            <p class="desc">
                <b>Langsung</b> adalah pemakaian pegawai di unit itu sendiri; <b>Total</b> sebuah Group menambahkan seluruh Department di bawahnya.
                Biaya tercatat di unit tempat pegawai berada saat bertanya, jadi pindah unit atau perubahan struktur tidak menggeser
                riwayatnya. Buka baris dengan ▸ dan urutkan dengan mengeklik judul kolom.
                @if ($dialokasikan)
                    Biaya proses latar ({{ $money($headline['platform']) }}) dibagi ke unit lain sebanding biaya langsungnya pada bulan
                    yang sama.
                @else
                    Biaya proses latar ({{ $money($headline['platform']) }}) tampil di baris Platform / Sistem.
                @endif
            </p>

            @if ($tree['rows'] === [])
                <div class="empty">Belum ada pertanyaan pada rentang ini.</div>
            @else
                <div class="tablewrap">
                    <table class="u-tree" data-tree>
                        <thead>
                            <tr>
                                <th><button type="button" data-sort="name">Unit</button></th>
                                <th class="num"><button type="button" data-sort="direct">Langsung</button></th>
                                <th class="num"><button type="button" data-sort="subtree" aria-sort="descending">Total</button></th>
                                <th class="num"><button type="button" data-sort="share">Porsi</button></th>
                                <th class="num"><button type="button" data-sort="questions">Pertanyaan</button></th>
                                <th class="num"><button type="button" data-sort="cpq">Per pertanyaan</button></th>
                                <th><button type="button" data-sort="budget">Anggaran {{ $budgetLabel }}</button></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tree['rows'] as $row)
                                <tr data-id="{{ $row['id'] }}" data-parent="{{ $row['display_parent'] ?? '' }}"
                                    data-depth="{{ $row['depth'] }}" data-open="{{ $row['depth'] === 0 ? 1 : 0 }}"
                                    data-name="{{ $row['nama'] }}" data-direct="{{ $row['direct'] }}" data-subtree="{{ $row['subtree'] }}"
                                    data-share="{{ $row['share'] ?? 0 }}" data-questions="{{ $row['questions'] }}"
                                    data-cpq="{{ $row['cpq'] ?? 0 }}" data-budget="{{ $row['budget']['pct'] ?? -1 }}"
                                    @if ($row['depth'] > 1) hidden @endif>
                                    <td class="u-name" style="--depth: {{ $row['depth'] }}">
                                        @if ($row['has_children'])
                                            <button type="button" class="u-toggle" data-toggle aria-expanded="{{ $row['depth'] === 0 ? 'true' : 'false' }}"
                                                aria-label="Buka atau tutup {{ $row['nama'] }}">▸</button>
                                        @else
                                            <span class="u-toggle u-toggle--leaf" aria-hidden="true"></span>
                                        @endif
                                        <a href="{{ route('admin.usage.index', $filter->query(['tenant' => $row['id']])) }}">{{ $row['nama'] }}</a>
                                        <span class="muted small">{{ $row['kode'] }} · {{ ChatbotTenant::TYPES[$row['tipe']] ?? ucfirst($row['tipe']) }}</span>
                                    </td>
                                    <td class="num">{{ $money($row['direct']) }}</td>
                                    <td class="num"><strong>{{ $money($row['subtree']) }}</strong></td>
                                    <td class="num">{{ F::pct($row['share']) }}</td>
                                    <td class="num">{{ $row['is_system'] && $row['kode'] === ChatbotTenant::PLATFORM ? '—' : F::number($row['questions']) }}</td>
                                    <td class="num">{{ $money($row['cpq'], true) }}</td>
                                    <td class="u-budget">
                                        @if ($row['budget'])
                                            @php $pct = (float) ($row['budget']['pct'] ?? 0); @endphp
                                            <div>{{ $money($row['budget']['used']) }} / {{ $money($row['budget']['limit']) }}
                                                <span class="muted small">· {{ F::pct($row['budget']['pct'], 0) }}</span></div>
                                            <div class="u-meter" role="img" aria-label="Anggaran terpakai {{ F::pct($row['budget']['pct'], 0) }}">
                                                <i class="{{ $pct >= 100 ? 'over' : ($pct >= 80 ? 'near' : '') }}" style="--meter: {{ min(100, $pct) }}%"></i>
                                            </div>
                                            <div class="muted small">{{ $row['budget']['mode_label'] }}@foreach ($row['budget']['alerts'] as $threshold) · <span class="pill gap">{{ $threshold }}%</span>@endforeach</div>
                                        @else
                                            <span class="muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <th>Total {{ $scopeName }}</th>
                                <th class="num" colspan="2">{{ $money($tree['total']) }}</th>
                                <th class="num">100%</th>
                                <th class="num">{{ F::number($headline['questions']) }}</th>
                                <th class="num">{{ $money($headline['avg'], true) }}</th>
                                <th></th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>

        {{-- ── Tren ─────────────────────────────────────────────── --}}
        <section class="card">
            <h2>Tren Biaya</h2>
            <p class="desc">
                Biaya {{ $trend['daily'] ? 'per hari' : 'per bulan' }} untuk {{ $scopeName }}.
                @if ($trend['daily']) Batang yang lebih redup adalah hari ini dan masih bertambah. @endif
                @if ($dialokasikan) Grafik ini memakai biaya langsung, tanpa pembagian biaya bersama. @endif
            </p>

            {{-- Batang CSS (bukan SVG): ujung data membulat 4px dan tidak
                 terdistorsi di lebar mana pun. Tinggi lewat --bar-height. --}}
            <div class="chart">
                <div class="plot u-plot" role="img"
                    aria-label="Grafik batang biaya {{ $trend['daily'] ? 'harian' : 'bulanan' }} untuk {{ $scopeName }}, puncak {{ $money($trend['max']) }}">
                    @foreach ($trend['buckets'] as $bucket)
                        @php $zero = (float) $bucket['height'] <= 0; @endphp
                        <div class="bar{{ $bucket['live'] ? ' live' : '' }}" data-zero="{{ $zero ? 1 : 0 }}"
                            data-tip="{{ $bucket['label'] }} · {{ $money($bucket['value']) }}{{ $bucket['live'] ? ' · hari ini, masih bertambah' : '' }}">
                            <i style="--bar-height: {{ $zero ? 2 : max(3, (float) $bucket['height']) }}%"></i>
                        </div>
                    @endforeach
                </div>
                <div class="xaxis">
                    <span>{{ $trend['buckets'][0]['label'] ?? '' }}</span>
                    <span>puncak {{ $money($trend['max']) }}</span>
                    <span>{{ end($trend['buckets'])['label'] ?? '' }}</span>
                </div>
            </div>

            <details class="u-details">
                <summary>Lihat sebagai tabel</summary>
                <div class="tablewrap">
                    <table class="u-compact">
                        <thead><tr><th>{{ $trend['daily'] ? 'Tanggal' : 'Bulan' }}</th><th class="num">Biaya</th></tr></thead>
                        <tbody>
                            @foreach ($trend['buckets'] as $bucket)
                                <tr><td>{{ $bucket['label'] }}@if ($bucket['live']) <span class="muted small">(berjalan)</span>@endif</td><td class="num">{{ $money($bucket['value']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>

            @if ($trend['lines'] !== [])
                <h3 class="u-subhead">{{ $filter->tenant ? 'Unit di bawah '.$filter->tenant->nama : 'Unit teratas' }}</h3>
                {{-- Small multiples: satu garis per panel, satu warna — namanya
                     yang membedakan, bukan warnanya. --}}
                <div class="u-multiples">
                    @foreach ($trend['lines'] as $line)
                        @php
                            $n = count($line['points']);
                            $points = collect($line['points'])->map(fn ($v, $i) => round($n > 1 ? $i * 100 / ($n - 1) : 50, 2).','.round(30 - (float) $v * 0.28, 2))->implode(' ');
                        @endphp
                        <a class="u-multiple" href="{{ route('admin.usage.index', $filter->query(['tenant' => $line['id']])) }}">
                            <span class="u-multiple-name">{{ $line['nama'] }}</span>
                            <span class="u-multiple-total">{{ $money($line['total']) }}</span>
                            <svg class="u-spark" viewBox="0 0 100 32" preserveAspectRatio="none" aria-hidden="true">
                                <polyline points="{{ $points }}" />
                            </svg>
                        </a>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- ── Rincian model & jenis panggilan ──────────────────── --}}
        <div class="cols">
            <section class="card">
                <h2>Biaya per Model</h2>
                <p class="desc">Model AI yang benar-benar dipakai, termasuk model cadangan saat anggaran dialihkan.</p>
                @if ($models === [])
                    <div class="empty">Belum ada panggilan pada rentang ini.</div>
                @else
                    <div class="rank">
                        @foreach ($models as $row)
                            <div class="row">
                                <span class="name" title="{{ $row['label'] }}">{{ $row['label'] }}</span>
                                <span class="track"><span class="fill" style="--fill-width: {{ (float) ($row['share'] ?? 0) }}%"></span></span>
                                <span class="n u-n">{{ $money($row['cost']) }}</span>
                            </div>
                            <div class="u-rank-sub muted small">
                                {{ F::number($row['calls']) }} panggilan · {{ F::pct($row['share']) }}
                                @if ($row['unpriced'] > 0) · <span class="pill err">tanpa tarif</span> @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            <section class="card">
                <h2>Biaya per Jenis Panggilan</h2>
                <p class="desc">Porsi biaya untuk menjawab, memanggil alat, memeringkat dokumen, dan menulis ulang pertanyaan.</p>
                @if ($purposes === [])
                    <div class="empty">Belum ada panggilan pada rentang ini.</div>
                @else
                    {{-- Warna mengikuti JENISNYA (urutan enum), bukan peringkat:
                         penyaring yang mengubah daftar tidak mewarnai ulang yang tersisa. --}}
                    @php
                        $slot = function (string $key): int {
                            $index = array_search(UsagePurpose::tryFrom($key), UsagePurpose::cases(), true);

                            return $index === false ? count(UsagePurpose::cases()) : $index + 1;
                        };
                    @endphp
                    <div class="stack" role="img" aria-label="Porsi biaya per jenis panggilan">
                        @foreach ($purposes as $row)
                            @if ((float) ($row['share'] ?? 0) > 0)
                                <i class="u-c{{ $slot($row['key']) }}" style="--seg-width: {{ (float) $row['share'] }}%"
                                    data-tip="{{ $row['label'] }} · {{ $money($row['cost']) }} · {{ F::pct($row['share']) }}"></i>
                            @endif
                        @endforeach
                    </div>
                    <div class="legend u-legend">
                        @foreach ($purposes as $row)
                            <div>
                                <b class="u-c{{ $slot($row['key']) }}"></b>
                                <span>{{ $row['label'] }}</span>
                                <strong>{{ $money($row['cost']) }}</strong>
                                <span class="small">({{ F::pct($row['share']) }} · {{ F::number($row['calls']) }} panggilan)</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        {{-- ── Pertanyaan termahal ──────────────────────────────── --}}
        <section class="card">
            <h2>Pertanyaan Termahal</h2>
            <p class="desc">Pertanyaan yang memicu banyak panggilan AI — misalnya pemanggilan alat yang terus berulang — terlihat di
                sini. Buka rinciannya untuk melihat setiap panggilan.</p>
            @if ($topTurns === [])
                <div class="empty">Belum ada pertanyaan pada rentang ini.</div>
            @else
                <div class="tablewrap">
                    <table>
                        <thead>
                            <tr><th>Waktu ({{ $zone }})</th><th>Unit</th><th>Panggilan</th><th class="num">Token</th><th class="num">Biaya</th><th></th></tr>
                        </thead>
                        <tbody>
                            @foreach ($topTurns as $turn)
                                <tr>
                                    <td class="muted">{{ F::datetime($turn['started_at']) }}</td>
                                    <td>{{ $turn['tenant'] }}</td>
                                    <td>
                                        {{ F::number($turn['calls']) }}
                                        <span class="muted small">· @foreach ($turn['mix'] as $label => $n){{ $n }} {{ mb_strtolower($label) }}@if (! $loop->last), @endif @endforeach</span>
                                        @if ($turn['errors'] > 0) <span class="pill err">{{ $turn['errors'] }} gagal</span> @endif
                                    </td>
                                    <td class="num">{{ F::compact($turn['tokens']) }}</td>
                                    <td class="num"><strong>{{ $money($turn['cost'], true) }}</strong></td>
                                    <td><a href="{{ route('admin.usage.turn', $turn['turn_id']) }}">Rincian</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div class="cols">
            {{-- ── Kelengkapan data ─────────────────────────────── --}}
            <section class="card">
                <h2>Kelengkapan Data</h2>
                <p class="desc">Unit kerja yang belum dipetakan tercatat di <b>Belum Terpetakan</b>. Petakan di sini: pertanyaan
                    berikutnya langsung tercatat di unitnya, dan riwayat lamanya bisa dipindahkan.</p>

                @if ($quality['unmapped'] === [])
                    <div class="empty">Semua unit kerja sudah terpetakan.</div>
                @else
                    <div class="u-quality">
                        @foreach (array_slice($quality['unmapped'], 0, 25) as $item)
                            <div class="gap-item">
                                <div><strong>{{ $item['value'] !== '' ? $item['value'] : '(unit kerja kosong)' }}</strong></div>
                                <div class="when">
                                    {{ F::number($item['employees']) }} pegawai · {{ F::number($item['calls']) }} panggilan · {{ $item['cost_display'] }}
                                </div>
                                @if ($item['mapped_to'])
                                    <div class="small">Sudah dipetakan ke <b>{{ $item['mapped_to'] }}</b> — riwayatnya belum dipindahkan.</div>
                                @elseif ($item['value'] !== '')
                                    <form class="u-inline" method="POST" action="{{ route('admin.usage.aliases.store') }}">
                                        @csrf
                                        <input type="hidden" name="unit_kerja_value" value="{{ $item['value'] }}">
                                        <label class="sr-only" for="map-{{ $loop->index }}">Unit untuk {{ $item['value'] }}</label>
                                        <select id="map-{{ $loop->index }}" name="tenant_id" required>
                                            <option value="">Pilih unit…</option>
                                            @foreach ($tenantOptions as $option)
                                                @continue(str_contains($option['label'], '('.ChatbotTenant::PLATFORM.')') || str_contains($option['label'], '('.ChatbotTenant::UNMAPPED.')'))
                                                <option value="{{ $option['id'] }}">{{ $option['label'] }}</option>
                                            @endforeach
                                        </select>
                                        <button class="btn btn-sm" type="submit">Petakan</button>
                                    </form>
                                @else
                                    <div class="small muted">Pegawai tanpa unit kerja — lengkapi datanya di HCMS.</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif

                @if ($quality['pending_backfill'] > 0)
                    <form method="POST" action="{{ route('admin.usage.backfill') }}" class="u-row"
                        onsubmit="return confirm('Pindahkan riwayat Belum Terpetakan yang unit kerjanya kini sudah dipetakan? Bulan yang sudah ditutup tidak ikut dipindahkan.')">
                        @csrf
                        <button class="btn" type="submit">Pindahkan riwayat</button>
                        <span class="muted small">{{ $quality['pending_backfill'] }} unit kerja menunggu</span>
                    </form>
                @endif
            </section>

            {{-- ── Periode, rekonsiliasi, ekspor ────────────────── --}}
            <section class="card">
                <h2>Periode &amp; Rekonsiliasi</h2>

                @if (! $singleMonth)
                    <p class="desc">Pilih satu bulan penuh untuk menutup periode dan mencocokkan total dengan tagihan Anthropic.</p>
                    <div class="u-row">
                        @foreach ([$today->copy()->subMonthNoOverflow(), $today] as $month)
                            <a class="chip" href="{{ route('admin.usage.index', $filter->query(['dari' => $month->copy()->startOfMonth()->toDateString(), 'sampai' => $month->copy()->endOfMonth()->toDateString()])) }}">{{ F::periode($month->format('Y-m')) }}</a>
                        @endforeach
                    </div>
                @else
                    <p class="desc">{{ F::periode($singleMonth) }}
                        @if ($period['status'] === 'closed')
                            <span class="pill ok">Ditutup</span>
                        @elseif ($period['reopened_at'])
                            <span class="pill gap">Dibuka kembali {{ F::datetime($period['reopened_at']) }}</span>
                        @else
                            <span class="pill gap">Terbuka</span>
                        @endif
                    </p>

                    @if ($period['status'] === 'closed')
                        <details class="u-details">
                            <summary>Buka kembali periode</summary>
                            <form method="POST" action="{{ route('admin.usage.periods.reopen', $singleMonth) }}" class="u-stack">
                                @csrf
                                <label class="u-field">Alasan (tercatat di jejak audit)
                                    <input type="text" name="alasan" required minlength="5" maxlength="255">
                                </label>
                                <button class="btn" type="submit">Buka kembali</button>
                            </form>
                        </details>
                    @elseif (! $period['ended'])
                        <p class="muted small">Bulan berjalan belum bisa ditutup.</p>
                    @elseif (! $period['has_rate'])
                        <p class="muted small">Isi kurs {{ F::periode($singleMonth) }} di <a href="{{ route('admin.usage.settings') }}#kurs">Pengaturan</a> sebelum menutup periode.</p>
                    @else
                        <form method="POST" action="{{ route('admin.usage.periods.close', $singleMonth) }}"
                            onsubmit="return confirm('Tutup periode {{ F::periode($singleMonth) }}? Angka per unit dan kursnya akan dibekukan.')">
                            @csrf
                            <button class="btn" type="submit">Tutup periode</button>
                        </form>
                    @endif

                    <h3 class="u-subhead">Rekonsiliasi dengan Anthropic</h3>
                    <p class="muted small">Laporan Anthropic tidak mengenal unit kerja, jadi yang dicocokkan hanya total sebulan (menurut
                        waktu UTC). Pembagian per unit tetap dari catatan Ethoz Chat. Toleransi selisih {{ $reconciliation['tolerance'] }}%.</p>

                    @foreach (['admin_api' => 'Laporan biaya Anthropic', 'manual' => 'Tagihan Anthropic (diisi manual)'] as $source => $title)
                        @if ($r = $reconciliation[$source])
                            <div class="u-recon {{ $r['flagged'] ? 'flagged' : '' }}">
                                <div class="u-recon-title">{{ $title }} <span class="muted small">· {{ F::datetime($r['fetched_at']) }}</span></div>
                                <dl>
                                    <dt>Anthropic</dt><dd>{{ F::money($r['anthropic'], 'USD', true) }}</dd>
                                    <dt>Catatan Ethoz Chat</dt><dd>{{ F::money($r['ledger'], 'USD', true) }}</dd>
                                    <dt>Selisih</dt>
                                    <dd>
                                        {{ F::money($r['variance'], 'USD', true) }} ({{ F::pct($r['variance_pct'], 2) }})
                                        @if ($r['flagged'])
                                            <span class="pill err">melebihi toleransi</span>
                                        @else
                                            <span class="pill ok">wajar</span>
                                        @endif
                                    </dd>
                                </dl>
                            </div>
                        @endif
                    @endforeach

                    @if (! $reconciliation['configured'])
                        <p class="small"><span class="pill gap">belum dikonfigurasi</span> Rekonsiliasi otomatis membutuhkan ANTHROPIC_ADMIN_KEY.
                            Sementara itu, isi total tagihan bulan ini:</p>
                        <form method="POST" action="{{ route('admin.usage.invoice', $singleMonth) }}" class="u-inline">
                            @csrf
                            <label class="sr-only" for="invoice">Total tagihan dalam US$</label>
                            <input id="invoice" type="text" inputmode="decimal" name="total_usd" placeholder="Total tagihan, US$" required>
                            <input type="text" name="catatan" placeholder="Catatan (opsional)" maxlength="255">
                            <button class="btn btn-sm" type="submit">Simpan</button>
                        </form>
                    @elseif (! $reconciliation['admin_api'])
                        <p class="small muted">Belum diambil. Jalankan <code>php artisan chatbot:usage-reconcile --periode={{ $singleMonth }}</code>
                            atau tunggu jadwal harian pukul 06.15 {{ $zone }}.</p>
                    @endif
                @endif

                <h3 class="u-subhead">Ekspor</h3>
                <div class="u-row">
                    <a class="btn btn-sm" href="{{ route('admin.usage.export', $filter->query()) }}">CSV per unit per bulan</a>
                    @can('view-usage-per-user')
                        <a class="u-link" href="{{ route('admin.usage.export', $filter->query(['per_pegawai' => 1])) }}">CSV per pegawai</a>
                        <a class="u-link" href="{{ route('admin.usage.employees', $filter->query()) }}">Rincian per pegawai</a>
                    @endcan
                </div>
                <p class="muted small">CSV per unit tidak memuat identitas pegawai. Data per pegawai hanya untuk admin yang berwenang, dan
                    setiap aksesnya tercatat.</p>
            </section>
        </div>

        <p class="u-foot muted small">
            Biaya dihitung saat pertanyaan diajukan, dengan tarif yang berlaku saat itu, dan tidak dihitung ulang. Rupiah memakai kurs
            bulan masing-masing. Hari lampau dibaca dari ringkasan harian; hari ini dari catatan biaya. Waktu ditampilkan dalam {{ $zone }}.
        </p>
    </div>

    <div id="tip" role="tooltip"></div>
@endsection

@push('scripts')
    <script>
        // Tooltip untuk setiap batang dan segmen bertanda data-tip.
        (() => {
            const tip = document.getElementById('tip');

            document.querySelectorAll('[data-tip]').forEach(mark => {
                mark.addEventListener('mousemove', e => {
                    tip.textContent = mark.dataset.tip;
                    tip.classList.add('on');
                    const pad = 12;
                    let x = e.clientX + pad;
                    let y = e.clientY - pad - tip.offsetHeight;
                    if (x + tip.offsetWidth > innerWidth - 8) x = e.clientX - pad - tip.offsetWidth;
                    if (y < 8) y = e.clientY + pad;
                    tip.style.left = x + 'px';
                    tip.style.top = y + 'px';
                });
                mark.addEventListener('mouseleave', () => tip.classList.remove('on'));
            });
        })();
    </script>
    <script>
        // Pohon unit: buka/tutup baris dan urutkan saudara menurut kolom.
        (() => {
            const table = document.querySelector('[data-tree]');
            if (!table) return;
            const tbody = table.tBodies[0];
            const rows = [...tbody.rows];
            const byId = new Map(rows.map(r => [r.dataset.id, r]));
            const kids = id => rows.filter(r => r.dataset.parent === id);

            function setVisible(row, visible) {
                row.hidden = !visible;
                const open = visible && row.dataset.open === '1';
                kids(row.dataset.id).forEach(child => setVisible(child, open));
            }

            table.addEventListener('click', e => {
                const toggle = e.target.closest('[data-toggle]');
                if (toggle) {
                    const row = toggle.closest('tr');
                    row.dataset.open = row.dataset.open === '1' ? '0' : '1';
                    toggle.setAttribute('aria-expanded', row.dataset.open === '1');
                    kids(row.dataset.id).forEach(child => setVisible(child, row.dataset.open === '1'));
                    return;
                }

                const sort = e.target.closest('[data-sort]');
                if (!sort) return;
                const key = sort.dataset.sort;
                const desc = sort.getAttribute('aria-sort') !== 'descending';
                table.querySelectorAll('[data-sort]').forEach(b => b.removeAttribute('aria-sort'));
                sort.setAttribute('aria-sort', desc ? 'descending' : 'ascending');

                // Hanya untuk MENGURUTKAN; angka yang tampil tetap teks dari server.
                const value = r => key === 'name' ? r.dataset.name.toLocaleLowerCase('id') : parseFloat(r.dataset[key] || '0');
                const compare = (a, b) => {
                    const x = value(a), y = value(b);
                    const order = x < y ? -1 : x > y ? 1 : 0;
                    return desc ? -order : order;
                };

                const ordered = [];
                const walk = parent => rows.filter(r => r.dataset.parent === parent).sort(compare)
                    .forEach(r => { ordered.push(r); walk(r.dataset.id); });
                const roots = rows.filter(r => !byId.has(r.dataset.parent));
                roots.sort(compare).forEach(r => { ordered.push(r); walk(r.dataset.id); });
                ordered.forEach(r => tbody.appendChild(r));
            });
        })();
    </script>
@endpush
