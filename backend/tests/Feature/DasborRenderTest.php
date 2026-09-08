<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DasborRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_konsol_render_sebagai_dasbor(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $html = $this->actingAs($admin)->get('/admin/chatbot')->assertOk()->getContent();

        // Kerangka baru
        $this->assertStringContainsString('class="shell"', $html);
        $this->assertStringContainsString('class="side"', $html);
        $this->assertStringContainsString('aria-label="Bagian konsol"', $html);

        // Kartu tetap ada, kini dengan area kisinya
        foreach (['card--identitas', 'card--kb', 'card--batasan', 'card--gaya', 'card--pratinjau'] as $cls) {
            $this->assertStringContainsString($cls, $html);
        }

        // Kontrak DOM: seluruh field pengaturan harus tetap ada, karena
        // getElementById('f_'+k).value dipanggil tanpa penjagaan null.
        foreach (['bot_name', 'company', 'role', 'extra', 'blocked_topics', 'tone', 'address',
                  'max_length', 'language', 'emoji', 'allow_bullets', 'no_hallucination',
                  'protect_sensitive'] as $k) {
            $this->assertStringContainsString('id="f_'.$k.'"', $html, "field f_{$k} hilang");
        }

        // Kait JS lain
        foreach (['kbList', 'dropzone', 'fileInput', 'upScope', 'saveSettings', 'addManual',
                  'pvBtn', 'pvOut', 'pvRole', 'toast', 'queueWarning', 'brandSub'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "hook #{$id} hilang");
        }
    }
}
