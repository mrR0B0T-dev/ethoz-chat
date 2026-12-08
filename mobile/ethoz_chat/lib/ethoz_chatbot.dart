// Ethoz Chat — layar chat untuk aplikasi mobile Ethoz (Flutter).
//
// Prasyarat pubspec.yaml:
//   dependencies:
//     http: ^1.6.0
//     flutter_markdown_plus: ^1.0.12
//
// Cara pakai: tampilkan `const EthozChatbotScreen()` sebagai satu halaman
// (mis. menu "Asisten" di Ethoz). Chat memanggil backend Laravel dan memakai
// token login pegawai yang SUDAH ADA — tidak ada login AI terpisah.

import 'dart:async';
import 'dart:convert';
// Catatan: JANGAN mengimpor dart:io di sini — aplikasi ini juga dibangun untuk
// Web, dan dart:io tidak tersedia di sana. Deteksi platform memakai
// defaultTargetPlatform dari foundation, yang aman di semua target.
import 'package:flutter/foundation.dart'
    show debugPrint, defaultTargetPlatform, kIsWeb, listEquals, TargetPlatform;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart' show Clipboard, ClipboardData;
import 'package:flutter_markdown_plus/flutter_markdown_plus.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:http/http.dart' as http;

import 'auth.dart';

// ── Konfigurasi ──────────────────────────────────────────────────
class EthozChatConfig {
  // Base URL backend Laravel.
  //
  // Bisa ditimpa saat menjalankan aplikasi, mis:
  //   flutter run --dart-define=ETHOZ_BASE_URL=http://192.168.1.10:8000
  //
  // Tanpa override, host dipilih otomatis: emulator Android tidak bisa
  // menjangkau 127.0.0.1 milik komputer host — alamatnya harus 10.0.2.2.
  static const String _override = String.fromEnvironment('ETHOZ_BASE_URL');

  // Build web yang disajikan backend yang sama (lihat Dockerfile):
  //   flutter build web --dart-define=ETHOZ_SAME_ORIGIN=true
  // Permintaan dikirim ke asal halaman itu sendiri: tanpa alamat tertanam
  // dan tanpa CORS.
  static const bool _sameOrigin = bool.fromEnvironment('ETHOZ_SAME_ORIGIN');

  static String get baseUrl {
    if (_override.isNotEmpty) return _override;
    if (kIsWeb && _sameOrigin) return Uri.base.origin;
    if (!kIsWeb && defaultTargetPlatform == TargetPlatform.android) {
      return 'http://10.0.2.2:8000';
    }
    return 'http://127.0.0.1:8000';
  }

  static String get api => '$baseUrl/api';
  static String get endpoint => '$api/chatbot/send';
  static String get streamEndpoint => '$api/chatbot/stream';

  // Token Sanctum milik pegawai yang sedang login (lihat auth.dart).
  //
  // Untuk pengembangan lokal, token bisa diberikan langsung tanpa login:
  //   flutter run -d chrome --dart-define=ETHOZ_TOKEN=3|xxxxx
  // Jangan dipakai untuk build yang dibagikan: nilai --dart-define ikut
  // tertanam di dalam berkas aplikasi dan bisa dibaca siapa saja.
  static const String _tokenFromEnv = String.fromEnvironment('ETHOZ_TOKEN');

  static Future<String?> authToken() async {
    if (_tokenFromEnv.isNotEmpty) return _tokenFromEnv;
    return AuthSession.instance.token;
  }
}

/// Kegagalan saat memanggil backend, lengkap dengan pesan yang layak
/// ditampilkan ke pengguna.
class ChatbotException implements Exception {
  final String userMessage;
  final String detail;
  const ChatbotException(this.userMessage, this.detail);

  @override
  String toString() => 'ChatbotException($detail)';
}

// ── Model ────────────────────────────────────────────────────────

/// Saran pertanyaan lanjutan dari server: [label] untuk chip, [question]
/// untuk dikirim apa adanya saat chip diketuk — selalu pertanyaan utuh.
class ChatSuggestion {
  final String label;
  final String question;
  const ChatSuggestion(this.label, this.question);

  /// Null bila bentuknya tidak dikenali; chip seperti itu dilewati saja.
  static ChatSuggestion? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final label = raw['label'];
    final question = raw['question'];
    if (label is! String || question is! String) return null;
    if (label.trim().isEmpty || question.trim().isEmpty) return null;
    return ChatSuggestion(label.trim(), question.trim());
  }
}

class ChatMessage {
  final String role; // 'user' | 'assistant'
  final String content;

  /// Id pesan di server — dipakai untuk mengirim penilaian. Null untuk sapaan
  /// pembuka dan pesan yang belum tersimpan.
  final int? id;

  /// Judul dokumen yang benar-benar dikutip jawaban, urut dari yang paling
  /// diandalkan — ditampilkan satu per baris oleh [ChatSourceList].
  final List<String> sources;

  /// Nomor dokumen dan tanggal berlaku tiap sumber, menurut judulnya —
  /// ditampilkan di bawah judul sumber. Kosong untuk entri tanpa dokumen induk.
  final Map<String, SourceDetail> sourceDetails;

  /// Chip pertanyaan lanjutan; dikosongkan begitu pegawai mengirim pesan.
  final List<ChatSuggestion> suggestions;

  /// Catatan galat di bawah jawaban yang terputus. Bukan bagian jawaban:
  /// tidak ikut disalin, dan tidak ikut dikirim ulang sebagai riwayat.
  final String? error;

  const ChatMessage(
    this.role,
    this.content, {
    this.id,
    this.sources = const [],
    this.sourceDetails = const {},
    this.suggestions = const [],
    this.error,
  });

  bool get isBot => role == 'assistant';

  ChatMessage copyWith({
    String? content,
    int? id,
    List<String>? sources,
    Map<String, SourceDetail>? sourceDetails,
    List<ChatSuggestion>? suggestions,
    String? error,
  }) => ChatMessage(
    role,
    content ?? this.content,
    id: id ?? this.id,
    sources: sources ?? this.sources,
    sourceDetails: sourceDetails ?? this.sourceDetails,
    suggestions: suggestions ?? this.suggestions,
    error: error ?? this.error,
  );

  Map<String, String> toJson() => {'role': role, 'content': content};
}

/// Daftar judul sumber dari server — dipakai jalur aliran maupun JSON, supaya
/// keduanya membersihkan isinya dengan cara yang sama.
List<String> parseSources(Object? raw) => [
  for (final s in (raw is List ? raw : const []))
    if (s is String && s.trim().isNotEmpty) s.trim(),
];

/// Keterangan berlaku dokumen induk sebuah sumber.
class SourceDetail {
  final String? nomorDokumen;

  /// Tanggal mulai berlaku, "YYYY-MM-DD". Sengaja tetap teks: ini tanggal
  /// kalender, bukan titik waktu — zona waktu perangkat tidak boleh
  /// menggesernya sehari.
  final String? berlakuSejak;

  const SourceDetail({this.nomorDokumen, this.berlakuSejak});

  /// "No. 01/PP/HCS-HCM/I/2026 · berlaku sejak 1 Jan 2026", atau null bila
  /// tidak ada keterangan apa pun (entri lama tanpa dokumen induk).
  String? get label {
    final nomor = nomorDokumen?.trim();
    final sejak = berlakuSejak;
    final parts = [
      if (nomor != null && nomor.isNotEmpty) nomor,
      if (sejak != null) 'berlaku sejak ${formatTanggalId(sejak)}',
    ];
    return parts.isEmpty ? null : parts.join(' · ');
  }
}

