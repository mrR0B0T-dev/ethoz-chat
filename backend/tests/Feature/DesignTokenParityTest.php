<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Kedua permukaan memakai satu sistem warna yang sama, tetapi nilainya
 * ditulis dua kali: sebagai custom property CSS untuk konsol web, dan sebagai
 * `static const Color` untuk layar Flutter. Selama disalin dengan tangan,
 * keduanya PASTI akan menyimpang lagi — dan penyimpangannya tidak terlihat
 * karena kedua permukaan jarang dibuka berdampingan.
 *
 * Yang sudah terjadi sebelum pengujian ini ada:
 *   - garis kolom Flutter memakai #DFE6EF, sedangkan --line adalah #E4EAF2;
 *   - isian kolom #FBFCFE ditulis lepas, padahal --field sudah ada.
 *
 * Pengujian ini membandingkan keduanya langsung dari berkas sumbernya, jadi
 * penyimpangan berikutnya gagal di CI, bukan ditemukan orang lewat mata.
 */
class DesignTokenParityTest extends TestCase
{
    /** Nama token CSS => nama konstanta pada kelas Ez di Flutter. */
    private const PASANGAN = [
        'white' => 'bg',
        'soft' => 'soft',
        'line' => 'line',
        'ink' => 'ink',
        'muted' => 'muted',
        'navy' => 'navy',
        'blue' => 'blue',
        'azure' => 'azure',
        'accent' => 'accent',
        'sky' => 'sky',
        'gold' => 'gold',
        'gold-lt' => 'goldLight',
        'gold-dp' => 'goldDeep',
        'gold-ink' => 'goldInk',
        // --gold-dk (#DCA916) sengaja tidak dipasangkan: ia hanya warna garis
        // pada konsol web dan tidak punya padanan di layar Flutter.
        'field' => 'field',
    ];

    private function css(): string
    {
        return (string) file_get_contents(resource_path('css/app.css'));
    }

    private function dart(): string
    {
        return (string) file_get_contents(
            base_path('../mobile/ethoz_chat/lib/ethoz_chatbot.dart'),
        );
    }

    public function test_palet_flutter_sama_dengan_token_css(): void
    {
        $css = $this->css();
        $dart = $this->dart();

        foreach (self::PASANGAN as $token => $konstanta) {
            $this->assertSame(
                1,
                preg_match('/--'.preg_quote($token, '/').':\s*(#[0-9A-Fa-f]{6})/', $css, $c),
                "token --{$token} tidak ada di app.css",
            );

            $this->assertSame(
                1,
                preg_match('/static const '.preg_quote($konstanta, '/').' = Color\(0xFF([0-9A-Fa-f]{6})\)/', $dart, $d),
                "konstanta Ez.{$konstanta} tidak ada di ethoz_chatbot.dart",
            );

            $this->assertSame(
                strtoupper(ltrim($c[1], '#')),
                strtoupper($d[1]),
                "Ez.{$konstanta} menyimpang dari --{$token}",
            );
        }
    }

    public function test_tidak_ada_warna_lepas_di_luar_palet_flutter(): void
    {
        // Setiap warna harus punya nama. Angka lepas di tengah widget adalah
        // persis cara penyimpangan sebelumnya masuk tanpa ketahuan.
        $baris = preg_split('/\R/', $this->dart()) ?: [];

        $lepas = [];
        foreach ($baris as $i => $isi) {
            if (str_contains($isi, 'Color(0x') && ! str_contains($isi, 'static const')) {
                $lepas[] = ($i + 1).': '.trim($isi);
            }
        }

        $this->assertSame([], $lepas, "warna lepas di luar kelas Ez:\n".implode("\n", $lepas));
    }

    public function test_tidak_ada_radius_lepas_di_luar_skala_flutter(): void
    {
        // Radius adalah jalur penyimpangan yang sama dengan warna: 11 nilai
        // berbeda pernah tersebar di 27 tempat, sehingga menyelaraskannya
        // dengan kanvas desain berarti memburu satu per satu.
        $baris = preg_split('/\R/', $this->dart()) ?: [];

        $lepas = [];
        foreach ($baris as $i => $isi) {
            if (preg_match('/Radius\.circular\(\s*[0-9]/', $isi) && ! str_contains($isi, 'static const')) {
                $lepas[] = ($i + 1).': '.trim($isi);
            }
        }

        $this->assertSame([], $lepas, "radius lepas di luar EzRadius:
".implode("
", $lepas));
    }

    public function test_konsol_memakai_kerangka_dasbor_bukan_kolom_sempit(): void
    {
        $css = $this->css();

        // Yang dijaga adalah BENTUKNYA — kerangka sisi + kolom isi — bukan
        // tekniknya. Versi sebelumnya mematok 'grid-template-areas', sehingga
        // gagal begitu areanya diganti kolom flex yang lebih seimbang,
        // padahal susunannya justru membaik.
        $this->assertStringContainsString('.page-console .shell', $css);
        $this->assertStringContainsString('.page-console .side', $css);
        $this->assertStringContainsString('.page-console .col', $css);

        // Kolom 780px lama tidak boleh kembali diam-diam.
        $this->assertSame(
            0,
            preg_match('/\.page-console \.wrap\s*\{[^}]*max-width:\s*780px/', $css),
            'konsol kembali menjadi satu kolom sempit',
        );
    }
}
