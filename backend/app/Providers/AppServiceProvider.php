<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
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

        // Biaya PER PEGAWAI lebih sensitif daripada angka per unit: selain
        // manage-chatbot, emailnya harus tercantum di
        // CHATBOT_USAGE_PER_USER_VIEWERS. Daftar kosong = tidak ada yang boleh.
        Gate::define('view-usage-per-user', fn ($user) => in_array($user->role, ['hr', 'admin'])
            && in_array(mb_strtolower((string) $user->email), (array) config('chatbot.usage.per_user_viewers'), true));
    }
}
