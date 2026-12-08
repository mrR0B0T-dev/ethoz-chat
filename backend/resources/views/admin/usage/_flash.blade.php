{{-- Hasil aksi formulir (redirect back) — berhasil atau galat validasi. --}}
@if (session('status'))
    <div class="u-note ok" role="status">{{ session('status') }}</div>
@endif

@if ($errors->any())
    <div class="u-note crit" role="alert">
        @foreach ($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif
