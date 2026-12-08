<?php

namespace Tests\Feature\Concerns;

use App\Models\ChatbotModelPrice;
use App\Models\ChatbotTenant;
use App\Models\ChatbotTenantAlias;
use App\Models\User;
use App\Services\Usage\CallContext;
use App\Services\Usage\CallResult;
use App\Services\Usage\Money;
use App\Services\Usage\TokenUsage;
use App\Services\Usage\UsageLedger;
use App\Services\Usage\UsagePurpose;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Bahan uji buku besar biaya: tenant, alias, pegawai, tarif, dan panggilan
 * yang ditulis lewat jalur tulis yang sebenarnya (UsageLedger::record).
 *
 * Model uji "claude-uji" bertarif bulat supaya hitungan mudah diperiksa:
 * 1 juta token input = US$1, output = US$2.
 */
trait BuildsUsageLedger
{
    protected const MODEL = 'claude-uji';

    protected function priceModel(string $model = self::MODEL, string $from = '2026-01-01', array $rates = []): ChatbotModelPrice
    {
        return ChatbotModelPrice::create($rates + [
            'model' => $model,
            'effective_from' => $from.' 00:00:00',
            'input_per_mtok' => '1.000000',
            'output_per_mtok' => '2.000000',
            'cache_write_5m_per_mtok' => '1.250000',
            'cache_write_1h_per_mtok' => '2.000000',
            'cache_read_per_mtok' => '0.100000',
        ]);
    }

    /** Tanpa induk = Group; dengan induk = Department di bawah Group itu. */
    protected function tenant(string $kode, ?ChatbotTenant $parent = null, ?string $tipe = null): ChatbotTenant
    {
        return ChatbotTenant::create([
            'kode' => $kode,
            'nama' => 'Tenant '.$kode,
            'tipe' => $tipe ?? ($parent === null ? ChatbotTenant::GROUP : ChatbotTenant::DEPARTMENT),
            'parent_id' => $parent?->id,
        ])->fresh();
    }

    protected function alias(string $value, ChatbotTenant $tenant): ChatbotTenantAlias
    {
        return ChatbotTenantAlias::create(['unit_kerja_value' => $value, 'tenant_id' => $tenant->id]);
    }

    protected function employee(?string $unitKerja, array $attributes = []): User
    {
        return User::factory()->create(['unit_kerja' => $unitKerja] + $attributes);
    }

    /**
     * Satu panggilan tercatat. $input/$output dalam token; biaya dengan tarif
     * uji = input/1e6 + 2·output/1e6. Beri $turn yang sama untuk merangkai
     * beberapa panggilan menjadi satu pertanyaan — seperti kode produksi.
     */
    protected function record(
        ?User $user,
        int $input = 100_000,
        int $output = 0,
        UsagePurpose $purpose = UsagePurpose::Jawaban,
        ?CallContext $turn = null,
        ?CarbonImmutable $at = null,
        string $model = self::MODEL,
        array $usage = [],
        bool $error = false,
    ): ?int {
        $turn ??= $user === null ? CallContext::background($purpose) : CallContext::turn($user);

        return app(UsageLedger::class)->record($turn->for($purpose), new CallResult(
            model: $model,
            usage: TokenUsage::fromApi($usage + ['input_tokens' => $input, 'output_tokens' => $output]),
            startedAt: $at ?? CarbonImmutable::now('UTC'),
            latencyMs: 100,
            isError: $error,
        ));
    }

    /** Jumlah biaya buku besar untuk satu tenant, dibaca langsung. */
    protected function ledgerCost(ChatbotTenant|int $tenant): string
    {
        $id = $tenant instanceof ChatbotTenant ? $tenant->id : $tenant;

        return Money::of(DB::table('chatbot_usage_ledger')->where('tenant_id', $id)->selectRaw('SUM(cost_usd) as c')->value('c'));
    }

    protected function assertMoney(string $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame(Money::of($expected), Money::of($actual), $message);
    }
}
