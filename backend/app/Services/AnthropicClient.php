<?php

namespace App\Services;

use App\Services\Usage\BudgetBlockedException;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\CallContext;
use App\Services\Usage\CallResult;
use App\Services\Usage\StreamOutcome;
use App\Services\Usage\TokenUsage;
use App\Services\Usage\UsageLedger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SATU-SATUNYA pintu ke Messages API Anthropic.
 *
 * Setiap panggilan — jawaban, setiap putaran tool-use, rerank, penulisan
 * ulang kueri, clustering, dan apa pun yang ditambahkan kelak — lewat sini,
 * supaya setiap panggilan tercatat tepat satu baris di buku besar biaya
 * (UsageLedger), termasuk yang gagal. Tidak ada kode lain yang boleh
 * menyusun permintaan ke /v1/messages sendiri; AnthropicChokePointTest
 * menjaganya.
 *
 * Yang ditambahkan di sini di atas permintaan biasa:
 *   - pemeriksaan anggaran: mode "block" melempar BudgetBlockedException
 *     sebelum permintaan dikirim; mode "downgrade" mengganti model panggilan
 *     penjawab dengan model cadangan;
 *   - pencatatan pemakaian, dari `usage` respons biasa, atau pada aliran dari
 *     message_start (input dan cache) dan message_delta terakhir (output akhir).
 *
 * Kegagalan menulis buku besar tidak pernah menggagalkan panggilannya.
 */
class AnthropicClient
{
    public const API_VERSION = '2023-06-01';

    public function __construct(
        protected UsageLedger $ledger,
        protected BudgetGuard $budgets,
    ) {}

    /** Kunci API sudah diisi? */
    public function configured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * Panggilan biasa (tanpa aliran). Respons dikembalikan apa adanya —
     * termasuk status galat — supaya pemanggil tetap memutuskan sendiri.
     *
     * @throws BudgetBlockedException anggaran mode block sudah habis
     * @throws ConnectionException jaringan/timeout — sudah tercatat sebagai galat
     */
    public function messages(array $payload, CallContext $context, int $timeout = 60): Response
    {
        [$payload, $downgraded] = $this->guard($payload, $context);

        $startedAt = CarbonImmutable::now('UTC');
        $clock = hrtime(true);

        try {
            $response = $this->request($timeout)->post($this->url(), $payload);
        } catch (\Throwable $e) {
            $this->record($context, new CallResult(
                model: (string) ($payload['model'] ?? ''),
                usage: new TokenUsage,
                startedAt: $startedAt,
                latencyMs: $this->elapsed($clock),
                isError: true,
                errorType: $e instanceof ConnectionException ? 'connection_failed' : 'request_failed',
                downgraded: $downgraded,
            ));

            throw $e;
        }

        $this->record($context, new CallResult(
            model: (string) ($response->json('model') ?: ($payload['model'] ?? '')),
            usage: TokenUsage::fromApi($response->json('usage')),
            startedAt: $startedAt,
            latencyMs: $this->elapsed($clock),
            isError: $response->failed(),
            httpStatus: $response->status(),
            errorType: $response->failed() ? (string) ($response->json('error.type') ?: 'http_'.$response->status()) : null,
            requestId: $response->header('request-id') ?: null,
            downgraded: $downgraded,
        ));

        return $response;
    }

