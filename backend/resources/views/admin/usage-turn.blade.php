{{-- Rincian satu pertanyaan: setiap panggilan AI untuk pertanyaan itu.
     Route: GET /admin/chatbot/usage/turns/{turn} (auth + can:manage-chatbot).
     Identitas pegawai hanya tampil dengan view-usage-per-user, dan aksesnya
     tercatat. Catatan biaya tidak menyimpan teks pertanyaan maupun jawaban. --}}
@extends('layouts.app')

@use('App\Services\Usage\UsageFormat', 'F')
@use('App\Services\Usage\Money')

@section('head')
    <meta name="theme-color" content="#0A2A55">
@endsection

@section('title', 'Rincian Pertanyaan — Ethoz Chat')
@section('body-class', 'page-monitor page-usage')

@php
    $first = $calls->first();
    $idr = fn (string $usd) => $rate['rate'] === null ? null : Money::mul($usd, $rate['rate']);
    $zone = now()->timezone(config('chatbot.timezone'))->format('T');

    // Kode galat dari Anthropic/klien → kalimat yang dipahami HC.
    $errorLabels = [
        'connection_failed' => 'koneksi gagal',
        'request_failed' => 'permintaan gagal',
        'overloaded_error' => 'Anthropic sedang sibuk',
        'rate_limit_error' => 'batas permintaan tercapai',
        'api_error' => 'galat di Anthropic',
        'authentication_error' => 'kunci API ditolak',
        'permission_error' => 'kunci API tidak berwenang',
        'invalid_request_error' => 'permintaan ditolak',
        'idle_timeout' => 'tidak ada respons',
        'stream_incomplete' => 'jawaban terputus',
        'stream_interrupted' => 'jawaban terputus',
        'stream_error' => 'galat saat menjawab',
        'dihentikan_pegawai' => 'dihentikan pegawai',
    ];
    $errorLabel = fn (?string $type) => $errorLabels[$type] ?? ($type ?? 'gagal');
@endphp

@section('content')
    @include('admin.usage._topbar', ['sub' => 'Rincian pertanyaan'])

    <div class="wrap">
        @include('admin.usage._back', ['href' => $back])

        <div class="tiles">
            <div class="tile">
                <div class="k">Biaya pertanyaan ini</div>
                <div class="v">{{ F::money($total, 'USD', true) }}</div>
                <div class="n">
                    @if ($idr($total) !== null)
                        ≈ {{ F::money($idr($total), 'IDR', true) }}@if ($rate['provisional']) (kurs sementara)@endif
                    @endif
                </div>
            </div>
            <div class="tile">
                <div class="k">Panggilan AI</div>
                <div class="v">{{ F::number($calls->count()) }}</div>
                <div class="n">{{ F::number($calls->where('is_error', true)->count()) }} gagal</div>
            </div>
            <div class="tile">
                <div class="k">Unit saat bertanya</div>
                <div class="v u-v-text">{{ $first->tenant?->nama ?? '#'.$first->tenant_id }}</div>
                <div class="n">@if ($first->unit_kerja_raw)unit kerja "{{ $first->unit_kerja_raw }}"@endif</div>
            </div>
            <div class="tile">
                <div class="k">Pegawai</div>
                @if ($employee)
                    <div class="v u-v-text">{{ $employee->name }}</div>
                    <div class="n">{{ $employee->nip ? 'NIP '.$employee->nip.' · ' : '' }}{{ $employee->email }}</div>
                @elseif ($first->user_id === null && $first->conversation_id === null)
                    <div class="v u-v-text">Proses latar</div>
                    <div class="n">tidak dipicu pegawai</div>
                @else
                    <div class="v u-v-text">Disembunyikan</div>
                    <div class="n">butuh izin melihat data per pegawai</div>
                @endif
            </div>
        </div>

        <section class="card">
            <h2>Setiap Panggilan</h2>
            <p class="desc">Biaya setiap panggilan dihitung saat itu juga dengan versi tarif yang tertera, dan tidak dihitung ulang.
                ID pertanyaan: <code>{{ $turn }}</code></p>

            <div class="tablewrap">
                <table>
                    <thead>
                        <tr>
                            <th>Waktu ({{ $zone }})</th><th>Jenis</th><th>Model</th>
                            <th class="num">Masuk</th><th class="num">Keluar</th><th class="num">Tulis cache</th><th class="num">Baca cache</th>
                            <th class="num">Biaya</th><th>Tarif</th><th class="num">Durasi</th><th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($calls as $call)
                            <tr>
                                <td class="muted">{{ F::datetime($call->created_at) }}</td>
                                <td>{{ $call->purposeLabel() }}</td>
                                <td>{{ $call->model }} @if ($call->is_downgraded)<span class="pill gap">model cadangan</span>@endif</td>
                                <td class="num">{{ F::number($call->input_tokens) }}</td>
                                <td class="num">{{ F::number($call->output_tokens) }}</td>
                                <td class="num" title="5 menit {{ F::number($call->cache_write_5m_tokens) }} · 1 jam {{ F::number($call->cache_write_1h_tokens) }}">{{ F::number($call->cache_write_tokens) }}</td>
                                <td class="num">{{ F::number($call->cache_read_tokens) }}</td>
                                <td class="num"><strong>{{ F::money(Money::of($call->cost_usd), 'USD', true) }}</strong></td>
                                <td class="small">
                                    @if ($call->price)
                                        sejak {{ F::date($call->price->effective_from) }}
                                    @else
                                        <span class="pill err">tanpa tarif</span>
                                    @endif
                                </td>
                                <td class="num">{{ $call->latency_ms === null ? '—' : F::number($call->latency_ms).' ms' }}</td>
                                <td>
                                    @if ($call->is_error)
                                        <span class="pill err">{{ $errorLabel($call->error_type) }}@if ($call->http_status) · {{ $call->http_status }}@endif</span>
                                    @elseif ($call->error_type)
                                        <span class="pill gap">{{ $errorLabel($call->error_type) }}</span>
                                    @else
                                        <span class="pill ok">berhasil</span>
                                    @endif
                                    @if ($call->backfilled_at)<span class="pill gap" title="Dipindah dari Belum Terpetakan {{ F::datetime($call->backfilled_at) }}">riwayat dipindah</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
