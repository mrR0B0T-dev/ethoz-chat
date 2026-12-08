<?php

use App\Http\Controllers\Auth\LoginController;
use Illuminate\Support\Facades\Route;

// Halaman depan: klien chat pegawai (Flutter web di /app/) bila build-nya ikut
// terpasang — lihat Dockerfile. Tanpa build itu (mis. pengembangan lokal),
// menuju konsol admin seperti sebelumnya. Dibuat sebagai redirect, bukan
// view() langsung: middleware auth + gate 'manage-chatbot' pada /admin/chatbot
// tetap berlaku, dan tamu diarahkan ke halaman login.
Route::get('/', fn () => redirect(
    is_file(public_path('app/index.html')) ? '/app/' : route('admin.chatbot')
));

// Login sesi — pengganti sementara agar backend mandiri ini bisa dipakai.
// Di produksi, sesi datang dari autentikasi Ethoz yang sudah ada.
// Route bernama 'login' juga dibutuhkan middleware auth untuk mengarahkan tamu.
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])
        ->middleware('throttle:5,1')
        ->name('login.attempt');
});

Route::post('/logout', [LoginController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

// Chatbot untuk klien web Ethoz — pakai cookie sesi login yang sudah ada.
Route::middleware('auth')->group(base_path('routes/chatbot.php'));

// Halaman konsol admin (Blade). Sengaja hanya di sisi web — halaman HTML tidak
// relevan untuk routes/api.php yang dipakai aplikasi mobile lewat token Sanctum.
Route::middleware(['auth', 'can:manage-chatbot'])->group(function () {
    Route::get('/admin/chatbot', fn () => view('admin.chatbot'))->name('admin.chatbot');
    Route::get('/admin/chatbot/monitor', fn () => view('admin.monitor'))->name('admin.chatbot.monitor');
});
