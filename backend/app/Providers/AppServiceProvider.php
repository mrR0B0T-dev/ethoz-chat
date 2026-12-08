<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('manage-chatbot', fn ($user) => in_array($user->role, ['hr', 'admin']));

        // Login pegawai (POST /api/login): 5 percobaan per menit per email + IP.
        // Kunci IP saja akan mengunci satu kantor sekaligus, karena pegawai di
        // balik NAT kantor berbagi satu IP publik.
        RateLimiter::for('api-login', fn (Request $request) => Limit::perMinute(5)->by(
            mb_strtolower((string) $request->input('email')).'|'.$request->ip()
        ));
    }
}
