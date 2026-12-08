{{-- Tipe dan Group-nya — dipakai formulir tambah dan ubah di Struktur Organisasi.
     Pilihan Group hanya untuk Department; skrip halaman menyembunyikannya untuk
     Group. Aturannya tetap diperiksa server (ChatbotTenant::guardLevel()).
     $tipe: tipe terpilih · $parent: id Group terpilih · $groups: daftar Group. --}}
@use('App\Models\ChatbotTenant')

<fieldset class="u-field">
    <legend>Tipe</legend>
    <div class="u-seg">
        @foreach (ChatbotTenant::TYPES as $value => $label)
            <label><input type="radio" name="tipe" value="{{ $value }}" @checked($tipe === $value)><span>{{ $label }}</span></label>
        @endforeach
    </div>
</fieldset>

<label class="u-field" data-group-field>Group
    <select name="parent_id">
        <option value="">{{ $groups->isEmpty() ? 'Belum ada Group — buat Group dulu' : 'Pilih Group…' }}</option>
        @foreach ($groups as $group)
            <option value="{{ $group->id }}" @selected((string) $parent === (string) $group->id)>{{ $group->nama }}</option>
        @endforeach
    </select>
</label>