    /**
     * Panggilan beraliran (SSE).
     *
     * Transportnya milik klien ini: membaca aliran, mengikuti pemakaian token,
     * mengenali selesai/galat/putus, lalu menulis buku besar — juga saat
     * pegawai menekan "Hentikan". Pemanggil hanya mengurus isi:
     *
     *   $onEvent  dipanggil untuk setiap peristiwa yang sudah di-decode,
     *             berurutan, termasuk message_stop. Tidak ada yang diteruskan
     *             sesudah peristiwa `error`.
     *   $onTick   dipanggil sesudah setiap pembacaan; kembalikan false untuk
     *             berhenti membaca (pegawai menutup koneksi).
     *
     * Batas waktu berlaku PER PEMBACAAN: jawaban panjang tidak terpotong, hulu
     * yang macet tetap dihentikan.
     *
     * @param  callable(array<string, mixed>): void  $onEvent
     * @param  (callable(): bool)|null  $onTick
     *
     * @throws BudgetBlockedException anggaran mode block sudah habis
     */
    public function stream(array $payload, CallContext $context, callable $onEvent, ?callable $onTick = null, int $idleTimeout = 120): StreamOutcome
    {
        [$payload, $downgraded] = $this->guard($payload, $context);
        $payload['stream'] = true;

        $outcome = new StreamOutcome((string) ($payload['model'] ?? ''));
        $startedAt = CarbonImmutable::now('UTC');
        $clock = hrtime(true);

        try {
            // stream=true membuat Guzzle memakai StreamHandler: potongan dibaca
            // begitu tiba, bukan setelah jawaban utuh terunduh.
            $response = $this->request($idleTimeout)
                ->withOptions(['stream' => true])
                ->post($this->url(), $payload);

            $outcome->httpStatus = $response->status();
            $outcome->requestId = $response->header('request-id') ?: null;

            if ($response->failed()) {
                // Badan galat masih utuh di sini karena alirannya belum dibaca.
                Log::error('Chatbot(stream): Anthropic membalas error.', [
                    'status' => $response->status(),
                    'type' => $response->json('error.type'),
                    'message' => $response->json('error.message'),
                    'request_id' => $outcome->requestId,
                ]);
                $outcome->fail((string) ($response->json('error.type') ?: 'http_'.$response->status()));
            } else {
                $this->read($response, $outcome, $onEvent, $onTick, $idleTimeout);
            }
        } catch (ConnectionException $e) {
            Log::error('Chatbot(stream): gagal menghubungi Anthropic.', ['error' => $e->getMessage()]);
            $outcome->fail('connection_failed');
        } catch (\Throwable $e) {
            Log::error('Chatbot(stream): aliran terputus.', ['error' => $e->getMessage()]);
            $outcome->fail('stream_interrupted');
        }

        $outcome->latencyMs = $this->elapsed($clock);

        $this->record($context, new CallResult(
            model: $outcome->model,
            usage: $outcome->usage,
            startedAt: $startedAt,
            latencyMs: $outcome->latencyMs,
            isError: $outcome->failed,
            httpStatus: $outcome->httpStatus,
            // Dihentikan pegawai bukan galat hulu, tetapi angka output-nya
            // tidak lengkap: message_delta terakhir tidak pernah tiba.
            errorType: $outcome->errorType ?? ($outcome->aborted ? 'dihentikan_pegawai' : null),
            requestId: $outcome->requestId,
            downgraded: $downgraded,
        ));

        return $outcome;
    }

