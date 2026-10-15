// Smoke test layar Ethoz Chat.
//
// Memakai service tiruan agar tidak memanggil backend sungguhan.

import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart' show SystemChannels;
import 'package:flutter_test/flutter_test.dart';

import 'package:ethoz_chat/ethoz_chatbot.dart';

/// Service tiruan: mengalirkan jawaban tanpa jaringan.
class _FakeChatbotService extends ChatbotService {
  /// Percakapan yang diterima tiap panggilan — untuk memastikan giliran
  /// berikutnya menyambung, bukan memulai percakapan baru.
  final List<int?> seenConversationIds = [];
  final List<({int id, String value})> ratings = [];
  final List<List<ChatMessage>> sentHistories = [];
  int _nextMessageId = 100;

  /// Potongan yang dikirim; bisa diganti per test.
  List<String> pieces = ['Cuti tahunan ', '**12 hari** kerja per tahun.'];

  @override
  Stream<ChatChunk> stream(
    List<ChatMessage> messages, {
    int? conversationId,
  }) async* {
    seenConversationIds.add(conversationId);
    sentHistories.add(List.of(messages));

    final id = _nextMessageId++;
    yield ChatChunk('meta', {'conversation_id': 7, 'message_id': id});

    for (final p in pieces) {
      yield ChatChunk('delta', {'text': p});
    }

    yield ChatChunk('done', {'message_id': id});
  }

  @override
  Future<bool> rate(int messageId, String value) async {
    ratings.add((id: messageId, value: value));
    return true;
  }

  @override
  Future<List<ConversationSummary>> conversations() async =>
      const [ConversationSummary(3, 'Pertanyaan lama soal cuti', 4)];

  @override
  Future<List<ChatMessage>> conversation(int id) async => const [
        ChatMessage('user', 'Pertanyaan lama soal cuti'),
        ChatMessage('assistant', 'Jawaban lama.', id: 55),
      ];
}

/// Aliran yang gagal dibuka; layar harus jatuh ke jalur tanpa aliran.
class _StreamFailsService extends _FakeChatbotService {
  bool sendCalled = false;

  @override
  Stream<ChatChunk> stream(
    List<ChatMessage> messages, {
    int? conversationId,
  }) async* {
    throw const ChatbotException('tidak dipakai', 'SSE diblokir');
  }

  @override
  Future<ChatReply> send(
    List<ChatMessage> messages, {
    int? conversationId,
  }) async {
    sendCalled = true;
    return const ChatReply('Jawaban lewat jalur cadangan.',
        conversationId: 9, messageId: 42);
  }
}

/// Baik aliran maupun jalur cadangan gagal.
class _AllFailService extends _StreamFailsService {
  @override
  Future<ChatReply> send(
    List<ChatMessage> messages, {
    int? conversationId,
  }) async {
    throw const ChatbotException(
        'Sesi Anda telah berakhir. Silakan masuk kembali.', 'HTTP 401');
  }
}

/// Aliran diblokir; jalur cadangan menjawab lengkap dengan sumbernya.
class _FallbackWithSourcesService extends _StreamFailsService {
  @override
  Future<ChatReply> send(
    List<ChatMessage> messages, {
    int? conversationId,
  }) async {
    sendCalled = true;
    return const ChatReply(
      'Jawaban lewat jalur cadangan.',
      conversationId: 9,
      messageId: 43,
      sources: ['PEDOMAN PELAKSANAAN - Presensi 2023'],
      sourceDetails: {
        'PEDOMAN PELAKSANAAN - Presensi 2023': SourceDetail(
          berlakuSejak: '2023-07-01',
        ),
      },
    );
  }
}

/// Aliran yang ditentukan per giliran: setiap langkah berupa ChatChunk
/// yang dikirim, atau Exception yang dilempar di tengah aliran.
class _ScriptedService extends _StreamFailsService {
  _ScriptedService(this.turns);

  final List<List<Object>> turns;
  int _turn = 0;

