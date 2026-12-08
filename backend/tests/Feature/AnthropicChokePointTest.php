<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Tidak ada kode yang boleh memanggil Messages API selain lewat
 * App\Services\AnthropicClient — panggilan yang lewat jalan lain tidak masuk
 * buku besar biaya, dan biaya sebenarnya kembali tercatat kurang.
 *
 * Laporan biaya Admin API (CostReconciler) satu-satunya pengecualian: ia
 * membaca laporan, bukan memanggil model, dan memakai kunci yang berbeda.
 */
class AnthropicChokePointTest extends TestCase
{
    private const ALLOWED = [
        'Services/AnthropicClient.php',
        'Services/Usage/CostReconciler.php',
    ];

    public function test_hanya_anthropic_client_yang_memanggil_messages_api(): void
    {
        $offenders = [];

        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());

            if (in_array($relative, self::ALLOWED, true)) {
                continue;
            }

            $code = $file->getContents();

            foreach (['/v1/messages', 'x-api-key', 'anthropic-version', 'api.anthropic.com'] as $marker) {
                if (str_contains($code, $marker)) {
                    $offenders[] = "{$relative}: {$marker}";
                }
            }
        }

        $this->assertSame([], $offenders, "Panggilan Anthropic di luar AnthropicClient:\n".implode("\n", $offenders));
    }

    public function test_klien_messages_tidak_memakai_kunci_admin(): void
    {
        $client = (string) file_get_contents(app_path('Services/AnthropicClient.php'));

        $this->assertStringNotContainsString('admin_key', $client);
    }
}
