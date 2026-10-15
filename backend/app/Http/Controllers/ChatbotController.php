<?php

namespace App\Http\Controllers;

use App\Models\ChatbotConversation;
use App\Models\ChatbotMessage;
use App\Services\ChatbotService;
use App\Services\SourceMarker;
use App\Services\SourceMarkerStream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ChatbotController extends Controller
{
    /** Balasan cadangan saat asisten tidak bisa dihubungi. */
    private const FALLBACK_REPLY = 'Maaf, asisten sedang sibuk. Coba lagi sebentar.';

    /** Catatan untuk jawaban yang sudah tampil sebagian lalu terputus. */
    private const INTERRUPTED_NOTE = 'Jawaban terputus sebelum selesai. Silakan coba lagi.';

    /**
     * Batas hulu diam per pembacaan aliran (detik). Model berpikir dulu
     * sebelum menulis, jadi jedanya bisa panjang, tetapi tidak tanpa batas.
     */
    private const STREAM_IDLE_TIMEOUT = 120;

    /** Jeda tanpa keluaran sebelum komentar penjaga koneksi dikirim (detik). */
    private const KEEPALIVE_SECONDS = 15;

    /** Batas waktu skrip untuk satu aliran (detik). */
    private const STREAM_TIME_LIMIT = 600;

    public function send(Request $request, ChatbotService $service)
    {
        $data = $request->validate($this->messageRules($request));

        $messages = $this->normalize($data['messages']);

        if ($messages === []) {
            return response()->json(['reply' => 'Silakan tulis pertanyaan Anda terlebih dahulu.']);
        }

        $question = $this->lastUserQuestion($messages);
        $conversation = $this->conversationFor($request, $question);

        $this->record($conversation, 'user', $question);

        // Dokumen dicari dari SELURUH percakapan, bukan pesan terakhir saja:
        // "ya boleh" atas tawaran asisten tidak memuat satu pun kata yang bisa
        // dicari. Yang diberikan riwayat utuh dari klien, bukan $messages yang
        // sudah dipangkas untuk model — tawaran yang dirujuk "ya" bisa saja
        // berada di giliran yang terpangkas.
        $context = $service->buildFor($data['messages']);

        // Tidak ada satu pun potongan dokumen yang cocok: balas penolakan baku
        // TANPA memanggil model. Ini menutup satu kelas halusinasi seluruhnya —
        // tidak bergantung pada kepatuhan model — sekaligus menghemat biaya.
        if (! $context['matched']) {
            return $this->refuse($conversation, $service->refusal());
        }

        $apiKey = config('services.anthropic.key');

        if (blank($apiKey)) {
            Log::error('Chatbot: ANTHROPIC_API_KEY belum diisi di .env.');

            return $this->fallback($conversation, 'missing_api_key');
        }

        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])->timeout(60)->post($this->messagesUrl(), [
                'model' => config('services.anthropic.model'),
                'max_tokens' => (int) config('chatbot.grounded.max_tokens'),
                // JANGAN kirim temperature / top_p / top_k. Claude Sonnet 5
                // (dan Opus 4.7 ke atas) menolak parameter sampling apa pun
                // dengan 400 "`temperature` is deprecated for this model" —
                // dulu `temperature => 0` dikirim di sini dan SETIAP
                // pertanyaan jatuh ke balasan cadangan "asisten sedang sibuk".
                // Kutipan yang persis dijaga lewat instruksi di system prompt.
                'system' => $context['prompt'],
                'messages' => $messages,
            ]);
        } catch (ConnectionException $e) {
            // Timeout / DNS / jaringan mati. Tanpa catch ini request berakhir 500.
            Log::error('Chatbot: gagal menghubungi Anthropic.', ['error' => $e->getMessage()]);

            return $this->fallback($conversation, 'connection_failed');
        }

        $latency = (int) round((microtime(true) - $startedAt) * 1000);

        if ($response->failed()) {
            // Kegagalan di sini dulu ditelan tanpa jejak, sehingga penyebab
            // sebenarnya (kunci salah, saldo habis, model keliru) tidak terlihat.
            Log::error('Chatbot: Anthropic membalas error.', [
                'status' => $response->status(),
                'type' => $response->json('error.type'),
                'message' => $response->json('error.message'),
                'request_id' => $response->header('request-id'),
            ]);

            return $this->fallback(
                $conversation,
                $response->json('error.type') ?: 'upstream_error',
                $response->json('error.message'),
                $latency,
            );
        }

        // Penanda [SUMBER: …] di ujung jawaban dipotong SEBELUM apa pun
        // disimpan atau dikirim: riwayat yang dibuka ulang pun tidak boleh
        // memperlihatkannya.
        $answer = SourceMarker::strip(
            collect($response->json('content'))->where('type', 'text')->pluck('text')->implode("\n")
        );
        $reply = trim($answer['text']);

        // Jawaban yang isinya hanya penanda tidak punya kutipan untuk disumberi.
        $cited = $reply === ''
            ? null
            : $this->citedSources(
                $answer['markers'],
                $context,
                $reply,
                $service->refusal(),
                complete: $response->json('stop_reason') !== 'max_tokens',
            );

        $reply = $reply ?: 'Maaf, saya belum bisa memproses itu.';

        $message = $this->record($conversation, 'assistant', $reply, [
            'outcome' => $context['matched'] ? ChatbotMessage::ANSWERED : ChatbotMessage::NO_CONTEXT,
            'latency_ms' => $latency,
            'input_tokens' => $response->json('usage.input_tokens'),
            'output_tokens' => $response->json('usage.output_tokens'),
            'model' => $response->json('model') ?: config('services.anthropic.model'),
            'sources' => $cited['sources'] ?? [],
        ]);

        if ($cited !== null) {
            $this->logCitations($message->id, $context, $cited);
        }

        return response()->json([
            'reply' => $reply,
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'sources' => $cited['sources'] ?? [],
            'source_details' => $this->sourceDetails($cited['sources'] ?? [], $context),
        ]);
    }

    /**
     * Jawaban mengalir (Server-Sent Events).
     *
     * Pegawai melihat teks tumbuh kata demi kata, bukan layar kosong hingga
     * 60 detik. Baris jawaban dibuat lebih dulu agar id-nya bisa dikirim di
     * awal — tombol penilaian sudah aktif sebelum jawaban selesai.
     *
     * Peristiwa ke klien, berurutan:
     *
     *   meta         {conversation_id, message_id, sources}   paling awal
     *   delta        {text}                                    berulang
     *   sources      {sources: [judul …]}                      setelah teks selesai
     *   suggestions  {suggestions: [{label, question} …]}      setelah teks selesai
     *   error        {message, reply}                          bila gagal, menggantikan dua di atas
     *   done         {message_id, latency_ms}                  selalu terakhir
     *
     * `meta`, `error.reply`, dan isi `done` dipertahankan untuk aplikasi versi
     * lama yang sudah terpasang di ponsel pegawai: id pesan untuk tombol
     * penilaian dibaca dari sana, dan peristiwa yang tidak dikenal diabaikan.
     *
     * Sumber yang SAH adalah peristiwa `sources`: dokumen yang benar-benar
     * dikutip, menurut penanda [SUMBER: …] di ujung jawaban. `meta.sources`
     * dikirim sebelum jawaban ada, jadi isinya hanya bisa seluruh hasil
     * pencarian — dipertahankan demi bentuk peristiwanya, jangan ditampilkan.
     */
    public function stream(Request $request, ChatbotService $service)
    {
        $data = $request->validate($this->messageRules($request));

        $messages = $this->normalize($data['messages']);

        if ($messages === []) {
            return response()->json(['reply' => 'Silakan tulis pertanyaan Anda terlebih dahulu.'], 422);
        }

        $apiKey = config('services.anthropic.key');

        if (blank($apiKey)) {
            Log::error('Chatbot: ANTHROPIC_API_KEY belum diisi di .env.');

            return response()->json(['reply' => self::FALLBACK_REPLY], 503);
        }

        $question = $this->lastUserQuestion($messages);
        $conversation = $this->conversationFor($request, $question);
        $this->record($conversation, 'user', $question);

        // Sama seperti send(): pencarian membaca seluruh percakapan.
        $context = $service->buildFor($data['messages']);

        // Sama seperti jalur biasa: tanpa potongan dokumen yang cocok, model
        // tidak dipanggil sama sekali. Penolakannya tetap dialirkan lewat SSE
        // supaya klien menanganinya dengan alur yang sama.
        if (! $context['matched']) {
            $refusal = $service->refusal();
            $answer = $this->record($conversation, 'assistant', $refusal, [
                'outcome' => ChatbotMessage::NO_CONTEXT,
                'latency_ms' => 0,
                'sources' => [],
            ]);

            return response()->stream(
                fn () => $this->relayRefusal($conversation, $answer, $refusal),
                200,
                $this->streamHeaders(),
            );
        }

        $answer = $this->record($conversation, 'assistant', '', ['sources' => $context['sources']]);
        $refusal = $service->refusal();

        return response()->stream(
            fn () => $this->relay($apiKey, $messages, $context, $conversation, $answer, $refusal),
            200,
            $this->streamHeaders(),
        );
    }

    /** @return array<string, string> */
    protected function streamHeaders(): array
    {
        return [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            // Cegah Nginx menahan potongan di buffer — tanpa ini alirannya
            // sampai sekaligus di akhir dan efek mengalirnya hilang.
            'X-Accel-Buffering' => 'no',
        ];
    }

    /** Alirkan penolakan baku tanpa pernah menyentuh API model. */
    protected function relayRefusal(ChatbotConversation $conversation, ChatbotMessage $answer, string $refusal): void
    {
        $this->openStream();
        $this->emit('meta', [
            'conversation_id' => $conversation->id,
            'message_id' => $answer->id,
            'sources' => [],
        ]);
        $this->emit('delta', ['text' => $refusal]);
        $this->emit('sources', ['sources' => [], 'source_details' => []]);
        $this->emit('suggestions', ['suggestions' => []]);
        $this->emit('done', ['message_id' => $answer->id, 'latency_ms' => 0]);
    }

    /**
     * Teruskan aliran dari Anthropic ke klien, lalu simpan hasil + metrik.
     *
     * Yang diteruskan hanya teks (content_block_delta bertipe text_delta):
     * model 5.x berpikir lebih dulu, dan thinking_delta / signature_delta
     * bukan untuk dibaca pegawai.
     *
     * Aliran dianggap SELESAI hanya bila message_stop diterima. Koneksi hulu
     * yang putus di tengah dulu terbaca sebagai jawaban utuh — pegawai melihat
     * jawaban terpotong tanpa tanda apa pun. Kini klien menerima `error`, teks
     * yang sudah tampil tetap ada, dan koneksi ditutup rapi dengan `done`.
     */
    protected function relay(string $apiKey, array $messages, array $context, ChatbotConversation $conversation, ChatbotMessage $answer, string $refusal): void
    {
        $this->openStream();

        $this->emit('meta', [
            'conversation_id' => $conversation->id,
            'message_id' => $answer->id,
            'sources' => $context['sources'],
        ]);

        $startedAt = microtime(true);
        $text = '';    // seluruh teks dari hulu, termasuk penanda sumber
        $shown = '';   // yang benar-benar dikirim ke pegawai
        // Penanda [SUMBER: …] tiba sepotong demi sepotong di ujung aliran.
        // Penyaring ini menahan "[" yang masih mungkin menjadi awal penanda
        // dan tidak pernah meneruskannya — "[SUMB" tidak sempat tampil.
        $filter = new SourceMarkerStream;
        $usage = ['input_tokens' => null, 'output_tokens' => null];
        $model = config('services.anthropic.model');
        $stopReason = null;
        $complete = false; // message_stop diterima
        $failed = false;   // hulu menolak, mengirim galat, atau putus
        $aborted = false;  // pegawai menutup koneksi (tombol Hentikan)

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])
                // stream=true membuat Guzzle memakai StreamHandler: potongan
                // dibaca begitu tiba, bukan setelah jawaban utuh terunduh.
                // Batas waktunya berlaku PER PEMBACAAN — jawaban panjang tidak
                // terpotong, hulu yang macet tetap dihentikan.
                ->withOptions(['stream' => true])
                ->timeout(self::STREAM_IDLE_TIMEOUT)
                ->post($this->messagesUrl(), [
                    'model' => $model,
                    'max_tokens' => (int) config('chatbot.grounded.max_tokens'),
                    // Lihat catatan di send(): tanpa temperature / top_p / top_k.
                    'system' => $context['prompt'],
                    'messages' => $messages,
                    'stream' => true,
                ]);

            if ($response->failed()) {
                // Status saja tidak cukup: 400 karena parameter keliru dan 400
                // karena saldo habis terlihat sama di log. Badan galat masih
                // utuh di sini karena alirannya belum dibaca sama sekali.
                Log::error('Chatbot(stream): Anthropic membalas error.', [
                    'status' => $response->status(),
                    'type' => $response->json('error.type'),
                    'message' => $response->json('error.message'),
                    'request_id' => $response->header('request-id'),
                ]);
                $failed = true;
            } else {
                $body = $response->toPsrResponse()->getBody();
                $buffer = '';
                $lastWrite = microtime(true);

                while (! $complete && ! $failed && ! $body->eof()) {
                    $chunk = $body->read(2048);

                    if ($chunk === '' && $body->getMetadata('timed_out')) {
                        Log::error('Chatbot(stream): hulu diam melewati batas tunggu.', [
                            'detik' => self::STREAM_IDLE_TIMEOUT,
                        ]);
                        $failed = true;

                        break;
                    }

                    // Sisakan penggalan terakhir yang mungkin belum utuh.
                    $lines = explode("\n", $buffer.$chunk);
                    $buffer = array_pop($lines);

                    foreach ($lines as $line) {
                        $event = $this->upstreamEvent($line);

                        switch ($event['type'] ?? '') {
                            case 'message_start':
                                $model = $event['message']['model'] ?? $model;
                                $usage = $this->usage($usage, $event['message']['usage'] ?? []);
                                break;
                            case 'content_block_delta':
                                $piece = ($event['delta']['type'] ?? '') === 'text_delta'
                                    ? (string) ($event['delta']['text'] ?? '')
                                    : '';

                                if ($piece !== '') {
                                    $text .= $piece;
                                    $safe = $filter->push($piece);

                                    // Potongan yang seluruhnya tertahan tidak
                                    // dikirim sebagai delta kosong.
                                    if ($safe !== '') {
                                        $shown .= $safe;
                                        $this->emit('delta', ['text' => $safe]);
                                        $lastWrite = microtime(true);
                                    }
                                }
                                break;
                            case 'message_delta':
                                $usage = $this->usage($usage, $event['usage'] ?? []);
                                $stopReason = $event['delta']['stop_reason'] ?? $stopReason;
                                break;
                            case 'message_stop':
                                $complete = true;
                                break;
                            case 'error':
                                Log::error('Chatbot(stream): galat di tengah aliran.', ['event' => $event]);
                                $failed = true;
                                break;
                        }

                        // Satu pembacaan bisa memuat beberapa peristiwa: apa pun
                        // sesudah galat atau message_stop tidak diteruskan.
                        if ($failed || $complete) {
                            break;
                        }
                    }

                    // Model berpikir dulu sebelum menulis — bisa belasan detik
                    // tanpa teks. Komentar SSE menjaga proxy tetap mengalirkan.
                    if (microtime(true) - $lastWrite >= self::KEEPALIVE_SECONDS) {
                        $this->keepAlive();
                        $lastWrite = microtime(true);
                    }

                    // Pegawai menekan "Hentikan": berhenti membaca hulu supaya
                    // token tidak terus terbuang untuk jawaban yang tidak dibaca.
                    if (connection_aborted()) {
                        $aborted = true;

                        break;
                    }
                }

                if (! $complete && ! $failed && ! $aborted) {
                    Log::error('Chatbot(stream): aliran hulu berakhir sebelum selesai.', [
                        'karakter_diterima' => mb_strlen($text),
                    ]);
                    $failed = true;
                }

                $body->close();
            }
        } catch (ConnectionException $e) {
            Log::error('Chatbot(stream): gagal menghubungi Anthropic.', ['error' => $e->getMessage()]);
            $failed = true;
        } catch (\Throwable $e) {
            Log::error('Chatbot(stream): aliran terputus.', ['error' => $e->getMessage()]);
            $failed = true;
        }

        $latency = (int) round((microtime(true) - $startedAt) * 1000);

        // Yang masih ditahan penyaring pada titik ini pasti awal penanda —
        // utuh atau terpotong — dan dibuang di SEMUA jalur, termasuk aliran
        // yang putus di tengah penanda. Sisa yang aman (bila ada) masih
        // dikirim, supaya yang tersimpan sama dengan yang tampil.
        $tail = $filter->finish();

        if ($tail !== '' && ! $aborted) {
            $this->emit('delta', ['text' => $tail]);
        }

        // Yang disimpan adalah yang dilihat pegawai, bukan teks mentah dari
        // hulu: riwayat yang dibuka ulang tidak boleh memuat penanda.
        $shown = trim($shown.$tail);

        if ($stopReason === 'max_tokens') {
            Log::warning('Chatbot(stream): jawaban terpotong batas max_tokens.', ['message_id' => $answer->id]);
        }

        // Dihentikan pegawai: simpan apa yang sudah tampil. Tidak ada lagi
        // yang mendengarkan, jadi tidak ada peristiwa yang dikirim.
        if ($aborted) {
            $answer->update([
                'content' => $shown,
                'outcome' => $shown === '' ? null : ChatbotMessage::ANSWERED,
                'latency_ms' => $latency,
                'input_tokens' => $usage['input_tokens'],
                'output_tokens' => $usage['output_tokens'],
                'model' => $model,
            ]);

            return;
        }

        // Gagal SEBELUM ada teks: pesan cadangan menjadi jawabannya. Gagal
        // SETELAH teks sebagian tampil: teks itu dibiarkan apa adanya, dan
        // klien diberi tahu bahwa jawabannya terputus.
        $partial = $shown !== '';

        if (! $partial) {
            $shown = self::FALLBACK_REPLY;
            $failed = true;
        }

        // Sumber hanya untuk jawaban yang selesai: jawaban yang gagal tidak
        // menerima peristiwa `sources` sama sekali (kontrak aliran).
        $cited = $failed ? null : $this->citedSources(
            $filter->markers(),
            $context,
            $shown,
            $refusal,
            complete: $stopReason !== 'max_tokens',
        );

        $answer->update([
            'content' => $shown,
            'outcome' => $failed
                ? ChatbotMessage::FALLBACK
                : ($context['matched'] ? ChatbotMessage::ANSWERED : ChatbotMessage::NO_CONTEXT),
            'latency_ms' => $latency,
            'input_tokens' => $usage['input_tokens'],
            'output_tokens' => $usage['output_tokens'],
            'model' => $model,
        ] + ($cited === null ? [] : ['sources' => $cited['sources']]));

        if ($failed) {
            $note = $partial ? self::INTERRUPTED_NOTE : self::FALLBACK_REPLY;
            $this->emit('error', ['message' => $note, 'reply' => $note]);
        } else {
            $this->logCitations($answer->id, $context, $cited);

            // Chip lanjutan dari potongan yang ditemukan hanya menyesatkan di
            // bawah kalimat "tidak saya temukan" (Aturan 6).
            $refused = $cited['refused'];

            $this->emit('sources', [
                'sources' => $cited['sources'],
                'source_details' => $this->sourceDetails($cited['sources'], $context),
            ]);
            $this->emit('suggestions', ['suggestions' => $refused ? [] : $context['suggestions']]);
        }

        $this->emit('done', ['message_id' => $answer->id, 'latency_ms' => $latency]);
    }

    /**
     * Siapkan keluaran untuk SSE.
     *
     * Buffer milik PHP sendiri — output_buffering di php.ini (php-fpm lazimnya
     * 4096 byte) dan kompresi zlib — menahan potongan sampai penuh, sehingga
     * jawaban muncul sekaligus di akhir. Keduanya dilepas. Buffer milik pihak
     * lain (mis. penangkap keluaran saat pengujian) dibiarkan dan cukup
     * di-flush oleh emit().
     *
     * ignore_user_abort: saat pegawai menekan "Hentikan", skrip tetap sempat
     * menyimpan teks dan pemakaian token yang sudah diterima. Batas waktu
     * dinaikkan karena jawaban panjang bisa melewati max_execution_time
     * bawaan (30 detik) — di Windows, waktu menunggu jaringan ikut terhitung.
     */
    protected function openStream(): void
    {
        @set_time_limit(self::STREAM_TIME_LIMIT);
        ignore_user_abort(true);
        @ini_set('zlib.output_compression', '0');

        while (ob_get_level() > 0
            && in_array(ob_get_status()['name'] ?? '', ['default output handler', 'zlib output compression'], true)) {
            if (! @ob_end_flush()) {
                break;
            }
        }
    }

    /** Satu baris aliran hulu sebagai peristiwa, atau null bila bukan baris data. */
    protected function upstreamEvent(string $line): ?array
    {
        $line = trim($line);

        if (! str_starts_with($line, 'data:')) {
            return null;
        }

        $event = json_decode(trim(substr($line, 5)), true);

        return is_array($event) ? $event : null;
    }

    /**
     * Gabungkan pemakaian token dari message_start dan message_delta. Angka
     * pada message_delta adalah total AKHIR (kumulatif), jadi yang terakhir
     * menang.
     *
     * @param  array{input_tokens: ?int, output_tokens: ?int}  $usage
     * @return array{input_tokens: ?int, output_tokens: ?int}
     */
    protected function usage(array $usage, array $reported): array
    {
        foreach (['input_tokens', 'output_tokens'] as $key) {
            if (isset($reported[$key]) && is_numeric($reported[$key])) {
                $usage[$key] = (int) $reported[$key];
            }
        }

        return $usage;
    }

    /**
     * Sumber untuk satu jawaban yang selesai — dipakai /send dan /stream.
     *
     * Dasarnya penanda [SUMBER: …] dari model (SourceMarker::sources()),
     * ditambah satu aturan: jawaban berupa penolakan baku (Aturan 6) tidak
     * bersumber apa pun, baik model menulis [SUMBER: -] maupun lupa menulis
     * penandanya. Pencarian bisa "menemukan" potongan lewat kata umum, dan
     * sumber di bawah kalimat "tidak saya temukan" hanya menyesatkan.
     *
     * @param  list<array{text: string, closed: bool}>  $markers
     * @return array{sources: list<string>, declared: list<int>, status: string, fallback: bool, refused: bool}
     */
    protected function citedSources(array $markers, array $context, string $text, string $refusal, bool $complete): array
    {
        $cited = SourceMarker::sources($markers, $context['citations'] ?? [], $context['sources'], $complete);
        $cited['refused'] = $this->isRefusal($text, $refusal);

        if ($cited['refused']) {
            $cited['sources'] = [];
        }

        return $cited;
    }

    /**
     * Keterangan berlaku tiap sumber, sejajar dengan daftar `sources`.
     *
     * `sources` sendiri tetap daftar judul — bentuknya dibaca aplikasi yang
     * sudah terpasang. Nomor dokumen dan tanggal berlakunya dikirim di
     * sampingnya, satu objek per judul dengan urutan yang sama; entri tanpa
     * dokumen induk bernilai null.
     *
     * @param  list<string>  $sources
     * @return list<array{title: string, nomor_dokumen: ?string, berlaku_sejak: ?string}>
     */
    protected function sourceDetails(array $sources, array $context): array
    {
        return array_map(fn (string $title) => ['title' => $title] + (
            $context['source_details'][$title] ?? ['nomor_dokumen' => null, 'berlaku_sejak' => null]
        ), $sources);
    }

    /**
     * Catatan diagnosis (debug): dokumen yang dikirim ke model dibandingkan
     * dengan dokumen yang ia nyatakan dipakai.
     *
     * `unused` yang besar dan terus-menerus berarti pencarian menarik masuk
     * entri yang tidak pernah dipakai — bukti untuk menyetel pencarian kelak.
     * Penanda yang tidak ada atau tidak terbaca juga tercatat di sini, supaya
     * kepatuhan model terhadap penanda bisa dipantau.
     *
     * @param  array{sources: list<string>, declared: list<int>, status: string, fallback: bool, refused: bool}  $cited
     */
    protected function logCitations(int $messageId, array $context, array $cited): void
    {
        $retrieved = array_keys($context['citations'] ?? []);

        // Selisih hanya bermakna bila model memang menyatakan sesuatu.
        $stated = ! $cited['fallback'] || $cited['status'] === 'unknown_ids';

        Log::debug(
            $cited['fallback'] && ! $cited['refused']
                ? 'Chatbot: penanda sumber tidak ada/tidak terbaca — seluruh hasil pencarian dipakai sebagai sumber.'
                : 'Chatbot: sumber jawaban.',
            [
                'message_id' => $messageId,
                'status' => $cited['status'],
                'refused' => $cited['refused'],
                'retrieved' => $retrieved,
                'declared' => $cited['declared'],
                'unused' => $stated ? array_values(array_diff($retrieved, $cited['declared'])) : null,
                'unknown' => $stated ? array_values(array_diff($cited['declared'], $retrieved)) : null,
                'sources' => $cited['sources'],
            ],
        );
    }

    /** Jawaban model berupa penolakan baku (Aturan 6)? */
    protected function isRefusal(string $text, string $refusal): bool
    {
        $opening = trim(explode('.', $refusal, 2)[0]);

        return $opening !== '' && str_starts_with(ltrim($text, " \t\n\"“"), $opening);
    }

    /** Endpoint Messages API. ANTHROPIC_BASE_URL dapat mengarahkannya ke gateway atau proxy. */
    protected function messagesUrl(): string
    {
        return rtrim((string) config('services.anthropic.base_url'), '/').'/v1/messages';
    }

    /** Kirim satu peristiwa SSE dan dorong keluar dari buffer. */
    protected function emit(string $event, array $payload): void
    {
        echo 'event: '.$event."\n";
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE)."\n\n";

        $this->flushOutput();
    }

    /** Komentar SSE — diabaikan klien, tetapi menjaga koneksi tetap hidup. */
    protected function keepAlive(): void
    {
        echo ": keepalive\n\n";

        $this->flushOutput();
    }

    protected function flushOutput(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }

        @flush();
    }

    /** Riwayat percakapan milik pegawai sendiri — untuk daftar di aplikasi. */
    public function conversations(Request $request)
    {
        return response()->json(
            ChatbotConversation::where('user_id', $request->user()->id)
                ->latest('last_message_at')
                ->limit(50)
                ->get()
                ->map(fn ($c) => [
                    'id' => $c->id,
                    'title' => $c->title,
                    'message_count' => $c->message_count,
                    // ISO8601 lengkap dengan offset +07:00, bukan +00:00:
                    // klien menampilkannya apa adanya tanpa perlu tahu bahwa
                    // penyimpanannya UTC.
                    'last_message_at' => $c->last_message_at
                        ?->copy()->timezone(config('chatbot.timezone'))->toIso8601String(),
                ])
        );
    }

    /** Isi satu percakapan milik sendiri — dipakai saat membuka riwayat. */
    public function conversation(Request $request, ChatbotConversation $conversation)
    {
        abort_unless($conversation->user_id === $request->user()->id, 403);

        return response()->json([
            'id' => $conversation->id,
            'title' => $conversation->title,
            'messages' => $conversation->messages()->orderBy('id')->get()
                ->filter(fn ($m) => trim((string) $m->content) !== '')
                ->values()
                ->map(fn ($m) => [
                    'id' => $m->id,
                    'role' => $m->role,
                    'content' => $m->content,
                    'feedback' => $m->feedback,
                ]),
        ]);
    }

    /**
     * Balas penolakan baku tanpa memanggil model.
     *
     * Dicatat sebagai NO_CONTEXT supaya tetap muncul di daftar "Celah
     * Pengetahuan" pada halaman pemantauan — pertanyaan yang ditolak justru
     * daftar kerja paling berguna bagi admin.
     */
    protected function refuse(ChatbotConversation $conversation, string $refusal)
    {
        $message = $this->record($conversation, 'assistant', $refusal, [
            'outcome' => ChatbotMessage::NO_CONTEXT,
            'latency_ms' => 0,
            'sources' => [],
        ]);

        return response()->json([
            'reply' => $refusal,
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'sources' => [],
            'source_details' => [],
        ]);
    }

    /** Umpan balik pegawai atas satu jawaban — bahan utama pemantauan mutu. */
    public function feedback(Request $request, ChatbotMessage $message)
    {
        $data = $request->validate([
            'feedback' => 'required|in:up,down',
        ]);

        // Hanya pemilik percakapan yang boleh menilai jawabannya.
        abort_unless(
            $message->conversation && $message->conversation->user_id === $request->user()->id,
            403,
        );

        abort_unless($message->role === 'assistant', 422, 'Hanya jawaban asisten yang bisa dinilai.');

        $message->update(['feedback' => $data['feedback']]);

        return response()->json(['ok' => true, 'feedback' => $message->feedback]);
    }

    /**
     * Aturan validasi bersama /send dan /stream.
     *
     * Keduanya dulu menyalin aturan yang sama persis, dan aturan itulah yang
     * memutus percakapan — memperbaikinya di satu tempat saja akan menyisakan
     * jalur yang lain tetap rusak.
     *
     * @return array<string, mixed>
     */
    protected function messageRules(Request $request): array
    {
        return [
            'messages' => 'required|array|min:1|max:40',
            'messages.*.role' => 'required|in:user,assistant',
            'messages.*.content' => ['required', 'string', $this->contentRule($request)],
            'conversation_id' => 'nullable|integer',
        ];
    }

    /**
     * Batas panjang satu pesan — berbeda menurut penulisnya.
     *
     * Batas 4.000 karakter dulu berlaku untuk SEMUA pesan. Itu masuk akal
     * untuk pertanyaan yang diketik pegawai, tetapi giliran "assistant" adalah
     * jawaban kita sendiri yang dikirim balik sebagai riwayat. Sejak jawaban
     * jobdesc lengkap (sepuluh bagian, dikutip utuh) panjangnya wajar menembus
     * 8.000 karakter, sehingga SETIAP pertanyaan lanjutan ditolak 422 dan
     * pengguna melihat "Asisten sedang bermasalah" — percakapan mati total
     * hanya karena bot menjawab dengan lengkap.
     */
    protected function contentRule(Request $request): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($request) {
            $index = explode('.', $attribute)[1] ?? '';
            $limit = $request->input("messages.{$index}.role") === 'assistant'
                ? (int) config('chatbot.history.assistant_max_chars')
                : (int) config('chatbot.history.user_max_chars');

            if (mb_strlen($value) > $limit) {
                $fail("Isi pesan tidak boleh lebih dari {$limit} karakter.");
            }
        };
    }

    /**
     * Pertanyaan giliran ini: pesan TERAKHIR yang ditulis pengguna.
     *
     * Riwayat yang dikirim klien lazimnya berakhir pada pesan pengguna, tetapi
     * jangan diandalkan — bila giliran terakhir milik asisten, pencarian
     * dokumen akan dijalankan atas jawaban kami sendiri, bukan atas pertanyaan.
     *
     * @param  list<array{role:string, content:string}>  $messages
     */
    protected function lastUserQuestion(array $messages): string
    {
        foreach (array_reverse($messages) as $message) {
            if ($message['role'] === 'user') {
                return (string) $message['content'];
            }
        }

        return (string) (end($messages)['content'] ?? '');
    }

    /**
     * Rapikan riwayat sebelum dikirim ke model.
     *
     * Anthropic menolak daftar kosong dan mensyaratkan giliran diawali user,
     * jadi keduanya dipastikan di satu tempat agar `send` dan `stream` sama.
     *
     * @return list<array{role:string, content:string}>
     */
    protected function normalize(array $messages): array
    {
        $messages = collect($messages)
            ->skipUntil(fn ($m) => $m['role'] === 'user')
            ->values()->all();

        $maxTurns = max(2, (int) config('chatbot.history.max_turns'));

        if (count($messages) > $maxTurns) {
            $messages = array_slice($messages, -$maxTurns);
            // Potongan bisa jatuh pada giliran assistant; rapikan lagi.
            $messages = collect($messages)->skipUntil(fn ($m) => $m['role'] === 'user')->values()->all();
        }

        return $this->fitBudget($messages);
    }

    /**
     * Batasi ukuran riwayat, membuang giliran TERTUA lebih dulu.
     *
     * Menaikkan batas panjang pesan saja tidak cukup: satu jawaban jobdesc
     * ±8.000 karakter, dan enam giliran terakhir bisa membawa puluhan ribu
     * karakter riwayat ke SETIAP pertanyaan berikutnya — mahal, lambat, dan
     * tidak menambah mutu jawaban karena bahan jawaban selalu diambil ulang
     * dari dokumen.
     *
     * Yang terbaru dipertahankan lebih dulu: justru giliran terakhir yang
     * dipakai pengguna untuk bertanya lanjutan ("jelaskan poin 3").
     *
     * @param  list<array{role:string, content:string}>  $messages
     * @return list<array{role:string, content:string}>
     */
    protected function fitBudget(array $messages): array
    {
        $budget = (int) config('chatbot.history.char_budget');

        if ($budget <= 0 || $messages === []) {
            return $messages;
        }

        $kept = [];
        $used = 0;

        foreach (array_reverse($messages) as $message) {
            $length = mb_strlen((string) $message['content']);

            if ($used + $length > $budget) {
                // Giliran terbaru sendirian melebihi anggaran: pertahankan
                // awalnya — di situ letak pokok jawabannya.
                if ($kept === []) {
                    $message['content'] = mb_substr((string) $message['content'], 0, $budget);
                    $kept[] = $message;
                }

                break;
            }

            $used += $length;
            $kept[] = $message;
        }

        // Anthropic mensyaratkan giliran pertama milik user.
        return collect(array_reverse($kept))
            ->skipUntil(fn ($m) => $m['role'] === 'user')
            ->values()->all();
    }

    /** Lanjutkan percakapan yang ada, atau mulai yang baru. */
    protected function conversationFor(Request $request, string $question): ChatbotConversation
    {
        $user = $request->user();
        $id = $request->integer('conversation_id');

        if ($id) {
            $existing = ChatbotConversation::where('id', $id)
                ->where('user_id', $user->id)
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        return ChatbotConversation::create([
            'user_id' => $user->id,
            'role' => $user->role ?? 'staff',
            'title' => ChatbotConversation::titleFrom($question),
        ]);
    }

    protected function record(ChatbotConversation $conversation, string $role, string $content, array $extra = []): ChatbotMessage
    {
        $message = $conversation->messages()->create([
            'role' => $role,
            'content' => $content,
        ] + $extra);

        $conversation->forceFill([
            'message_count' => $conversation->messages()->count(),
            'last_message_at' => now(),
        ])->save();

        return $message;
    }

    /**
     * Balasan cadangan. Detail teknis hanya disertakan saat APP_DEBUG=true agar
     * pesan galat upstream tidak bocor ke pengguna di produksi.
     */
    private function fallback(
        ChatbotConversation $conversation,
        string $reason,
        ?string $detail = null,
        ?int $latency = null,
    ) {
        $message = $this->record($conversation, 'assistant', self::FALLBACK_REPLY, [
            'outcome' => ChatbotMessage::FALLBACK,
            'latency_ms' => $latency,
            'sources' => [],
        ]);

        $payload = [
            'reply' => self::FALLBACK_REPLY,
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
        ];

        if (config('app.debug')) {
            $payload['debug'] = array_filter(['reason' => $reason, 'detail' => $detail]);
        }

        return response()->json($payload);
    }
}
