{{-- Biaya per pegawai — route: GET /admin/chatbot/usage/pegawai
     (auth + can:manage-chatbot + can:view-usage-per-user). Setiap pembukaan
     halaman ini tercatat di chatbot_usage_audit_log. --}}
@extends('layouts.app')

@use('App\Services\Usage\UsageFormat', 'F')
@use('App\Services\Usage\Money')

@section('head')
    <meta name="theme-color" content="#0A2A55">
@endsection

@section('title', 'Biaya per Pegawai — Ethoz Chat')
@section('body-class', 'page-monitor page-usage')

@section('content')
    @include('admin.usage._topbar', ['sub' => 'Biaya per pegawai'])

    <div class="wrap">
        @include('admin.usage._back', ['href' => route('admin.usage.index', $filter->query())])

        <div class="u-note warn">Data per pegawai bersifat pribadi. Akses ke halaman ini tercatat atas nama {{ auth()->user()->name }}.</div>

        <section class="card">
            <h2>Pegawai dengan Biaya Terbesar</h2>
            <p class="desc">{{ F::date($filter->from) }} – {{ F::date($filter->to) }}@if ($filter->tenant) · {{ $filter->tenant->nama }}@endif.
                Biaya dalam USD, dari seluruh panggilan AI setiap pertanyaan. Paling banyak 200 pegawai.</p>

            @if ($rows->isEmpty())
                <div class="empty">Belum ada pertanyaan pegawai pada rentang ini.</div>
            @else
                <div class="tablewrap">
                    <table>
                        <thead>
                            <tr><th>Pegawai</th><th>NIP</th><th>Unit kerja saat ini</th><th class="num">Pertanyaan</th><th class="num">Panggilan</th><th class="num">Biaya</th><th class="num">Per pertanyaan</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php $cost = Money::of($row->cost_usd); @endphp
                                <tr>
                                    <td>{{ $row->name }} <span class="muted small">{{ $row->email }}</span></td>
                                    <td>{{ $row->nip ?? '—' }}</td>
                                    <td>{{ $row->unit_kerja ?? '—' }}</td>
                                    <td class="num">{{ F::number($row->questions) }}</td>
                                    <td class="num">{{ F::number($row->calls) }}</td>
                                    <td class="num"><strong>{{ F::money($cost, 'USD') }}</strong></td>
                                    <td class="num">{{ F::money(Money::div($cost, (string) max(1, (int) $row->questions)), 'USD', true) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
@endsection
