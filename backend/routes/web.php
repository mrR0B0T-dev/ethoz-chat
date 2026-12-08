<?php

use App\Http\Controllers\Admin\UsageDashboardController;
use App\Http\Controllers\Admin\UsageSettingsController;
use App\Http\Controllers\Auth\LoginController;
use Illuminate\Support\Facades\Route;

// Halaman depan langsung menuju konsol admin. Dibuat sebagai redirect, bukan
// view() langsung: dengan redirect, middleware auth + gate 'manage-chatbot'
// pada /admin/chatbot tetap berlaku, dan tamu diarahkan ke halaman login.
Route::redirect('/', '/admin/chatbot');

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

// Atribusi biaya — dasbor, ekspor, tutup periode, dan pengaturannya. Angka per
// tenant cukup manage-chatbot; angka PER PEGAWAI butuh view-usage-per-user.
Route::middleware(['auth', 'can:manage-chatbot'])
    ->prefix('admin/chatbot/usage')
    ->name('admin.usage.')
    ->group(function () {
        Route::get('/', [UsageDashboardController::class, 'index'])->name('index');
        Route::get('turns/{turn}', [UsageDashboardController::class, 'turn'])->whereUuid('turn')->name('turn');
        Route::get('export', [UsageDashboardController::class, 'export'])->name('export');
        Route::get('pegawai', [UsageDashboardController::class, 'employees'])
            ->middleware('can:view-usage-per-user')->name('employees');

        Route::post('periods/{periode}/close', [UsageDashboardController::class, 'close'])
            ->where('periode', '\d{4}-\d{2}')->name('periods.close');
        Route::post('periods/{periode}/reopen', [UsageDashboardController::class, 'reopen'])
            ->where('periode', '\d{4}-\d{2}')->name('periods.reopen');
        Route::post('reconciliation/{periode}', [UsageDashboardController::class, 'invoice'])
            ->where('periode', '\d{4}-\d{2}')->name('invoice');
        Route::post('backfill', [UsageDashboardController::class, 'backfill'])->name('backfill');

        Route::get('pengaturan', [UsageSettingsController::class, 'show'])->name('settings');
        Route::post('tenants', [UsageSettingsController::class, 'storeTenant'])->name('tenants.store');
        Route::put('tenants/{tenant}', [UsageSettingsController::class, 'updateTenant'])->whereNumber('tenant')->name('tenants.update');
        Route::delete('tenants/{tenant}', [UsageSettingsController::class, 'destroyTenant'])->whereNumber('tenant')->name('tenants.destroy');
        Route::post('aliases', [UsageSettingsController::class, 'storeAlias'])->name('aliases.store');
        Route::delete('aliases/{alias}', [UsageSettingsController::class, 'destroyAlias'])->whereNumber('alias')->name('aliases.destroy');
        Route::post('prices', [UsageSettingsController::class, 'storePrice'])->name('prices.store');
        Route::delete('prices/{price}', [UsageSettingsController::class, 'destroyPrice'])->whereNumber('price')->name('prices.destroy');
        Route::post('fx', [UsageSettingsController::class, 'storeFx'])->name('fx.store');
        Route::post('budgets', [UsageSettingsController::class, 'storeBudget'])->name('budgets.store');
        Route::post('budgets/copy', [UsageSettingsController::class, 'copyBudgets'])->name('budgets.copy');
        Route::delete('budgets/{budget}', [UsageSettingsController::class, 'destroyBudget'])->whereNumber('budget')->name('budgets.destroy');
    });
