<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Login pegawai untuk klien Ethoz Chat (Flutter mobile & web): email + kata
 * sandi ditukar dengan token Sanctum yang punya masa berlaku.
 *
 * Sama seperti LoginController, ini pengganti sementara sampai login datang
 * dari autentikasi Ethoz yang sudah ada. Kredensialnya sama dengan login web
 * (email), jadi satu akun berlaku di konsol admin maupun aplikasi.
 *
 * Umur token dibatasi (chatbot.auth.token_ttl_hours) karena di klien web token
 * tersimpan di peramban: token yang bocor tidak berlaku selamanya.
 */
class ApiTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:60',
        ]);

        $user = User::where('email', $data['email'])->first();

        // Pesan yang sama untuk email tak terdaftar dan sandi salah, agar
        // tidak membocorkan email mana yang punya akun.
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => 'Email atau kata sandi tidak cocok.',
            ]);
        }

        $hours = max(1, (int) config('chatbot.auth.token_ttl_hours', 12));
        $token = $user->createToken(
            $data['device_name'] ?? 'ethoz-chat',
            ['*'],
            now()->addHours($hours),
        );

        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'user' => ['name' => $user->name, 'email' => $user->email],
        ]);
    }

    public function destroy(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();

        // Permintaan bersesi cookie tidak punya baris token untuk dihapus.
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }
}
