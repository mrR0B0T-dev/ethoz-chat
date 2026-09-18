<?php

namespace App\Http\Controllers;

use App\Models\ChatbotConversation;
use App\Models\ChatbotMessage;
use App\Services\ChatbotService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ChatbotController extends Controller
{
    /** Balasan cadangan saat asisten tidak bisa dihubungi. */
    private const FALLBACK_REPLY = 'Maaf, asisten sedang sibuk. Coba lagi sebentar.';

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

        $context = $service->build($question);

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
            ])->timeout(60)->post('https://api.anthropic.com/v1/messages', [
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

        $reply = collect($response->json('content'))
            ->where('type', 'text')->pluck('text')->implode("\n");
        $reply = trim($reply) ?: 'Maaf, saya belum bisa memproses itu.';

        $message = $this->record($conversation, 'assistant', $reply, [
            'outcome' => $context['matched'] ? ChatbotMessage::ANSWERED : ChatbotMessage::NO_CONTEXT,
            'latency_ms' => $latency,
            'input_tokens' => $response->json('usage.input_tokens'),
            'output_tokens' => $response->json('usage.output_tokens'),
            'model' => $response->json('model') ?: config('services.anthropic.model'),
            'sources' => $context['sources'],
        ]);

        return response()->json([
            'reply' => $reply,
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'sources' => $context['sources'],
        ]);
    }

    /**
     * Jawaban mengalir (Server-Sent Events).
     *
     * Pegawai melihat teks tumbuh kata demi kata, bukan layar kosong hingga
     * 60 detik. Baris jawaban dibuat lebih dulu agar id-nya bisa dikirim di
     * awal — tombol penilaian sudah aktif sebelum jawaban selesai.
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

        $context = $service->build($question);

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

        return response()->stream(
            fn () => $this->relay($apiKey, $messages, $context, $conversation, $answer),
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
        $this->emit('meta', [
            'conversation_id' => $conversation->id,
            'message_id' => $answer->id,
            'sources' => [],
        ]);
        $this->emit('delta', ['text' => $refusal]);
        $this->emit('done', ['message_id' => $answer->id, 'latency_ms' => 0]);
    }

    /** Teruskan aliran dari Anthropic ke klien, lalu simpan hasil + metrik. */
    protected function relay(string $apiKey, array $messages, array $context, ChatbotConversation $conversation, ChatbotMessage $answer): void
    {
        $this->emit('meta', [
            'conversation_id' => $conversation->id,
            'message_id' => $answer->id,
            'sources' => $context['sources'],
        ]);

        $startedAt = microtime(true);
        $text = '';
        $inputTokens = null;
        $outputTokens = null;
        $model = config('services.anthropic.model');
        $failed = false;

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])->withOptions(['stream' => true])->timeout(120)
                ->post('https://api.anthropic.com/v1/messages', [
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

                while (! $body->eof()) {
                    $buffer .= $body->read(2048);

                    // Sisakan penggalan terakhir yang mungkin belum utuh.
                    $lines = explode("\n", $buffer);
                    $buffer = array_pop($lines);

                    foreach ($lines as $line) {
                        $line = trim($line);
                        if (! str_starts_with($line, 'data:')) {
                            continue;
                        }

                        $event = json_decode(trim(substr($line, 5)), true);
                        if (! is_array($event)) {
                            continue;
                        }

                        $type = $event['type'] ?? '';

                        if ($type === 'content_block_delta' && isset($event['delta']['text'])) {
                            $piece = (string) $event['delta']['text'];
                            $text .= $piece;
                            $this->emit('delta', ['text' => $piece]);
                        } elseif ($type === 'message_start') {
                            $inputTokens = $event['message']['usage']['input_tokens'] ?? null;
                            $model = $event['message']['model'] ?? $model;
                        } elseif ($type === 'message_delta') {
                            $outputTokens = $event['usage']['output_tokens'] ?? $outputTokens;
                        } elseif ($type === 'error') {
                            Log::error('Chatbot(stream): galat di tengah aliran.', ['event' => $event]);
                            $failed = true;
                        }
                    }
                }
            }
        } catch (ConnectionException $e) {
            Log::error('Chatbot(stream): gagal menghubungi Anthropic.', ['error' => $e->getMessage()]);
            $failed = true;
        } catch (\Throwable $e) {
            Log::error('Chatbot(stream): aliran terputus.', ['error' => $e->getMessage()]);
            $failed = true;
        }

        $latency = (int) round((microtime(true) - $startedAt) * 1000);
        $text = trim($text);

        // Aliran yang gagal SEBELUM ada teks dibalas pesan cadangan; bila teks
        // sudah sebagian tampil, biarkan apa adanya agar tidak menghilang.
        if ($text === '') {
            $text = self::FALLBACK_REPLY;
            $failed = true;
        }

        $answer->update([
            'content' => $text,
            'outcome' => $failed
                ? ChatbotMessage::FALLBACK
                : ($context['matched'] ? ChatbotMessage::ANSWERED : ChatbotMessage::NO_CONTEXT),
            'latency_ms' => $latency,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'model' => $model,
        ]);

        if ($failed) {
            $this->emit('error', ['reply' => $text]);
        }

        $this->emit('done', ['message_id' => $answer->id, 'latency_ms' => $latency]);
    }

    /** Kirim satu peristiwa SSE dan dorong keluar dari buffer. */
    protected function emit(string $event, array $payload): void
    {
        echo 'event: '.$event."\n";
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE)."\n\n";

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