/// Keterangan berlaku per judul sumber (`source_details` dari server).
Map<String, SourceDetail> parseSourceDetails(Object? raw) => {
  for (final d in (raw is List ? raw : const []))
    if (d is Map &&
        d['title'] is String &&
        (d['title'] as String).trim().isNotEmpty)
      (d['title'] as String).trim(): SourceDetail(
        nomorDokumen: d['nomor_dokumen'] is String
            ? d['nomor_dokumen'] as String
            : null,
        berlakuSejak: d['berlaku_sejak'] is String
            ? d['berlaku_sejak'] as String
            : null,
      ),
};

const _bulan = [
  'Jan',
  'Feb',
  'Mar',
  'Apr',
  'Mei',
  'Jun',
  'Jul',
  'Agu',
  'Sep',
  'Okt',
  'Nov',
  'Des',
];

/// "2026-01-01" → "1 Jan 2026". Teks yang bukan tanggal dikembalikan apa
/// adanya, bukan dibuang.
String formatTanggalId(String iso) {
  final m = RegExp(r'^(\d{4})-(\d{2})-(\d{2})').firstMatch(iso.trim());
  if (m == null) return iso;

  final month = int.parse(m.group(2)!);
  if (month < 1 || month > 12) return iso;

  return '${int.parse(m.group(3)!)} ${_bulan[month - 1]} ${m.group(1)}';
}

/// Jawaban utuh (jalur tanpa aliran).
class ChatReply {
  final String text;
  final int? conversationId;
  final int? messageId;

  /// Sumber yang dikutip — sama dengan peristiwa `sources` pada aliran.
  final List<String> sources;

  /// Keterangan berlaku tiap sumber, menurut judulnya.
  final Map<String, SourceDetail> sourceDetails;

  const ChatReply(
    this.text, {
    this.conversationId,
    this.messageId,
    this.sources = const [],
    this.sourceDetails = const {},
  });
}

/// Satu peristiwa dari aliran SSE:
/// meta | delta | sources | suggestions | error | done.
class ChatChunk {
  final String type;
  final Map<String, dynamic> data;
  const ChatChunk(this.type, this.data);

  String get text => (data['text'] as String?) ?? '';

  List<String> get sources => parseSources(data['sources']);

  Map<String, SourceDetail> get sourceDetails =>
      parseSourceDetails(data['source_details']);

  List<ChatSuggestion> get suggestions => [
    for (final raw in (data['suggestions'] as List? ?? const []))
      ?ChatSuggestion.fromJson(raw),
  ];

  /// Pesan galat untuk pegawai. `reply` dibaca juga: server lama hanya
  /// mengirim kunci itu.
  String get errorMessage =>
      (data['message'] as String?) ?? (data['reply'] as String?) ?? '';
}

/// Ringkasan percakapan untuk daftar riwayat.
class ConversationSummary {
  final int id;
  final String title;
  final int messageCount;
  const ConversationSummary(this.id, this.title, this.messageCount);
}

// ── Service: panggil backend Laravel ─────────────────────────────
class ChatbotService {
  /// Pembuat klien HTTP — bisa diganti klien tiruan saat pengujian. Di Web,
  /// http.Client memakai Fetch API sehingga respons juga mengalir per potong.
  final http.Client Function() _newClient;

  ChatbotService({http.Client Function()? clientFactory})
    : _newClient = clientFactory ?? http.Client.new;

  /// Batas diam aliran: tanpa satu byte pun selama ini, koneksi dianggap
  /// putus. Lebih longgar daripada batas tunggu server ke model (120 detik),
  /// karena model bisa berpikir lama sebelum menulis kata pertama.
  static const streamIdleTimeout = Duration(seconds: 150);

  Future<Map<String, String>> _headers({
    String accept = 'application/json',
  }) async {
    final token = await EthozChatConfig.authToken();
    return {
      'Content-Type': 'application/json',
      'Accept': accept,
      if (token != null) 'Authorization': 'Bearer $token',
    };
  }

  /// Jawaban yang mengalir. Generator ditutup otomatis saat langganan
  /// dibatalkan (tombol "Hentikan"), sehingga koneksi ikut ditutup.
  ///
  /// Aliran yang berakhir tanpa peristiwa `done` berarti koneksinya putus di
  /// tengah jalan, dan dilaporkan sebagai galat — bukan jawaban yang selesai.
  Stream<ChatChunk> stream(
    List<ChatMessage> messages, {
    int? conversationId,
  }) async* {
    final client = _newClient();

    try {
      final request =
          http.Request('POST', Uri.parse(EthozChatConfig.streamEndpoint))
            ..headers.addAll(await _headers(accept: 'text/event-stream'))
            ..body = jsonEncode({
              'messages': messages.map((m) => m.toJson()).toList(),
              'conversation_id': ?conversationId,
            });

      final http.StreamedResponse res;
      try {
        res = await client.send(request).timeout(const Duration(seconds: 30));
      } catch (e) {
        throw ChatbotException(
          'Tidak dapat terhubung ke server Ethoz. Pastikan backend berjalan.',
          'Gagal membuka aliran ${EthozChatConfig.streamEndpoint}: $e',
        );
      }

      if (res.statusCode == 401) {
        AuthSession.instance.expire();
        throw const ChatbotException(
          'Sesi Anda telah berakhir. Silakan masuk kembali.',
          'HTTP 401 — token Sanctum tidak valid atau belum diisi.',
        );
      }
      if (res.statusCode == 429) {
        throw const ChatbotException(
          'Terlalu banyak pertanyaan. Coba lagi sebentar.',
          'HTTP 429 — kena throttle.',
        );
      }
      if (res.statusCode != 200) {
        throw ChatbotException(
          'Asisten sedang bermasalah. Coba lagi sebentar.',
          'HTTP ${res.statusCode} saat membuka aliran.',
        );
      }

      // Byte didekode per potong (utf8.decoder aman untuk karakter yang
      // terbelah antar paket), dipecah per baris, lalu dirakit menjadi
      // peristiwa SSE: "event:" dan "data:" berlaku sampai baris kosong.
      // Baris komentar (": keepalive" dari server) diabaikan.
      var event = 'message';
      final data = StringBuffer();
      var sawDone = false;

      final lines = res.stream
          .timeout(streamIdleTimeout)
          .transform(utf8.decoder)
          .transform(const LineSplitter());

      try {
        await for (final line in lines) {
          if (line.isEmpty) {
            if (data.isNotEmpty) {
              final chunk = _decode(event, data.toString());
              if (chunk != null) {
                if (chunk.type == 'done') sawDone = true;
                yield chunk;
              }
            }
            event = 'message';
            data.clear();
          } else if (line.startsWith(':')) {
            continue;
          } else if (line.startsWith('event:')) {
            event = line.substring(6).trim();
          } else if (line.startsWith('data:')) {
            if (data.isNotEmpty) data.write('\n');
            data.write(line.substring(5).trimLeft());
          }
        }
      } on TimeoutException catch (e) {
        throw ChatbotException(
          'Koneksi ke asisten terputus sebelum jawaban selesai.',
          'Aliran diam lebih dari ${streamIdleTimeout.inSeconds} detik: $e',
        );
      }

      if (!sawDone) {
        throw const ChatbotException(
          'Koneksi ke asisten terputus sebelum jawaban selesai.',
          'Aliran berakhir tanpa peristiwa done.',
        );
      }
    } finally {
      client.close();
    }
  }