  @override
  Stream<ChatChunk> stream(
    List<ChatMessage> messages, {
    int? conversationId,
  }) async* {
    sentHistories.add(List.of(messages));
    final script = _turn < turns.length ? turns[_turn] : const <Object>[];
    _turn++;

    for (final step in script) {
      if (step is ChatChunk) yield step;
      if (step is Exception) throw step;
    }
  }
}

/// Aliran yang potongannya dikirim langsung oleh pengujian.
class _ControlledService extends _FakeChatbotService {
  _ControlledService(this._source);

  final Stream<ChatChunk> _source;

  @override
  Stream<ChatChunk> stream(
    List<ChatMessage> messages, {
    int? conversationId,
  }) =>
      _source;
}

const _meta = ChatChunk('meta', {'conversation_id': 7, 'message_id': 21});
const _done = ChatChunk('done', {'message_id': 21});

ChatChunk _delta(String text) => ChatChunk('delta', {'text': text});

const _sources = ChatChunk('sources', {
  'sources': ['JOB DESCRIPTION — STAFF DRIVER — Aditia Pradana'],
});

const _suggestions = ChatChunk('suggestions', {
  'suggestions': [
    {'label': 'Wewenang', 'question': 'Apa wewenang Staff Driver?'},
    {'label': 'Kualifikasi Umum', 'question': 'Apa kualifikasi umum Staff Driver?'},
  ],
});

