// Pembaca aliran SSE di ChatbotService, diuji terhadap klien HTTP tiruan.
//
// Badan aliran sengaja dipotong-potong kecil (7 byte) supaya baris — dan
// karakter multibyte seperti "—" — terbelah di antara paket, seperti yang
// terjadi di jaringan sungguhan.

import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:ethoz_chat/ethoz_chatbot.dart';

String _event(String name, Map<String, dynamic> data) =>
    'event: $name\ndata: ${jsonEncode(data)}\n\n';

/// Klien tiruan yang membalas [body] dalam potongan [chunkSize] byte.
ChatbotService _serviceReturning(
  String body, {
  int status = 200,
  int chunkSize = 7,
  void Function(http.BaseRequest request, String requestBody)? onRequest,
}) {
  return ChatbotService(
    clientFactory: () => MockClient.streaming((request, bodyStream) async {
      onRequest?.call(request, await bodyStream.bytesToString());

      final bytes = utf8.encode(body);
      final chunks = [
        for (var i = 0; i < bytes.length; i += chunkSize)
          bytes.sublist(i, (i + chunkSize).clamp(0, bytes.length)),
      ];

      return http.StreamedResponse(Stream.fromIterable(chunks), status);
    }),
  );
}

const _ask = [ChatMessage('user', 'Apa wewenang Staff Driver?')];

void main() {
  test('peristiwa dibaca utuh walau terbelah antar paket', () async {
    final body = [
      _event('meta', {'conversation_id': 7, 'message_id': 12, 'sources': []}),
      ': keepalive\n\n',
      _event('delta', {'text': '**Perihal: Wewenang** — '}),
      _event('delta', {'text': 'Dapat mengusulkan pengisian bahan bakar.'}),
      _event('sources', {
        'sources': ['JOB DESCRIPTION — STAFF DRIVER — Aditia Pradana'],
      }),
      _event('suggestions', {
        'suggestions': [
          {
            'label': 'Kualifikasi Umum',
            'question': 'Apa kualifikasi umum Staff Driver?',
          },
          {'label': '', 'question': 'tanpa label dilewati'},
        ],
      }),
      _event('done', {'message_id': 12, 'latency_ms': 900}),
    ].join();

    final chunks = await _serviceReturning(body).stream(_ask).toList();

    expect(chunks.map((c) => c.type).toList(), [
      'meta',
      'delta',
      'delta',
      'sources',
      'suggestions',
      'done',
    ]);
    expect(chunks[1].text, '**Perihal: Wewenang** — ');
    expect(chunks[3].sources, [
      'JOB DESCRIPTION — STAFF DRIVER — Aditia Pradana',
    ]);
    expect(chunks[4].suggestions.single.label, 'Kualifikasi Umum');
    expect(
      chunks[4].suggestions.single.question,
      'Apa kualifikasi umum Staff Driver?',
    );
  });

  test('aliran yang berakhir tanpa done dilaporkan sebagai putus', () async {
    final body = [
      _event('meta', {'conversation_id': 7, 'message_id': 12}),
      _event('delta', {'text': 'Bagian pertama. '}),
    ].join();

    final received = <ChatChunk>[];
    Object? failure;

    try {
      await for (final chunk in _serviceReturning(body).stream(_ask)) {
        received.add(chunk);
      }
    } catch (e) {
      failure = e;
    }

    expect(received.map((c) => c.type), ['meta', 'delta']);
    expect(failure, isA<ChatbotException>());
    expect(
      (failure! as ChatbotException).userMessage,
      'Koneksi ke asisten terputus sebelum jawaban selesai.',
    );
  });

  test('galat dari server diteruskan lalu aliran selesai normal', () async {
    final body = [
      _event('delta', {'text': 'Sebagian.'}),
      _event('error', {
        'message': 'Jawaban terputus sebelum selesai. Silakan coba lagi.',
        'reply': 'Jawaban terputus sebelum selesai. Silakan coba lagi.',
      }),
      _event('done', {'message_id': 3}),
    ].join();

    final chunks = await _serviceReturning(body).stream(_ask).toList();

    expect(chunks[1].type, 'error');
    expect(
      chunks[1].errorMessage,
      'Jawaban terputus sebelum selesai. Silakan coba lagi.',
    );
    expect(chunks.last.type, 'done');
  });

  test('galat versi server lama hanya membawa reply', () {
    const chunk = ChatChunk('error', {'reply': 'Maaf, asisten sedang sibuk.'});

    expect(chunk.errorMessage, 'Maaf, asisten sedang sibuk.');
  });

  test('permintaan meminta text/event-stream dan membawa riwayat', () async {
    late http.BaseRequest sent;
    late String sentBody;

    await _serviceReturning(
      _event('done', {}),
      onRequest: (request, body) {
        sent = request;
        sentBody = body;
      },
    ).stream(_ask, conversationId: 7).toList();

    expect(sent.method, 'POST');
    expect(sent.url.path, '/api/chatbot/stream');
    expect(sent.headers['Accept'], 'text/event-stream');
    expect(jsonDecode(sentBody), {
      'messages': [
        {'role': 'user', 'content': 'Apa wewenang Staff Driver?'},
      ],
      'conversation_id': 7,
    });
  });

  test('sesi berakhir dilaporkan dengan pesan yang jelas', () async {
    expect(
      _serviceReturning('', status: 401).stream(_ask).toList(),
      throwsA(
        isA<ChatbotException>().having(
          (e) => e.userMessage,
          'userMessage',
          'Sesi Anda telah berakhir. Silakan masuk kembali.',
        ),
      ),
    );
  });
}