  ChatChunk? _decode(String event, String raw) {
    try {
      return ChatChunk(event, jsonDecode(raw) as Map<String, dynamic>);
    } catch (e) {
      debugPrint('[EthozChat] potongan SSE tidak terbaca: $e');
      return null;
    }
  }

  /// Jalur cadangan tanpa aliran — dipakai bila SSE gagal dibuka (mis.
  /// diblokir proxy perusahaan) sebelum satu pun teks diterima.
  Future<ChatReply> send(
    List<ChatMessage> messages, {
    int? conversationId,
  }) async {
    final client = _newClient();
    final http.Response res;

    try {
      res = await client
          .post(
            Uri.parse(EthozChatConfig.endpoint),
            headers: await _headers(),
            body: jsonEncode({
              'messages': messages.map((m) => m.toJson()).toList(),
              'conversation_id': ?conversationId,
            }),
          )
          .timeout(const Duration(seconds: 60));
    } catch (e) {
      throw ChatbotException(
        'Tidak dapat terhubung ke server Ethoz. Pastikan backend berjalan.',
        'Gagal memanggil ${EthozChatConfig.endpoint}: $e',
      );
    } finally {
      client.close();
    }

    if (res.statusCode == 401) {
      AuthSession.instance.expire();
      throw const ChatbotException(
        'Sesi Anda telah berakhir. Silakan masuk kembali.',
        'HTTP 401 — token Sanctum tidak valid atau belum diisi.',
      );
    }
    if (res.statusCode != 200) {
      throw ChatbotException(
        'Asisten sedang bermasalah. Coba lagi sebentar.',
        'HTTP ${res.statusCode}.',
      );
    }

    final data = jsonDecode(utf8.decode(res.bodyBytes)) as Map<String, dynamic>;
    final reply = (data['reply'] as String?)?.trim();

    return ChatReply(
      (reply != null && reply.isNotEmpty)
          ? reply
          : 'Maaf, saya belum bisa memproses itu.',
      conversationId: data['conversation_id'] as int?,
      messageId: data['message_id'] as int?,
      sources: parseSources(data['sources']),
      sourceDetails: parseSourceDetails(data['source_details']),
    );
  }

  /// Kirim penilaian pegawai atas satu jawaban. Kegagalan sengaja didiamkan:
  /// penilaian bersifat pelengkap dan tidak boleh mengganggu alur chat.
  Future<bool> rate(int messageId, String value) async {
    try {
      final res = await http
          .post(
            Uri.parse(
              '${EthozChatConfig.api}/chatbot/messages/$messageId/feedback',
            ),
            headers: await _headers(),
            body: jsonEncode({'feedback': value}),
          )
          .timeout(const Duration(seconds: 15));

      return res.statusCode == 200;
    } catch (e) {
      debugPrint('[EthozChat] gagal mengirim penilaian: $e');
      return false;
    }
  }

  /// Daftar percakapan milik pegawai sendiri.
  Future<List<ConversationSummary>> conversations() async {
    try {
      final res = await http
          .get(
            Uri.parse('${EthozChatConfig.api}/chatbot/conversations'),
            headers: await _headers(),
          )
          .timeout(const Duration(seconds: 20));

      if (res.statusCode != 200) return const [];

      return (jsonDecode(utf8.decode(res.bodyBytes)) as List)
          .map(
            (r) => ConversationSummary(
              r['id'] as int,
              (r['title'] as String?) ?? 'Percakapan',
              (r['message_count'] as int?) ?? 0,
            ),
          )
          .toList();
    } catch (e) {
      debugPrint('[EthozChat] gagal memuat riwayat: $e');
      return const [];
    }
  }

  /// Isi satu percakapan lama.
  Future<List<ChatMessage>> conversation(int id) async {
    try {
      final res = await http
          .get(
            Uri.parse('${EthozChatConfig.api}/chatbot/conversations/$id'),
            headers: await _headers(),
          )
          .timeout(const Duration(seconds: 20));

      if (res.statusCode != 200) return const [];

      final data =
          jsonDecode(utf8.decode(res.bodyBytes)) as Map<String, dynamic>;

      return (data['messages'] as List)
          .map(
            (m) => ChatMessage(
              m['role'] as String,
              m['content'] as String,
              id: m['id'] as int?,
            ),
          )
          .toList();
    } catch (e) {
      debugPrint('[EthozChat] gagal membuka percakapan: $e');
      return const [];
    }
  }
}

// ── Warna Ethoz ──────────────────────────────────────────────────
/// Komposisi 60/30/10 — 60% putih & netral, 30% biru, 10% emas.
///
/// Emas hanya dipakai sebagai ISIAN dengan teks/ikon gelap di atasnya
/// (tombol kirim, penanda aktif). Emas di atas putih tidak pernah dipakai
/// untuk teks: kontrasnya hanya sekitar 1.7:1.
class Ez {
  // 60% — dasar
  static const bg = Color(0xFFFFFFFF);
  static const soft = Color(0xFFF7F9FC);
  static const line = Color(0xFFE4EAF2);
  static const ink = Color(0xFF0B1E33);
  static const muted = Color(0xFF6B7C90);

  // 30% — biru struktural
  static const navy = Color(0xFF0A2A55);
  static const blue = Color(0xFF1257A8);
  static const azure = Color(0xFF1B6FD8);
  static const accent = Color(0xFF2E8AE8);
  static const sky = Color(0xFF5FAFF0);

  // 10% — emas
  static const gold = Color(0xFFF2C230);
  static const goldLight = Color(0xFFF6D256);
  static const goldDeep = Color(0xFFE9B41C);
  static const goldInk = Color(0xFF3E2E00);

  // Turunan — isian kolom & bayangan.
  //
  // Ditulis sebagai const di sini, bukan navy.withValues(...) di tempat
  // pemakaian: seluruh pemakainya berada di dalam konteks `const`, dan
  // withValues() tidak bisa dihitung saat kompilasi. Yang penting nilainya
  // tidak lagi tercecer sebagai angka lepas di tengah widget.
  static const field = Color(0xFFFBFCFE); // sama dengan --field di app.css
  static const shadowNavy = Color(0x330A2A55); // navy 20% — bayangan header
  static const shadowNavySoft = Color(0x0F0A2A55); // navy 6% — bayangan gelembung
  static const shadowGold = Color(0x59E9B41C); // goldDeep 35% — tombol kirim

  // Galat — hanya untuk catatan jawaban yang terputus. Kontras ±6.5:1 di
  // atas putih, aman untuk teks kecil.
  static const danger = Color(0xFFB42318);
}

