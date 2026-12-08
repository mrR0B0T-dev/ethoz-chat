// Sesi login pegawai Ethoz Chat.
//
// Token Sanctum diperoleh dari POST /api/login dan disimpan di perangkat
// (shared_preferences; di Web memakai localStorage), sehingga pegawai tidak
// perlu login ulang sampai tokennya kedaluwarsa atau dicabut. Umur token
// diatur backend (CHATBOT_TOKEN_TTL_HOURS).

import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';

import 'ethoz_chatbot.dart' show EthozChatConfig;

class AuthSession extends ChangeNotifier {
  AuthSession._();

  /// Satu sesi untuk seluruh aplikasi.
  static final AuthSession instance = AuthSession._();

  static const _tokenKey = 'ethoz_chat.token';
  static const _nameKey = 'ethoz_chat.name';

  String? _token;
  String? _name;

  String? get token => _token;
  String? get name => _name;
  bool get isSignedIn => _token != null;

  /// Muat sesi tersimpan. Dipanggil sekali sebelum layar pertama digambar.
  Future<void> load() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      _token = prefs.getString(_tokenKey);
      _name = prefs.getString(_nameKey);
    } catch (e) {
      // Penyimpanan tidak tersedia: mulai tanpa sesi, pegawai login biasa.
      debugPrint('Sesi tersimpan tidak bisa dibaca: $e');
    }
    notifyListeners();
  }

  /// Login dengan email + kata sandi. Null bila berhasil; selain itu pesan
  /// galat yang layak ditampilkan ke pegawai.
  Future<String?> signIn(String email, String password) async {
    final http.Response res;
    try {
      res = await http
          .post(
            Uri.parse('${EthozChatConfig.api}/login'),
            headers: const {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
            },
            body: jsonEncode({
              'email': email.trim(),
              'password': password,
              'device_name': kIsWeb ? 'ethoz-chat-web' : 'ethoz-chat-mobile',
            }),
          )
          .timeout(const Duration(seconds: 20));
    } catch (e) {
      debugPrint('Login gagal terhubung: $e');
      return 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
    }

    if (res.statusCode == 422) return 'Email atau kata sandi tidak cocok.';
    if (res.statusCode == 429) {
      return 'Terlalu banyak percobaan. Coba lagi dalam satu menit.';
    }
    if (res.statusCode != 200) return 'Login gagal (HTTP ${res.statusCode}).';

    final Object? data;
    try {
      data = jsonDecode(utf8.decode(res.bodyBytes));
    } catch (_) {
      return 'Respons server tidak dikenali.';
    }
    if (data is! Map) return 'Respons server tidak dikenali.';

    final token = data['token'];
    if (token is! String || token.isEmpty) {
      return 'Respons server tidak dikenali.';
    }
    final user = data['user'];
    final name =
        user is Map && user['name'] is String ? user['name'] as String : null;

    _token = token;
    _name = name;
    notifyListeners();

    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(_tokenKey, token);
      if (name != null) {
        await prefs.setString(_nameKey, name);
      } else {
        await prefs.remove(_nameKey);
      }
    } catch (e) {
      // Tetap masuk untuk sesi ini; hanya tidak diingat setelah dimuat ulang.
      debugPrint('Sesi tidak bisa disimpan: $e');
    }
    return null;
  }

  /// Keluar: cabut token di server bila bisa, lalu lupakan di perangkat.
  Future<void> signOut() async {
    final token = _token;
    if (token != null) {
      try {
        await http
            .post(
              Uri.parse('${EthozChatConfig.api}/logout'),
              headers: {
                'Accept': 'application/json',
                'Authorization': 'Bearer $token',
              },
            )
            .timeout(const Duration(seconds: 10));
      } catch (_) {
        // Server tak terjangkau: token tetap gugur sendiri saat kedaluwarsa.
      }
    }
    await _forget();
  }

  /// Server menolak token (401: kedaluwarsa atau dicabut), jadi kembali ke
  /// layar login. Tidak melakukan apa-apa bila memang belum login.
  void expire() {
    if (_token == null) return;
    unawaited(_forget());
  }

  Future<void> _forget() async {
    _token = null;
    _name = null;
    notifyListeners();
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.remove(_tokenKey);
      await prefs.remove(_nameKey);
    } catch (e) {
      debugPrint('Sesi tersimpan tidak bisa dihapus: $e');
    }
  }
}
