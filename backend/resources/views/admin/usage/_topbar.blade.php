{{-- Bilah atas halaman biaya — sama dengan konsol dan pemantauan, plus tautan Biaya.
     $sub: teks kecil di bawah nama aplikasi. --}}
<header class="topbar">
    <div class="brand">
        <div class="dot">
            <img src="{{ asset('favicon.svg') }}" alt="Logo Ethoz" width="34" height="34">
        </div>
        <div>
            <h1>Ethoz Chat</h1>
            <div class="sub">{{ $sub ?? 'Pemantauan biaya' }}</div>
        </div>
    </div>

    <nav class="seg">
        <a href="{{ route('admin.chatbot') }}">Konsol</a>
        <a href="{{ route('admin.chatbot.monitor') }}">Pemantauan</a>
        <a href="{{ route('admin.usage.index') }}" class="on" aria-current="page">Biaya</a>
    </nav>

    <div class="bar-actions">
        <span class="who" title="{{ auth()->user()->email }}">
            <span class="av">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
            {{ auth()->user()->name }}
        </span>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button class="btn quiet" type="submit">Keluar</button>
        </form>
    </div>
</header>