// ── Radius Ethoz ─────────────────────────────────────────────────
/// Skala sudut membulat, dinamai menurut PERANNYA.
///
/// Sebelumnya nilainya tersebar sebagai angka lepas di dalam widget — 11
/// nilai berbeda di 27 tempat. Penyakitnya sama dengan warna lepas dulu:
/// tidak ada yang tahu 15 di satu tempat dan 14 di tempat lain disengaja
/// atau tidak, dan menyelaraskannya dengan kanvas desain berarti memburu
/// satu per satu.
///
/// Angkanya SENGAJA tidak diubah di sini — ini penamaan, bukan penyetelan.
/// Begitu spesifikasi radius dari kanvas tersedia, cukup ubah di kelas ini.
class EzRadius {
  static const sheet = 22.0; // kepala layar & lembar bawah
  static const bubble = 17.0; // gelembung percakapan
  static const bubbleTail = 5.0; // sudut ekor gelembung
  static const field = 15.0; // kolom isian & tombol kirim
  static const card = 14.0; // kartu
  static const listItem = 13.0; // baris daftar riwayat
  static const iconButton = 11.0; // tombol ikon di kepala layar
  static const codeBlock = 10.0; // blok kode markdown
  static const quote = 8.0; // kutipan markdown
  static const tick = 2.0; // penanda tipis
  static const pill = 999.0; // bulat penuh
}

// ── Logo Ethoz ───────────────────────────────────────────────────
/// Lencana logo Ethoz.
///
/// Berkas SVG-nya sudah memuat latar dan sudut membulat sendiri, jadi di sini
/// tidak ada gradien tambahan — cukup dipotong mengikuti radius dan diberi
/// bayangan agar tetap menyatu dengan header biru.
class EthozLogo extends StatelessWidget {
  final double size;
  final double radius;
  final double glow;

  const EthozLogo({
    super.key,
    required this.size,
    required this.radius,
    this.glow = 14,
  });

  @override
  Widget build(BuildContext context) {
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(radius),
        boxShadow: [
          BoxShadow(
            color: Ez.navy.withValues(alpha: .28),
            blurRadius: glow,
            offset: Offset(0, glow / 3.5),
          ),
        ],
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(radius),
        child: SvgPicture.asset(
          'assets/logo.svg',
          width: size,
          height: size,
          fit: BoxFit.cover,
        ),
      ),
    );
  }
}

// ── Layar chat ───────────────────────────────────────────────────
class EthozChatbotScreen extends StatefulWidget {
  /// Biarkan null untuk memakai ChatbotService asli (memanggil backend).
  /// Untuk uji tampilan tanpa backend, berikan service tiruan.
  final ChatbotService? service;
  const EthozChatbotScreen({super.key, this.service});

  @override
  State<EthozChatbotScreen> createState() => _EthozChatbotScreenState();
}

class _EthozChatbotScreenState extends State<EthozChatbotScreen> {
  late final ChatbotService _service = widget.service ?? ChatbotService();
  final _controller = TextEditingController();
  final _scroll = ScrollController();
  final _inputFocus = FocusNode();

  /// Percakapan berjalan di server; dikirim ulang tiap giliran agar riwayat
  /// dan pemantauan tidak terpecah per pertanyaan.
  int? _conversationId;

  /// Penilaian yang sudah diberikan, per id pesan.
  final Map<int, String> _ratings = {};

  final List<ChatMessage> _messages = [];

  /// Langganan aliran yang sedang berjalan — dibatalkan oleh tombol Hentikan.
  StreamSubscription<ChatChunk>? _sub;
  bool _busy = false;
  bool _receiving = false; // sudah ada teks masuk?

  static const _chips = [
    'Berapa hak cuti tahunan?',
    'Cara ajukan izin sakit?',
    'Bagaimana kalau lupa absen?',
    'Jobdesc posisi jabatan saya',
  ];

  @override
  void dispose() {
    _sub?.cancel();
    _controller.dispose();
    _scroll.dispose();
    _inputFocus.dispose();
    super.dispose();
  }

  bool get _isEmpty => _messages.isEmpty;

  // ── Kirim & alirkan ────────────────────────────────────────────
  /// Kirim pertanyaan — dari kolom ketik, saran di layar pembuka, atau chip
  /// pertanyaan lanjutan. Chip yang masih tampil dibersihkan: chip hanya
  /// berlaku untuk jawaban terakhir.
  Future<void> _send([String? preset]) async {
    final text = (preset ?? _controller.text).trim();
    if (text.isEmpty || _busy) return;

    setState(() {
      _clearSuggestions();
      _messages.add(ChatMessage('user', text));
      _controller.clear();
      _busy = true;
      _receiving = false;
    });
    _scrollToEnd();

    await _run(_history());
  }

  void _clearSuggestions() {
    for (var i = 0; i < _messages.length; i++) {
      if (_messages[i].suggestions.isNotEmpty) {
        _messages[i] = _messages[i].copyWith(suggestions: const []);
      }
    }
  }

  /// Ulangi jawaban terakhir: buang jawaban lama lalu alirkan ulang.
  Future<void> _retry() async {
    if (_busy || _messages.isEmpty) return;

    setState(() {
      if (_messages.last.isBot) _messages.removeLast();
      _busy = true;
      _receiving = false;
    });

    await _run(_history());
  }

  /// Riwayat mulai dari giliran user pertama (syarat API).
  List<ChatMessage> _history() {
    final out = <ChatMessage>[];
    var started = false;
    for (final m in _messages) {
      if (!started && !(m.role == 'user')) continue;
      started = true;
      out.add(m);
    }
    return out;
  }

  Future<void> _run(List<ChatMessage> history) async {
    final completer = Completer<void>();
    var index = -1; // posisi gelembung jawaban di dalam _messages

    void appendText(String piece) {
      if (piece.isEmpty) return;
      setState(() {
        if (index < 0) {
          _messages.add(ChatMessage('assistant', piece));
          index = _messages.length - 1;
          _receiving = true;
        } else {
          _messages[index] = _messages[index].copyWith(
            content: _messages[index].content + piece,
          );
        }
      });
      _scrollToEnd();
    }

    /// Perbarui gelembung jawaban yang sedang dibangun, bila sudah ada.
    void updateAnswer(ChatMessage Function(ChatMessage m) change) {
      if (index < 0) return;
      setState(() => _messages[index] = change(_messages[index]));
    }

    _sub = _service
        .stream(history, conversationId: _conversationId)
        .listen(
          (chunk) {
            switch (chunk.type) {
              case 'meta':
                _conversationId =
                    (chunk.data['conversation_id'] as int?) ?? _conversationId;
                final id = chunk.data['message_id'] as int?;
                if (id != null && index >= 0) {
                  updateAnswer((m) => m.copyWith(id: id));
                } else if (id != null) {
                  // Simpan untuk dipasang saat gelembung dibuat.
                  _pendingMessageId = id;
                }
              case 'delta':
                appendText(chunk.text);
                if (_pendingMessageId != null &&
                    index >= 0 &&
                    _messages[index].id == null) {
                  updateAnswer((m) => m.copyWith(id: _pendingMessageId));
                  _pendingMessageId = null;
                }
              case 'sources':
                updateAnswer(
                  (m) => m.copyWith(
                    sources: chunk.sources,
                    sourceDetails: chunk.sourceDetails,
                  ),
                );
              case 'suggestions':
                updateAnswer((m) => m.copyWith(suggestions: chunk.suggestions));
              case 'error':
                final message = chunk.errorMessage.isNotEmpty
                    ? chunk.errorMessage
                    : 'Jawaban terputus sebelum selesai.';
                if (index < 0) {
                  // Belum ada teks: pesan server itulah jawabannya.
                  appendText(message);
                } else {
                  // Teks sebagian sudah tampil: biarkan, beri catatan.
                  updateAnswer((m) => m.copyWith(error: message));
                }
              case 'done':
                final id = chunk.data['message_id'] as int?;
                if (id != null && index >= 0 && _messages[index].id == null) {
                  updateAnswer((m) => m.copyWith(id: id));
                }
            }
          },
          onError: (Object e) async {
            debugPrint('[EthozChat] aliran gagal: $e');
            if (index < 0) {
              // Belum ada teks sama sekali → coba jalur biasa (SSE bisa
              // diblokir proxy, atau endpoint aliran tidak terjangkau).
              await _fallback(history, e);
            } else if (mounted) {
              // Koneksi putus di tengah jawaban: teks yang sudah tampil
              // tetap ada, ditambah catatan dan tombol ulangi.
              updateAnswer(
                (m) => m.copyWith(
                  error: e is ChatbotException
                      ? e.userMessage
                      : 'Koneksi terputus sebelum jawaban selesai.',
                ),
              );
            }
            if (!completer.isCompleted) completer.complete();
          },
          onDone: () {
            if (!completer.isCompleted) completer.complete();
          },
          cancelOnError: true,
        );

    await completer.future;

    if (!mounted) return;
    setState(() {
      _busy = false;
      _receiving = false;
      _sub = null;
    });
    _scrollToEnd();
  }