void main() {
  Widget wrap(ChatbotService service) =>
      MaterialApp(home: EthozChatbotScreen(service: service));

  Future<void> ask(WidgetTester tester, String text) async {
    await tester.enterText(find.byType(TextField), text);
    await tester.testTextInput.receiveAction(TextInputAction.send);
    await tester.pumpAndSettle();
  }

  testWidgets('layar pembuka menampilkan sapaan dan saran', (tester) async {
    await tester.pumpWidget(wrap(_FakeChatbotService()));

    expect(find.text('Ethoz Chat'), findsOneWidget);
    expect(find.text('Halo, saya Ethoz Chat'), findsOneWidget);
    expect(find.text('Berapa hak cuti tahunan?'), findsOneWidget);
  });

  testWidgets('jawaban yang mengalir tampil sebagai markdown', (tester) async {
    final service = _FakeChatbotService();
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Berapa hak cuti?');

    expect(find.text('Berapa hak cuti?'), findsOneWidget);
    // MarkdownBody dengan selectable:true merender lewat EditableText, bukan
    // Text biasa — findRichText membuat pencarian menembus keduanya.
    expect(
      find.textContaining('12 hari kerja per tahun.', findRichText: true),
      findsWidgets,
    );
  });

  testWidgets('giliran berikutnya menyambung percakapan yang sama', (tester) async {
    final service = _FakeChatbotService();
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Pertanyaan pertama');
    await ask(tester, 'Pertanyaan kedua');

    expect(service.seenConversationIds, [null, 7]);
  });

  testWidgets('pegawai bisa menilai jawaban', (tester) async {
    final service = _FakeChatbotService();
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Berapa hak cuti?');
    await tester.tap(find.byIcon(Icons.thumb_up_outlined));
    await tester.pumpAndSettle();

    expect(service.ratings.single.value, 'up');
    expect(find.text('Terima kasih atas masukannya'), findsOneWidget);
  });

  testWidgets('jawaban bisa diminta ulang', (tester) async {
    final service = _FakeChatbotService();
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Berapa hak cuti?');
    await tester.tap(find.byIcon(Icons.refresh_rounded));
    await tester.pumpAndSettle();

    // Dua kali memanggil aliran, dan jawaban lama tidak menumpuk.
    expect(service.seenConversationIds.length, 2);
    expect(service.sentHistories.last.where((m) => m.isBot), isEmpty);
  });

  testWidgets('percakapan baru mengosongkan layar', (tester) async {
    await tester.pumpWidget(wrap(_FakeChatbotService()));

    await ask(tester, 'Berapa hak cuti?');
    expect(find.text('Halo, saya Ethoz Chat'), findsNothing);

    await tester.tap(find.byIcon(Icons.add_rounded));
    await tester.pumpAndSettle();

    expect(find.text('Halo, saya Ethoz Chat'), findsOneWidget);
  });

  testWidgets('riwayat bisa dibuka dan dimuat', (tester) async {
    await tester.pumpWidget(wrap(_FakeChatbotService()));

    await tester.tap(find.byIcon(Icons.history_rounded));
    await tester.pumpAndSettle();
    expect(find.text('Riwayat percakapan'), findsOneWidget);

    await tester.tap(find.text('Pertanyaan lama soal cuti'));
    await tester.pumpAndSettle();

    expect(find.text('Pertanyaan lama soal cuti'), findsOneWidget);
  });

  testWidgets('aliran yang diblokir jatuh ke jalur cadangan', (tester) async {
    final service = _StreamFailsService();
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Halo');

    expect(service.sendCalled, isTrue);
    expect(find.textContaining('jalur cadangan', findRichText: true), findsWidgets);
  });

  testWidgets('menampilkan pesan galat yang spesifik saat semua gagal', (tester) async {
    await tester.pumpWidget(wrap(_AllFailService()));

    await ask(tester, 'Halo');

    expect(
      find.textContaining('Sesi Anda telah berakhir', findRichText: true),
      findsWidgets,
    );
  });

  testWidgets('sapaan pembuka tidak bisa dinilai', (tester) async {
    await tester.pumpWidget(wrap(_FakeChatbotService()));

    expect(find.byIcon(Icons.thumb_up_outlined), findsNothing);
  });

  // ── Sumber, chip lanjutan, dan kegagalan di tengah aliran ──────

  // Sumber = dokumen yang benar-benar dikutip, urut dari yang paling
  // diandalkan. Dulu semuanya digabung jadi satu baris berelipsis, sehingga
  // sumber yang dikutip bisa tersembunyi di baliknya.

  const pedoman = 'PEDOMAN PELAKSANAAN - Presensi 2023';
  const jobdesc = 'JOB DESCRIPTION — STAFF DRIVER — Aditia Pradana';

  ChatChunk sourcesOf(List<String> titles) =>
      ChatChunk('sources', {'sources': titles});

  testWidgets('setiap sumber tampil di barisnya sendiri, urut, dipersingkat',
      (tester) async {
    final service = _ScriptedService([
      [_meta, _delta('Jawaban.'), sourcesOf([pedoman, jobdesc]), _done],
    ]);
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Bagaimana kalau lupa absen?');

    expect(find.text('Sumber'), findsOneWidget);
    expect(find.text(pedoman), findsOneWidget);
    // Awalan "JOB DESCRIPTION — " dibuang dari tampilan...
    expect(find.text('STAFF DRIVER — Aditia Pradana'), findsOneWidget);
    // ...tetapi judul lengkapnya tetap tersedia.
    expect(find.byTooltip(jobdesc), findsOneWidget);
    // Bukan lagi satu baris gabungan.
    expect(find.textContaining('Sumber:'), findsNothing);

    // Urutan dari server dipertahankan: yang paling diandalkan di atas.
    expect(
      tester.getTopLeft(find.text(pedoman)).dy,
      lessThan(tester.getTopLeft(find.text('STAFF DRIVER — Aditia Pradana')).dy),
    );

    // Tombol di bawahnya tetap berfungsi.
    await tester.tap(find.byIcon(Icons.thumb_up_outlined));
    await tester.pumpAndSettle();
    expect(service.ratings, [(id: 21, value: 'up')]);
    expect(find.byIcon(Icons.copy_rounded), findsOneWidget);
  });

  testWidgets('ketuk sumber menampilkan judul lengkapnya', (tester) async {
    await tester.pumpWidget(wrap(_ScriptedService([
      [_meta, _delta('Jawaban.'), _sources, _done],
    ])));
    await ask(tester, 'Apa wewenang Staff Driver?');

    await tester.tap(find.text('STAFF DRIVER — Aditia Pradana'));
    await tester.pumpAndSettle();
    expect(find.text(jobdesc), findsOneWidget);

    await tester.tap(find.text(jobdesc));
    await tester.pumpAndSettle();
    expect(find.text('STAFF DRIVER — Aditia Pradana'), findsOneWidget);
  });

  testWidgets('tekan lama sumber menampilkan judul lengkap', (tester) async {
    await tester.pumpWidget(wrap(_ScriptedService([
      [_meta, _delta('Jawaban.'), _sources, _done],
    ])));
    await ask(tester, 'Apa wewenang Staff Driver?');

    await tester.longPress(find.text('STAFF DRIVER — Aditia Pradana'));
    await tester.pump(const Duration(milliseconds: 300));

    expect(find.text(jobdesc), findsOneWidget); // tooltip

    // Biarkan tooltip menutup sendiri — tidak ada timer yang tertinggal.
    await tester.pump(const Duration(seconds: 3));
    await tester.pumpAndSettle();
  });

  testWidgets('lebih dari tiga sumber: sisanya di balik "+N lainnya"',
      (tester) async {
    final titles = [for (var i = 1; i <= 5; i++) 'PEDOMAN PELAKSANAAN - Dokumen $i'];
    await tester.pumpWidget(wrap(_ScriptedService([
      [_meta, _delta('Jawaban.'), sourcesOf(titles), _done],
    ])));
    await ask(tester, 'Pertanyaan luas');

    for (final t in titles.take(3)) {
      expect(find.text(t), findsOneWidget);
    }
    expect(find.text(titles[3]), findsNothing);
    expect(find.text('+2 lainnya'), findsOneWidget);

    await tester.tap(find.text('+2 lainnya'));
    await tester.pumpAndSettle();
    for (final t in titles) {
      expect(find.text(t), findsOneWidget);
    }

    await tester.tap(find.text('Tampilkan lebih sedikit'));
    await tester.pumpAndSettle();
    expect(find.text(titles[4]), findsNothing);
    expect(find.text('+2 lainnya'), findsOneWidget);
  });

  testWidgets('tanpa sumber tidak ada label "Sumber" sama sekali',
      (tester) async {
    await tester.pumpWidget(wrap(_ScriptedService([
      [_meta, _delta('Ketentuannya tidak saya temukan.'), sourcesOf([]), _done],
    ])));
    await ask(tester, 'Berapa harga saham?');

    expect(find.text('Sumber'), findsNothing);
    expect(find.byType(ChatSourceList), findsNothing);
    // Baris tindakan tetap ada.
    expect(find.byIcon(Icons.copy_rounded), findsOneWidget);
  });

  testWidgets('judul panjang membungkus, tidak dipotong elipsis', (tester) async {
    const panjang = 'PEDOMAN PELAKSANAAN - Tata Kelola, Etika Usaha dan Pedoman '
        'Perilaku Pegawai PT Bumi Daya Plaza Tahun 2022 Revisi Kedua';
    await tester.pumpWidget(wrap(_ScriptedService([
      [_meta, _delta('Jawaban.'), sourcesOf([panjang]), _done],
    ])));
    await ask(tester, 'Apa kode etik pegawai?');

    final text = tester.widget<Text>(find.text(panjang));
    expect(text.maxLines, isNull);
    expect(text.overflow, isNot(TextOverflow.ellipsis));
  });

  testWidgets('jalur cadangan juga menampilkan sumber', (tester) async {
    await tester.pumpWidget(wrap(_FallbackWithSourcesService()));

    await ask(tester, 'Bagaimana kalau lupa absen?');

    expect(find.text(pedoman), findsOneWidget);
  });

  // Masa berlaku: pegawai harus tahu VERSI aturan mana yang dikutip.

  testWidgets('sumber menampilkan nomor dokumen dan tanggal berlakunya',
      (tester) async {
    const ppBaru = 'PEDOMAN PELAKSANAAN - Cuti Pegawai 2026';
    const panduanLama = 'Panduan Cuti Lama';
    await tester.pumpWidget(wrap(_ScriptedService([
      [
        _meta,
        _delta('Jawaban.'),
        const ChatChunk('sources', {
          'sources': [ppBaru, panduanLama],
          'source_details': [
            {
              'title': ppBaru,
              'nomor_dokumen': 'No. 01/PP/HCS-HCM/I/2026',
              'berlaku_sejak': '2026-01-01',
            },
            // Entri lama tanpa dokumen induk: tidak ada keterangan.
            {'title': panduanLama, 'nomor_dokumen': null, 'berlaku_sejak': null},
          ],
        }),
        _done,
      ],
    ])));
    await ask(tester, 'Berapa hak cuti tahunan?');

    expect(
      find.text('No. 01/PP/HCS-HCM/I/2026 · berlaku sejak 1 Jan 2026'),
      findsOneWidget,
    );
    // Tepat di bawah judulnya, bukan di bawah sumber lain.
    expect(
      tester.getTopLeft(find.text('No. 01/PP/HCS-HCM/I/2026 · berlaku sejak 1 Jan 2026')).dy,
      lessThan(tester.getTopLeft(find.text(panduanLama)).dy),
    );
    expect(find.textContaining('berlaku sejak'), findsOneWidget);
  });

  testWidgets('jalur cadangan juga menampilkan masa berlaku', (tester) async {
    await tester.pumpWidget(wrap(_FallbackWithSourcesService()));

    await ask(tester, 'Bagaimana kalau lupa absen?');

    expect(find.text('berlaku sejak 1 Jul 2023'), findsOneWidget);
  });

  test('keterangan berlaku dibaca dan diformat untuk Indonesia', () {
    final details = parseSourceDetails([
      {'title': 'A', 'nomor_dokumen': 'No. 1', 'berlaku_sejak': '2026-01-01'},
      {'title': 'B', 'nomor_dokumen': null, 'berlaku_sejak': '2025-12-31'},
      {'title': 'C', 'nomor_dokumen': null, 'berlaku_sejak': null},
      {'nomor_dokumen': 'tanpa judul — diabaikan'},
      'bukan objek',
    ]);

    expect(details.keys, ['A', 'B', 'C']);
    expect(details['A']!.label, 'No. 1 · berlaku sejak 1 Jan 2026');
    expect(details['B']!.label, 'berlaku sejak 31 Des 2025');
    expect(details['C']!.label, isNull);

    // Teks kalender, bukan DateTime: zona waktu perangkat tidak menggeser hari.
    expect(formatTanggalId('2026-08-17'), '17 Agu 2026');
    expect(formatTanggalId('bukan tanggal'), 'bukan tanggal');
  });

  test('judul dipersingkat hanya membuang awalan job description', () {
    expect(shortSourceTitle(jobdesc), 'STAFF DRIVER — Aditia Pradana');
    expect(shortSourceTitle('job description - Auditor'), 'Auditor');
    expect(shortSourceTitle(pedoman), pedoman);
    expect(
      shortSourceTitle('Daftar Isi — JOBDESC PT BDP 2026 - BATCH 1'),
      'Daftar Isi — JOBDESC PT BDP 2026 - BATCH 1',
    );
    // Tanpa sisa sesudah awalan: judul utuh, bukan string kosong.
    expect(shortSourceTitle('JOB DESCRIPTION — '), 'JOB DESCRIPTION —');

    expect(isJobdescSource(jobdesc), isTrue);
    expect(isJobdescSource(pedoman), isFalse);
  });

  testWidgets('chip mengirim pertanyaan utuh lalu hilang', (tester) async {
    final service = _ScriptedService([
      [_meta, _delta('Jawaban jobdesc.'), _sources, _suggestions, _done],
      [_meta, _delta('Jawaban wewenang.'), _done],
    ]);
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Apa jobdesc Staff Driver?');
    expect(find.text('Wewenang'), findsOneWidget);
    expect(find.text('Kualifikasi Umum'), findsOneWidget);

    await tester.tap(find.text('Wewenang'));
    await tester.pumpAndSettle();

    // Yang terkirim pertanyaan utuh, bukan label chip.
    expect(service.sentHistories.last.last.content, 'Apa wewenang Staff Driver?');
    expect(find.text('Apa wewenang Staff Driver?'), findsOneWidget);
    expect(find.text('Wewenang'), findsNothing);
    expect(find.text('Kualifikasi Umum'), findsNothing);
  });

  testWidgets('jawaban tanpa saran tidak menampilkan chip', (tester) async {
    await tester.pumpWidget(wrap(_ScriptedService([
      [
        _meta,
        _delta('Jawaban.'),
        const ChatChunk('suggestions', {'suggestions': []}),
        _done,
      ],
    ])));

    await ask(tester, 'Berapa hak cuti?');

    expect(find.byIcon(Icons.arrow_outward_rounded), findsNothing);
    expect(find.byIcon(Icons.refresh_rounded), findsOneWidget);
  });

  testWidgets('galat di tengah jawaban: teks sebagian tetap ada dengan catatan',
      (tester) async {
    final service = _ScriptedService([
      [
        _meta,
        _delta('Bagian pertama jawaban.'),
        const ChatChunk('error', {
          'message': 'Jawaban terputus sebelum selesai. Silakan coba lagi.',
        }),
        _done,
      ],
    ]);
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Apa wewenang Staff Driver?');

    expect(
      find.textContaining('Bagian pertama jawaban.', findRichText: true),
      findsWidgets,
    );
    expect(
      find.text('Jawaban terputus sebelum selesai. Silakan coba lagi.'),
      findsOneWidget,
    );
    expect(find.byIcon(Icons.refresh_rounded), findsOneWidget);
    expect(service.sendCalled, isFalse);
  });

  testWidgets('koneksi putus di tengah jawaban tidak menyisakan gelembung kosong',
      (tester) async {
    final service = _ScriptedService([
      [
        _meta,
        _delta('Bagian pertama jawaban.'),
        const ChatbotException(
          'Koneksi ke asisten terputus sebelum jawaban selesai.',
          'Aliran berakhir tanpa peristiwa done.',
        ),
      ],
    ]);
    await tester.pumpWidget(wrap(service));

    await ask(tester, 'Apa wewenang Staff Driver?');

    expect(
      find.textContaining('Bagian pertama jawaban.', findRichText: true),
      findsWidgets,
    );
    expect(
      find.text('Koneksi ke asisten terputus sebelum jawaban selesai.'),
      findsOneWidget,
    );
    expect(find.byIcon(Icons.refresh_rounded), findsOneWidget);
    // Teks sudah tampil: tidak mengulang lewat jalur cadangan.
    expect(service.sendCalled, isFalse);
  });

  testWidgets('salinan jawaban tidak memuat catatan galat', (tester) async {
    String? copied;
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
      SystemChannels.platform,
      (call) async {
        if (call.method == 'Clipboard.setData') {
          copied = (call.arguments as Map)['text'] as String?;
        }
        return null;
      },
    );

    await tester.pumpWidget(wrap(_ScriptedService([
      [
        _meta,
        _delta('Bagian pertama jawaban.'),
        const ChatChunk('error', {'message': 'Jawaban terputus sebelum selesai.'}),
        _done,
      ],
    ])));
    await ask(tester, 'Apa wewenang Staff Driver?');

    await tester.tap(find.byIcon(Icons.copy_rounded));
    await tester.pumpAndSettle();

    expect(copied, 'Bagian pertama jawaban.');
    expect(find.text('Jawaban disalin'), findsOneWidget);
  });

  testWidgets('indikator mengetik hanya sampai potongan pertama tiba',
      (tester) async {
    final controller = StreamController<ChatChunk>();
    await tester.pumpWidget(wrap(_ControlledService(controller.stream)));

    await tester.enterText(find.byType(TextField), 'Apa wewenang Staff Driver?');
    await tester.testTextInput.receiveAction(TextInputAction.send);
    await tester.pump();

    final typing = find.byWidgetPredicate(
      (w) => w.runtimeType.toString() == '_TypingDots',
    );
    expect(typing, findsOneWidget);

    controller.add(_meta);
    await tester.pump();
    expect(typing, findsOneWidget); // meta belum berisi teks

    controller.add(_delta('Potongan pertama'));
    await tester.pump();
    expect(typing, findsNothing);

    controller.add(_done);
    await controller.close();
    await tester.pumpAndSettle();
  });
}
