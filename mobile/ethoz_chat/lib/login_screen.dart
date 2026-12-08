// Layar login pegawai Ethoz Chat.

import 'package:flutter/material.dart';

import 'auth.dart';
import 'ethoz_chatbot.dart' show Ez, EzRadius, EthozLogo;

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _email = TextEditingController();
  final _password = TextEditingController();
  final _passwordFocus = FocusNode();
  bool _busy = false;
  bool _obscure = true;
  String? _error;

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    _passwordFocus.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_busy) return;
    final email = _email.text.trim();
    final password = _password.text;
    if (email.isEmpty || password.isEmpty) {
      setState(() => _error = 'Isi email dan kata sandi.');
      return;
    }

    setState(() {
      _busy = true;
      _error = null;
    });
    final error = await AuthSession.instance.signIn(email, password);

    // Berhasil: AuthGate berganti ke layar chat dan layar ini dibuang.
    if (!mounted) return;
    setState(() {
      _busy = false;
      _error = error;
    });
  }

  InputDecoration _decoration(String label, {Widget? suffix}) {
    final border = OutlineInputBorder(
      borderRadius: BorderRadius.circular(EzRadius.field),
      borderSide: const BorderSide(color: Ez.line),
    );
    return InputDecoration(
      labelText: label,
      filled: true,
      fillColor: Ez.field,
      suffixIcon: suffix,
      border: border,
      enabledBorder: border,
      focusedBorder: border.copyWith(
        borderSide: const BorderSide(color: Ez.azure, width: 1.6),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Ez.soft,
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 400),
              child: AutofillGroup(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    const Center(
                      child: EthozLogo(size: 62, radius: 20, glow: 22),
                    ),
                    const SizedBox(height: 18),
                    const Text(
                      'Ethoz Chat',
                      textAlign: TextAlign.center,
                      style: TextStyle(
                        color: Ez.ink,
                        fontSize: 22,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    const SizedBox(height: 6),
                    const Text(
                      'Masuk dengan akun pegawai Anda.',
                      textAlign: TextAlign.center,
                      style: TextStyle(color: Ez.muted, fontSize: 14),
                    ),
                    const SizedBox(height: 28),
                    TextField(
                      controller: _email,
                      enabled: !_busy,
                      keyboardType: TextInputType.emailAddress,
                      autofillHints: const [AutofillHints.email],
                      textInputAction: TextInputAction.next,
                      onSubmitted: (_) => _passwordFocus.requestFocus(),
                      decoration: _decoration('Email'),
                    ),
                    const SizedBox(height: 14),
                    TextField(
                      controller: _password,
                      focusNode: _passwordFocus,
                      enabled: !_busy,
                      obscureText: _obscure,
                      autofillHints: const [AutofillHints.password],
                      textInputAction: TextInputAction.done,
                      onSubmitted: (_) => _submit(),
                      decoration: _decoration(
                        'Kata sandi',
                        suffix: IconButton(
                          tooltip: _obscure
                              ? 'Tampilkan kata sandi'
                              : 'Sembunyikan kata sandi',
                          icon: Icon(
                            _obscure
                                ? Icons.visibility_outlined
                                : Icons.visibility_off_outlined,
                          ),
                          onPressed: () => setState(() => _obscure = !_obscure),
                        ),
                      ),
                    ),
                    if (_error != null) ...[
                      const SizedBox(height: 14),
                      Text(
                        _error!,
                        style: const TextStyle(color: Ez.danger, fontSize: 13.5),
                      ),
                    ],
                    const SizedBox(height: 22),
                    SizedBox(
                      height: 50,
                      child: FilledButton(
                        onPressed: _busy ? null : _submit,
                        style: FilledButton.styleFrom(
                          backgroundColor: Ez.gold,
                          foregroundColor: Ez.goldInk,
                          shape: RoundedRectangleBorder(
                            borderRadius: BorderRadius.circular(EzRadius.field),
                          ),
                          textStyle: const TextStyle(
                            fontSize: 15,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                        child: _busy
                            ? const SizedBox(
                                width: 22,
                                height: 22,
                                child: CircularProgressIndicator(
                                  strokeWidth: 2.4,
                                  color: Ez.goldInk,
                                ),
                              )
                            : const Text('Masuk'),
                      ),
                    ),
                    const SizedBox(height: 18),
                    const Text(
                      'Belum punya akun atau lupa kata sandi? '
                      'Hubungi Tim Support HCMS.',
                      textAlign: TextAlign.center,
                      style: TextStyle(color: Ez.muted, fontSize: 12.5),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