  int? _pendingMessageId;

  Future<void> _fallback(List<ChatMessage> history, Object streamError) async {
    try {
      final reply = await _service.send(
        history,
        conversationId: _conversationId,
      );
      if (!mounted) return;
      setState(() {
        _conversationId = reply.conversationId ?? _conversationId;
        _messages.add(
          ChatMessage(
            'assistant',
            reply.text,
            id: reply.messageId,
            // Jalur cadangan dulu tidak menampilkan sumber sama sekali —
            // padahal pegawai di balik proxy yang memblokir aliran sama
            // butuhnya memeriksa jawaban.
            sources: reply.sources,
            sourceDetails: reply.sourceDetails,
          ),
        );
      });
    } catch (e) {
      if (!mounted) return;
      final message = e is ChatbotException
          ? e.userMessage
          : (streamError is ChatbotException
                ? streamError.userMessage
                : 'Maaf, koneksi ke asisten sedang bermasalah. Coba lagi sebentar.');
      setState(() => _messages.add(ChatMessage('assistant', message)));
    }
  }

  void _stop() {
    _sub?.cancel();
    if (!mounted) return;
    setState(() {
      _busy = false;
      _receiving = false;
      _sub = null;
    });
  }

  void _newChat() {
    _sub?.cancel();
    setState(() {
      _messages.clear();
      _ratings.clear();
      _conversationId = null;
      _busy = false;
      _receiving = false;
      _sub = null;
    });
  }

  Future<void> _openHistory() async {
    final list = await _service.conversations();
    if (!mounted) return;

    await showModalBottomSheet<void>(
      context: context,
      backgroundColor: Colors.transparent,
      isScrollControlled: true,
      builder: (_) => _HistorySheet(
        items: list,
        onPick: (id) async {
          Navigator.of(context).pop();
          final messages = await _service.conversation(id);
          if (!mounted) return;
          setState(() {
            _messages
              ..clear()
              ..addAll(messages);
            _conversationId = id;
          });
          _scrollToEnd();
        },
      ),
    );
  }

