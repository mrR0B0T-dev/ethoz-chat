{{-- Tombol Hapus di baris tabel: formulir DELETE dengan konfirmasi.
     $action: alamat tujuan · $confirm: pertanyaan konfirmasi ·
     $label: nama aksesibel yang menyebut barisnya, mis. "Hapus anggaran Legal". --}}
<form method="POST" action="{{ $action }}" onsubmit="return confirm(@js($confirm))">
    @csrf
    @method('DELETE')
    <button class="u-del" type="submit" aria-label="{{ $label }}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/></svg>
        Hapus
    </button>
</form>
