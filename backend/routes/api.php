<?php

use App\Http\Controllers\Auth\ApiTokenController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Login pegawai untuk klien Flutter (mobile & web): email + kata sandi →
// token Sanctum berumur terbatas. Batas percobaan dihitung per email + IP
// (lihat AppServiceProvider), agar kantor yang berbagi satu IP publik tidak
// saling mengunci.
Route::post('/login', [ApiTokenController::class, 'store'])
    ->middleware('throttle:api-login')
    ->name('api.login');

Route::post('/logout', [ApiTokenController::class, 'destroy'])
    ->middleware('auth:sanctum')
    ->name('api.logout');

// Chatbot untuk aplikasi mobile — Authorization: Bearer <token Sanctum>.
Route::middleware('auth:sanctum')->name('api.')->group(base_path('routes/chatbot.php'));