  void _scrollToEnd() {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (_scroll.hasClients) {
        _scroll.animateTo(
          _scroll.position.maxScrollExtent,
          duration: const Duration(milliseconds: 220),
          curve: Curves.easeOutCubic,
        );
      }
    });
  }

  // ── Rangka ─────────────────────────────────────────────────────
  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Ez.bg,
      body: SafeArea(
        child: Column(
          children: [
            _header(),
            Expanded(child: _isEmpty ? _welcome() : _thread()),
            _inputBar(),
          ],
        ),
      ),
    );
  }

  Widget _header() {
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 10, 14),
      decoration: const BoxDecoration(
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [Ez.navy, Ez.blue, Ez.azure],
        ),
        borderRadius: BorderRadius.vertical(bottom: Radius.circular(EzRadius.sheet)),
        boxShadow: [
          BoxShadow(
            color: Ez.shadowNavy,
            blurRadius: 18,
            offset: Offset(0, 6),
          ),
        ],
      ),
      child: Row(
        children: [
          const EthozLogo(size: 40, radius: 13),
          const SizedBox(width: 11),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'Ethoz Chat',
                  style: TextStyle(
                    color: Colors.white,
                    fontSize: 17,
                    fontWeight: FontWeight.w600,
                    letterSpacing: .1,
                  ),
                ),
                const SizedBox(height: 2),
                Row(
                  children: [
                    // Penanda status emas — gema dari kartu presensi Ethoz.
                    Container(
                      width: 7,
                      height: 7,
                      decoration: BoxDecoration(
                        color: Ez.gold,
                        shape: BoxShape.circle,
                        boxShadow: [
                          BoxShadow(
                            color: Ez.gold.withValues(alpha: .8),
                            blurRadius: 7,
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 6),
                    Text(
                      _busy ? 'Sedang menjawab…' : 'Siap membantu',
                      style: TextStyle(
                        color: Colors.white.withValues(alpha: .85),
                        fontSize: 12,
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
          _headerAction(
            icon: Icons.history_rounded,
            tooltip: 'Riwayat percakapan',
            onTap: _openHistory,
          ),
          const SizedBox(width: 4),
          _headerAction(
            icon: Icons.add_rounded,
            tooltip: 'Percakapan baru',
            onTap: _isEmpty ? null : _newChat,
          ),
          // Hanya untuk sesi login sungguhan; mode peraga tidak punya sesi.
          if (AuthSession.instance.isSignedIn) ...[
            const SizedBox(width: 4),
            _headerAction(
              icon: Icons.logout_rounded,
              tooltip: 'Keluar',
              onTap: AuthSession.instance.signOut,
            ),
          ],
        ],
      ),
    );
  }

  Widget _headerAction({
    required IconData icon,
    required String tooltip,
    VoidCallback? onTap,
  }) {
    return Tooltip(
      message: tooltip,
      child: Opacity(
        opacity: onTap == null ? .4 : 1,
        child: Material(
          color: Colors.white.withValues(alpha: .16),
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(EzRadius.iconButton),
          ),
          child: InkWell(
            borderRadius: BorderRadius.circular(EzRadius.iconButton),
            onTap: onTap,
            child: SizedBox(
              width: 38,
              height: 38,
              child: Icon(icon, color: Colors.white, size: 19),
            ),
          ),
        ),
      ),
    );
  }

  /// Layar pembuka: sapaan + saran pertanyaan.
  Widget _welcome() {
    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 34, 20, 16),
      children: [
        const Center(child: EthozLogo(size: 62, radius: 20, glow: 22)),
        const SizedBox(height: 18),
        const Text(
          'Halo, saya Ethoz Chat',
          textAlign: TextAlign.center,
          style: TextStyle(
            fontSize: 20,
            fontWeight: FontWeight.w600,
            color: Ez.navy,
          ),
        ),
        const SizedBox(height: 7),
        const Text(
          'Tanyakan apa saja seputar kepegawaian dan\ninformasi perusahaan.',
          textAlign: TextAlign.center,
          style: TextStyle(fontSize: 13.5, color: Ez.muted, height: 1.5),
        ),
        const SizedBox(height: 26),
        for (final c in _chips) _suggestion(c),
      ],
    );
  }

  Widget _suggestion(String text) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 9),
      child: Material(
        color: Colors.white,
        borderRadius: BorderRadius.circular(EzRadius.card),
        child: InkWell(
          borderRadius: BorderRadius.circular(EzRadius.card),
          onTap: () => _send(text),
          child: Container(
            padding: const EdgeInsets.symmetric(horizontal: 15, vertical: 14),
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(EzRadius.card),
              border: Border.all(color: Ez.line),
            ),
            child: Row(
              children: [
                Expanded(
                  child: Text(
                    text,
                    style: const TextStyle(fontSize: 13.5, color: Ez.ink),
                  ),
                ),
                const Icon(
                  Icons.arrow_outward_rounded,
                  size: 16,
                  color: Ez.accent,
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  Widget _thread() {
    return ListView.builder(
      controller: _scroll,
      padding: const EdgeInsets.fromLTRB(16, 18, 16, 8),
      itemCount: _messages.length + (_busy && !_receiving ? 1 : 0),
      itemBuilder: (_, i) {
        if (i >= _messages.length) return _thinking();
        return _bubble(_messages[i], isLast: i == _messages.length - 1);
      },
    );
  }

  Widget _bubble(ChatMessage m, {required bool isLast}) {
    final bot = m.isBot;
    final streaming = bot && isLast && _busy && _receiving;
    final finished = bot && !streaming;
    final chips = finished && isLast && !_busy && m.suggestions.isNotEmpty;

    return Align(
      alignment: bot ? Alignment.centerLeft : Alignment.centerRight,
      child: ConstrainedBox(
        constraints: BoxConstraints(
          maxWidth: MediaQuery.of(context).size.width * (bot ? 0.92 : 0.80),
        ),
        child: Column(
          crossAxisAlignment: bot
              ? CrossAxisAlignment.start
              : CrossAxisAlignment.end,
          children: [
            Container(
              margin: EdgeInsets.only(bottom: bot ? 4 : 14),
              padding: const EdgeInsets.symmetric(horizontal: 15, vertical: 11),
              decoration: BoxDecoration(
                gradient: bot
                    ? null
                    : const LinearGradient(colors: [Ez.accent, Ez.blue]),
                color: bot ? Colors.white : null,
                border: bot ? Border.all(color: Ez.line) : null,
                borderRadius: BorderRadius.only(
                  topLeft: const Radius.circular(EzRadius.bubble),
                  topRight: const Radius.circular(EzRadius.bubble),
                  bottomLeft: Radius.circular(bot ? EzRadius.bubbleTail : EzRadius.bubble),
                  bottomRight: Radius.circular(bot ? EzRadius.bubble : EzRadius.bubbleTail),
                ),
                boxShadow: bot
                    ? const [
                        BoxShadow(
                          color: Ez.shadowNavySoft,
                          blurRadius: 10,
                          offset: Offset(0, 3),
                        ),
                      ]
                    : null,
              ),
              child: bot
                  ? _botText(m.content, streaming: streaming)
                  : Text(
                      m.content,
                      style: const TextStyle(
                        color: Colors.white,
                        fontSize: 14.5,
                        height: 1.45,
                      ),
                    ),
            ),
            if (finished && m.error != null) _errorNote(m.error!),
            if (finished && m.sources.isNotEmpty)
              ChatSourceList(sources: m.sources, details: m.sourceDetails),
            if (finished) _actions(m, isLast: isLast, beforeChips: chips),
            if (chips) _followUps(m.suggestions),
          ],
        ),
      ),
    );
  }

  /// Catatan di bawah jawaban yang terputus — teks yang sudah tampil tetap
  /// ada, tombol "Coba jawab ulang" tetap tersedia di baris tindakan.
  Widget _errorNote(String message) {
    return Padding(
      padding: const EdgeInsets.only(left: 4, top: 2, bottom: 2),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(Icons.error_outline_rounded, size: 14, color: Ez.danger),
          const SizedBox(width: 5),
          Flexible(
            child: Text(
              message,
              style: const TextStyle(fontSize: 12, color: Ez.danger),
            ),
          ),
        ],
      ),
    );
  }

  /// Chip pertanyaan lanjutan. Label singkat ditampilkan; pertanyaan
  /// utuhnya (terlihat saat ditekan lama) yang dikirim.
  Widget _followUps(List<ChatSuggestion> suggestions) {
    return Padding(
      padding: const EdgeInsets.only(left: 2, bottom: 14),
      child: Wrap(
        spacing: 7,
        runSpacing: 7,
        children: [
          for (final s in suggestions)
            Tooltip(
              message: s.question,
              child: Material(
                color: Colors.white,
                shape: const StadiumBorder(side: BorderSide(color: Ez.line)),
                child: InkWell(
                  customBorder: const StadiumBorder(),
                  onTap: () => _send(s.question),
                  child: Padding(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 12,
                      vertical: 7,
                    ),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Flexible(
                          child: Text(
                            s.label,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(
                              fontSize: 12.5,
                              fontWeight: FontWeight.w600,
                              color: Ez.blue,
                            ),
                          ),
                        ),
                        const SizedBox(width: 4),
                        const Icon(
                          Icons.arrow_outward_rounded,
                          size: 13,
                          color: Ez.accent,
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }

  /// Jawaban dirender sebagai markdown ringan; kursor berkedip saat mengalir.
  Widget _botText(String content, {required bool streaming}) {
    final body = MarkdownBody(
      data: content.isEmpty ? '…' : content,
      selectable: true,
      styleSheet: MarkdownStyleSheet(
        p: const TextStyle(color: Ez.ink, fontSize: 14.5, height: 1.5),
        strong: const TextStyle(fontWeight: FontWeight.w700, color: Ez.navy),
        listBullet: const TextStyle(color: Ez.ink, fontSize: 14.5, height: 1.5),
        code: const TextStyle(
          fontSize: 13,
          backgroundColor: Ez.soft,
          fontFamily: 'monospace',
          color: Ez.blue,
        ),
        codeblockDecoration: BoxDecoration(
          color: Ez.soft,
          borderRadius: BorderRadius.circular(EzRadius.codeBlock),
          border: Border.all(color: Ez.line),
        ),
        blockquoteDecoration: BoxDecoration(
          color: Ez.soft,
          borderRadius: BorderRadius.circular(EzRadius.quote),
        ),
        h1: const TextStyle(
          fontSize: 17,
          fontWeight: FontWeight.w700,
          color: Ez.navy,
        ),
        h2: const TextStyle(
          fontSize: 16,
          fontWeight: FontWeight.w700,
          color: Ez.navy,
        ),
        h3: const TextStyle(
          fontSize: 15,
          fontWeight: FontWeight.w600,
          color: Ez.navy,
        ),
        blockSpacing: 9,
      ),
    );

    if (!streaming) return body;

    return Row(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.end,
      children: [
        Flexible(child: body),
        const SizedBox(width: 3),
        const _Caret(),
      ],
    );
  }

  /// Tindakan pada jawaban: salin, ulangi, dan penilaian.
  Widget _actions(
    ChatMessage m, {
    required bool isLast,
    bool beforeChips = false,
  }) {
    final rated = m.id == null ? null : _ratings[m.id];

    return Padding(
      padding: EdgeInsets.only(left: 2, bottom: beforeChips ? 4 : 14),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          _iconAction(
            icon: Icons.copy_rounded,
            tooltip: 'Salin jawaban',
            onTap: () async {
              await Clipboard.setData(ClipboardData(text: m.content));
              if (!mounted) return;
              ScaffoldMessenger.of(context).showSnackBar(
                const SnackBar(
                  content: Text('Jawaban disalin'),
                  duration: Duration(seconds: 2),
                  behavior: SnackBarBehavior.floating,
                ),
              );
            },
          ),
          if (isLast)
            _iconAction(
              icon: Icons.refresh_rounded,
              tooltip: 'Coba jawab ulang',
              onTap: _busy ? null : _retry,
            ),
          if (m.id != null) ...[
            const SizedBox(width: 2),
            if (rated == null) ...[
              _iconAction(
                icon: Icons.thumb_up_outlined,
                tooltip: 'Jawaban ini membantu',
                onTap: () => _rate(m.id!, 'up'),
              ),
              _iconAction(
                icon: Icons.thumb_down_outlined,
                tooltip: 'Jawaban ini kurang membantu',
                onTap: () => _rate(m.id!, 'down'),
              ),
            ] else
              Padding(
                padding: const EdgeInsets.only(left: 6),
                child: Text(
                  rated == 'up'
                      ? 'Terima kasih atas masukannya'
                      : 'Masukan terkirim',
                  style: const TextStyle(fontSize: 11.5, color: Ez.muted),
                ),
              ),
          ],
        ],
      ),
    );
  }

  Future<void> _rate(int messageId, String value) async {
    setState(() => _ratings[messageId] = value);
    await _service.rate(messageId, value);
  }

  Widget _iconAction({
    required IconData icon,
    required String tooltip,
    VoidCallback? onTap,
  }) {
    return Tooltip(
      message: tooltip,
      child: InkWell(
        borderRadius: BorderRadius.circular(EzRadius.pill),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(6),
          child: Icon(
            icon,
            size: 15,
            color: onTap == null ? Ez.line : Ez.muted,
          ),
        ),
      ),
    );
  }

  Widget _thinking() {
    return Align(
      alignment: Alignment.centerLeft,
      child: Container(
        margin: const EdgeInsets.only(bottom: 14),
        padding: const EdgeInsets.symmetric(horizontal: 17, vertical: 15),
        decoration: BoxDecoration(
          color: Colors.white,
          border: Border.all(color: Ez.line),
          borderRadius: const BorderRadius.only(
            topLeft: Radius.circular(EzRadius.bubble),
            topRight: Radius.circular(EzRadius.bubble),
            bottomLeft: Radius.circular(EzRadius.bubbleTail),
            bottomRight: Radius.circular(EzRadius.bubble),
          ),
        ),
        child: const _TypingDots(),
      ),
    );
  }

  Widget _inputBar() {
    return Container(
      padding: const EdgeInsets.fromLTRB(12, 10, 12, 12),
      decoration: const BoxDecoration(
        color: Colors.white,
        border: Border(top: BorderSide(color: Ez.line)),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.end,
        children: [
          Expanded(
            child: TextField(
              controller: _controller,
              focusNode: _inputFocus,
              enabled: !_busy,
              textInputAction: TextInputAction.send,
              onSubmitted: (_) => _send(),
              minLines: 1,
              maxLines: 5,
              style: const TextStyle(fontSize: 14.5, color: Ez.ink),
              decoration: InputDecoration(
                hintText: _busy
                    ? 'Menunggu jawaban…'
                    : 'Tulis pertanyaan Anda…',
                hintStyle: const TextStyle(color: Ez.muted, fontSize: 14),
                filled: true,
                fillColor: Ez.field,
                contentPadding: const EdgeInsets.symmetric(
                  horizontal: 15,
                  vertical: 13,
                ),
                enabledBorder: OutlineInputBorder(
                  borderRadius: BorderRadius.circular(EzRadius.field),
                  borderSide: const BorderSide(color: Ez.line),
                ),
                disabledBorder: OutlineInputBorder(
                  borderRadius: BorderRadius.circular(EzRadius.field),
                  borderSide: const BorderSide(color: Ez.line),
                ),
                focusedBorder: OutlineInputBorder(
                  borderRadius: BorderRadius.circular(EzRadius.field),
                  borderSide: const BorderSide(color: Ez.accent, width: 1.6),
                ),
              ),
            ),
          ),
          const SizedBox(width: 9),
          _busy ? _stopButton() : _sendButton(),
        ],
      ),
    );
  }

  /// Aksi utama — emas dengan ikon gelap, seperti tombol "Ke Absensi"
  /// pada kartu presensi Ethoz.
  Widget _sendButton() {
    return Tooltip(
      message: 'Kirim',
      child: GestureDetector(
        onTap: () => _send(),
        child: Container(
          width: 47,
          height: 47,
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(EzRadius.field),
            gradient: const LinearGradient(colors: [Ez.goldLight, Ez.goldDeep]),
            boxShadow: const [
              BoxShadow(
                color: Ez.shadowGold,
                blurRadius: 12,
                offset: Offset(0, 4),
              ),
            ],
          ),
          child: const Icon(
            Icons.arrow_upward_rounded,
            color: Ez.goldInk,
            size: 22,
          ),
        ),
      ),
    );
  }

  Widget _stopButton() {
    return Tooltip(
      message: 'Hentikan',
      child: GestureDetector(
        onTap: _stop,
        child: Container(
          width: 47,
          height: 47,
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(EzRadius.field),
            color: Ez.soft,
            border: Border.all(color: Ez.line),
          ),
          child: const Icon(Icons.stop_rounded, color: Ez.navy, size: 22),
        ),
      ),
    );
  }
}

// ── Riwayat percakapan ───────────────────────────────────────────
class _HistorySheet extends StatelessWidget {
  final List<ConversationSummary> items;
  final void Function(int id) onPick;
  const _HistorySheet({required this.items, required this.onPick});

  @override
  Widget build(BuildContext context) {
    return Container(
      constraints: BoxConstraints(
        maxHeight: MediaQuery.of(context).size.height * .7,
      ),
      decoration: const BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.vertical(top: Radius.circular(EzRadius.sheet)),
      ),
      padding: const EdgeInsets.fromLTRB(18, 12, 18, 22),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Center(
            child: Container(
              width: 40,
              height: 4,
              decoration: BoxDecoration(
                color: Ez.line,
                borderRadius: BorderRadius.circular(EzRadius.pill),
              ),
            ),
          ),
          const SizedBox(height: 16),
          const Text(
            'Riwayat percakapan',
            style: TextStyle(
              fontSize: 16,
              fontWeight: FontWeight.w600,
              color: Ez.navy,
            ),
          ),
          const SizedBox(height: 12),
          if (items.isEmpty)
            const Padding(
              padding: EdgeInsets.symmetric(vertical: 26),
              child: Text(
                'Belum ada percakapan tersimpan.',
                style: TextStyle(color: Ez.muted, fontSize: 13),
              ),
            )
          else
            Flexible(
              child: ListView.separated(
                shrinkWrap: true,
                itemCount: items.length,
                separatorBuilder: (_, _) => const SizedBox(height: 8),
                itemBuilder: (_, i) {
                  final c = items[i];
                  return Material(
                    color: Ez.soft,
                    borderRadius: BorderRadius.circular(EzRadius.listItem),
                    child: InkWell(
                      borderRadius: BorderRadius.circular(EzRadius.listItem),
                      onTap: () => onPick(c.id),
                      child: Padding(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 14,
                          vertical: 13,
                        ),
                        child: Text(
                          c.title,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(fontSize: 13.5, color: Ez.ink),
                        ),
                      ),
                    ),
                  );
                },
              ),
            ),
        ],
      ),
    );
  }
}