    /** Baca aliran sampai selesai, galat, diam terlalu lama, atau dihentikan. */
    protected function read(Response $response, StreamOutcome $outcome, callable $onEvent, ?callable $onTick, int $idleTimeout): void
    {
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $received = 0;   // karakter teks yang diterima — untuk log bila putus

        while (! $outcome->complete && ! $outcome->failed && ! $body->eof()) {
            $chunk = $body->read(2048);

            if ($chunk === '' && $body->getMetadata('timed_out')) {
                Log::error('Chatbot(stream): hulu diam melewati batas tunggu.', ['detik' => $idleTimeout]);
                $outcome->fail('idle_timeout');

                break;
            }

            // Sisakan penggalan terakhir yang mungkin belum utuh.
            $lines = explode("\n", $buffer.$chunk);
            $buffer = array_pop($lines);

            foreach ($lines as $line) {
                $event = $this->event($line);

                if ($event === null) {
                    continue;
                }

                switch ($event['type'] ?? '') {
                    case 'message_start':
                        $outcome->model = (string) ($event['message']['model'] ?? $outcome->model);
                        $outcome->usage->merge($event['message']['usage'] ?? null);
                        break;
                    case 'content_block_delta':
                        if (($event['delta']['type'] ?? '') === 'text_delta') {
                            $received += mb_strlen((string) ($event['delta']['text'] ?? ''));
                        }
                        break;
                    case 'message_delta':
                        // Kumulatif: yang terakhir menang.
                        $outcome->usage->merge($event['usage'] ?? null);
                        $outcome->stopReason = $event['delta']['stop_reason'] ?? $outcome->stopReason;
                        break;
                    case 'message_stop':
                        $outcome->complete = true;
                        break;
                    case 'error':
                        Log::error('Chatbot(stream): galat di tengah aliran.', ['event' => $event]);
                        $outcome->fail((string) ($event['error']['type'] ?? 'stream_error'));
                        break;
                }

                // Satu pembacaan bisa memuat beberapa peristiwa: apa pun
                // sesudah galat tidak diteruskan.
                if ($outcome->failed) {
                    break;
                }

                $onEvent($event);

                if ($outcome->complete) {
                    break;
                }
            }

            if ($onTick !== null && ! $outcome->complete && ! $outcome->failed && $onTick() === false) {
                $outcome->aborted = true;

                break;
            }
        }

        if (! $outcome->complete && ! $outcome->failed && ! $outcome->aborted) {
            Log::error('Chatbot(stream): aliran hulu berakhir sebelum selesai.', ['karakter_diterima' => $received]);
            $outcome->fail('stream_incomplete');
        }

        $body->close();
    }

    /**
     * Terapkan anggaran pada permintaan.
     *
     * @return array{0: array<string, mixed>, 1: bool} [payload, dialihkan?]
     *
     * @throws BudgetBlockedException
     */
    protected function guard(array $payload, CallContext $context): array
    {
        if ($context->user === null) {
            return [$payload, false];
        }

        try {
            $decision = $this->budgets->decide($context->user);
        } catch (\Throwable $e) {
            // Pemeriksaan anggaran yang rusak tidak boleh mematikan chatbot.
            Log::error('Biaya: pemeriksaan anggaran gagal, panggilan dilanjutkan.', ['error' => $e->getMessage()]);

            return [$payload, false];
        }

        if ($decision->blocked) {
            throw new BudgetBlockedException($decision);
        }

        if ($decision->downgradeTo !== null && $context->purpose->answers()
            && ($payload['model'] ?? null) !== $decision->downgradeTo) {
            Log::info('Biaya: anggaran habis, panggilan penjawab dialihkan ke model cadangan.', [
                'dari' => $payload['model'] ?? null,
                'ke' => $decision->downgradeTo,
                'tenant_anggaran' => $decision->budgetTenantId,
            ]);
            $payload['model'] = $decision->downgradeTo;

            return [$payload, true];
        }

        return [$payload, false];
    }

    protected function request(int $timeout): PendingRequest
    {
        return Http::withHeaders([
            'x-api-key' => (string) config('services.anthropic.key'),
            'anthropic-version' => self::API_VERSION,
            'content-type' => 'application/json',
        ])->timeout(max(1, $timeout));
    }

    /** Endpoint Messages API. ANTHROPIC_BASE_URL dapat mengarahkannya ke gateway atau proxy. */
    protected function url(): string
    {
        return rtrim((string) config('services.anthropic.base_url'), '/').'/v1/messages';
    }

    /** Satu baris aliran hulu sebagai peristiwa, atau null bila bukan baris data. */
    protected function event(string $line): ?array
    {
        $line = trim($line);

        if (! str_starts_with($line, 'data:')) {
            return null;
        }

        $event = json_decode(trim(substr($line, 5)), true);

        return is_array($event) ? $event : null;
    }

    protected function record(CallContext $context, CallResult $result): void
    {
        try {
            $this->ledger->record($context, $result);
        } catch (\Throwable $e) {
            Log::error('Biaya: catatan biaya gagal ditulis; panggilan AI tetap dilanjutkan.', [
                'error' => $e->getMessage(),
                'turn_id' => $context->turnId,
            ]);
        }
    }

    private function elapsed(int $clock): int
    {
        return (int) round((hrtime(true) - $clock) / 1_000_000);
    }
}
