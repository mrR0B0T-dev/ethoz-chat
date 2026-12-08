<?php

namespace App\Services\Usage;

use App\Models\ChatbotTenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Pilihan penyaring dasbor biaya. Tanggal adalah tanggal kalender WIB
 * (chatbot.timezone); keduanya inklusif.
 */
final class UsageFilter
{
    public const MODES = [
        'terpisah' => 'Terpisah',
        'dialokasikan' => 'Dialokasikan',
    ];

    public const CURRENCIES = ['USD', 'IDR'];

    /** Rentang terpanjang — supaya satu halaman tetap ringan. */
    public const MAX_DAYS = 400;

    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly ?ChatbotTenant $tenant = null,
        public readonly ?string $model = null,
        public readonly ?string $purpose = null,
        public readonly string $currency = 'USD',
        public readonly string $mode = 'terpisah',
    ) {}

    /** Bawaan: bulan berjalan, seluruh organisasi, USD, biaya bersama terpisah. */
    public static function fromRequest(Request $request): self
    {
        $tz = self::tz();
        $today = CarbonImmutable::today($tz);

        $from = self::date($request->query('dari')) ?? $today->startOfMonth();
        $to = self::date($request->query('sampai')) ?? $today->endOfMonth()->startOfDay();

        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        if ($from->diffInDays($to) > self::MAX_DAYS) {
            $from = $to->subDays(self::MAX_DAYS);
        }

        $currency = strtoupper((string) $request->query('mata_uang', 'USD'));
        $mode = (string) $request->query('biaya_bersama', 'terpisah');

        return new self(
            from: $from,
            to: $to,
            tenant: $request->filled('tenant') ? ChatbotTenant::find($request->integer('tenant')) : null,
            model: $request->filled('model') ? mb_substr((string) $request->query('model'), 0, 100) : null,
            purpose: UsagePurpose::tryFrom((string) $request->query('tujuan'))?->value,
            currency: in_array($currency, self::CURRENCIES, true) ? $currency : 'USD',
            mode: array_key_exists($mode, self::MODES) ? $mode : 'terpisah',
        );
    }

    /** Satu bulan kalender penuh. */
    public static function month(string $periode, string $mode = 'terpisah'): self
    {
        $from = CarbonImmutable::createFromFormat('!Y-m', $periode, self::tz());

        return new self($from, $from->endOfMonth()->startOfDay(), mode: $mode);
    }

    /** "YYYY-MM" bila rentangnya tepat satu bulan kalender penuh. */
    public function singleMonth(): ?string
    {
        return $this->from->day === 1
            && $this->to->isSameMonth($this->from)
            && $this->to->day === $this->to->daysInMonth
            ? $this->from->format('Y-m')
            : null;
    }

    /** @return list<string> bulan yang dicakup rentang, berurutan */
    public function periodes(): array
    {
        $out = [];

        for ($m = $this->from->startOfMonth(); $m->lte($this->to); $m = $m->addMonth()) {
            $out[] = $m->format('Y-m');
        }

        return $out;
    }

    /** Penyaring per panggilan aktif (model/tujuan) — snapshot periode tidak bisa dipakai. */
    public function hasCallFilters(): bool
    {
        return $this->model !== null || $this->purpose !== null;
    }

    /** Bulan anggaran yang ditampilkan: bulan tanggal akhir rentang. */
    public function budgetPeriode(): string
    {
        return $this->to->format('Y-m');
    }

    /**
     * Parameter URL untuk penyaring ini. Nilai null pada $overrides
     * menghapus parameternya (mis. ['tenant' => null] = seluruh organisasi).
     *
     * @return array<string, scalar>
     */
    public function query(array $overrides = []): array
    {
        $query = array_merge([
            'dari' => $this->from->toDateString(),
            'sampai' => $this->to->toDateString(),
            'tenant' => $this->tenant?->id,
            'model' => $this->model,
            'tujuan' => $this->purpose,
            'mata_uang' => $this->currency,
            'biaya_bersama' => $this->mode,
        ], $overrides);

        return array_filter($query, fn ($v) => $v !== null && $v !== '');
    }

    public static function tz(): string
    {
        return (string) config('chatbot.timezone');
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, self::tz());

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