// ── Kursor berkedip saat jawaban mengalir ────────────────────────
class _Caret extends StatefulWidget {
  const _Caret();

  @override
  State<_Caret> createState() => _CaretState();
}

class _CaretState extends State<_Caret> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 900),
  )..repeat();

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: _c,
      builder: (_, _) {
        final on = _c.value < .5;
        return Container(
          width: 7,
          height: 15,
          margin: const EdgeInsets.only(bottom: 3),
          decoration: BoxDecoration(
            color: on ? Ez.accent : Colors.transparent,
            borderRadius: BorderRadius.circular(EzRadius.tick),
          ),
        );
      },
    );
  }
}

// ── Indikator "sedang mengetik" ──────────────────────────────────
class _TypingDots extends StatefulWidget {
  const _TypingDots();

  @override
  State<_TypingDots> createState() => _TypingDotsState();
}

class _TypingDotsState extends State<_TypingDots>
    with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 1000),
  )..repeat();

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: _c,
      builder: (_, _) {
        return Row(
          mainAxisSize: MainAxisSize.min,
          children: List.generate(3, (i) {
            final t = (_c.value + i * 0.2) % 1.0;
            final o = 0.3 + 0.7 * (t < 0.5 ? t * 2 : (1 - t) * 2);
            return Container(
              margin: const EdgeInsets.symmetric(horizontal: 2),
              width: 6,
              height: 6,
              decoration: BoxDecoration(
                color: Ez.accent.withValues(alpha: o.clamp(0.0, 1.0)),
                shape: BoxShape.circle,
              ),
            );
          }),
        );
      },
    );
  }
}

// ── Sumber jawaban ───────────────────────────────────────────────────

final _jobdescPrefix = RegExp(
  r'^JOB\s+DESCRIPTION\s*[—–-]\s*',
  caseSensitive: false,
);

/// Judul sumber yang dipersingkat untuk tampilan.
///
/// Ratusan judul job description diawali "JOB DESCRIPTION — " yang sama —
/// awalan itu tidak membedakan apa pun dan menghabiskan setengah baris.
/// Judul lengkapnya tetap tersedia lewat ketuk dan tekan lama.
String shortSourceTitle(String title) {
  final full = title.trim();
  final match = _jobdescPrefix.firstMatch(full);
  if (match == null) return full;

  final rest = full.substring(match.end).trim();
  return rest.isEmpty ? full : rest;
}

/// Sumber ini job description? Hanya dipakai memilih ikonnya — keterangan
/// jenisnya hilang bersama awalan yang dibuang [shortSourceTitle].
bool isJobdescSource(String title) => _jobdescPrefix.hasMatch(title.trim());

/// Dokumen yang dikutip jawaban: satu baris per sumber.
///
/// Dulu seluruh sumber digabung menjadi satu baris yang terpotong elipsis,
/// sehingga sumber yang benar-benar dikutip bisa tersembunyi di baliknya.
/// Kini tiap sumber punya barisnya sendiri dan judulnya boleh membungkus —
/// tidak ada sumber yang hilang di balik "…".
///
/// Tiga pertama langsung tampil; sisanya di balik "+N lainnya". Daftar
/// kosong tidak merender apa pun — tidak ada label "Sumber" tanpa isi.
class ChatSourceList extends StatefulWidget {
  const ChatSourceList({
    super.key,
    required this.sources,
    this.details = const {},
  });

  /// Urut dari yang paling diandalkan jawaban (urutan dari server).
  final List<String> sources;

  /// Nomor dokumen dan tanggal berlaku per judul — baris kedua tiap sumber,
  /// supaya pegawai tahu versi aturan mana yang dikutip.
  final Map<String, SourceDetail> details;

  /// Jumlah sumber yang langsung tampil.
  static const visible = 3;

  @override
  State<ChatSourceList> createState() => _ChatSourceListState();
}

class _ChatSourceListState extends State<ChatSourceList> {
  bool _showAll = false;

  /// Baris yang sedang menampilkan judul lengkapnya (diketuk).
  final Set<int> _expanded = {};

  @override
  void didUpdateWidget(covariant ChatSourceList oldWidget) {
    super.didUpdateWidget(oldWidget);
    // Elemen ini bisa dipakai ulang untuk jawaban lain (mis. setelah
    // "jawab ulang") — keadaan buka-tutup milik jawaban lama tidak ikut.
    if (!listEquals(oldWidget.sources, widget.sources)) {
      _showAll = false;
      _expanded.clear();
    }
  }

  @override
  Widget build(BuildContext context) {
    final sources = widget.sources;
    if (sources.isEmpty) return const SizedBox.shrink();

    final hidden = sources.length - ChatSourceList.visible;
    final shown = (_showAll || hidden <= 0)
        ? sources
        : sources.sublist(0, ChatSourceList.visible);

    return Padding(
      padding: const EdgeInsets.only(left: 4, top: 3, bottom: 2),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          const Text(
            'Sumber',
            style: TextStyle(
              fontSize: 11,
              fontWeight: FontWeight.w600,
              letterSpacing: 0.2,
              color: Ez.muted,
            ),
          ),
          const SizedBox(height: 2),
          for (var i = 0; i < shown.length; i++) _source(i, shown[i]),
          if (hidden > 0) _moreToggle(hidden),
        ],
      ),
    );
  }

  /// Satu sumber. Ketuk = tampilkan/sembunyikan judul lengkap; tekan lama
  /// (dan sorot, di web) = tooltip judul lengkap.
  Widget _source(int index, String title) {
    final short = shortSourceTitle(title);
    final expandable = short != title;
    final expanded = _expanded.contains(index);
    final validity = widget.details[title]?.label;

    return Tooltip(
      message: title,
      child: InkWell(
        borderRadius: BorderRadius.circular(EzRadius.quote),
        onTap: expandable
            ? () => setState(() {
                if (!_expanded.remove(index)) _expanded.add(index);
              })
            : null,
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 2),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Padding(
                padding: const EdgeInsets.only(top: 1),
                child: Icon(
                  isJobdescSource(title)
                      ? Icons.badge_outlined
                      : Icons.description_outlined,
                  size: 13,
                  color: Ez.muted,
                ),
              ),
              const SizedBox(width: 5),
              // Tanpa maxLines/elipsis: judul panjang membungkus utuh,
              // tidak terpotong di tengah kata.
              Flexible(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      expanded ? title : short,
                      style: const TextStyle(
                        fontSize: 11.5,
                        height: 1.35,
                        color: Ez.muted,
                      ),
                    ),
                    if (validity != null)
                      Text(
                        validity,
                        style: const TextStyle(
                          fontSize: 10.5,
                          height: 1.35,
                          color: Ez.muted,
                          fontStyle: FontStyle.italic,
                        ),
                      ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _moreToggle(int hidden) {
    return InkWell(
      borderRadius: BorderRadius.circular(EzRadius.quote),
      onTap: () => setState(() => _showAll = !_showAll),
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 3),
        child: Text(
          _showAll ? 'Tampilkan lebih sedikit' : '+$hidden lainnya',
          style: const TextStyle(
            fontSize: 11.5,
            fontWeight: FontWeight.w600,
            color: Ez.blue,
          ),
        ),
      ),
    );
  }
}
