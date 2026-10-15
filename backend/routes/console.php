<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Rapikan status dokumen yang masa berlakunya lewat kemarin. Bot sendiri sudah
// berhenti memakainya sejak tengah malam (ChatbotDocument::valid()); jadwal
// ini menyamakan status yang terlihat di konsol. Waktunya WIB, sesuai
// kalender yang dipakai tanggal berlaku. Jadwal hanya berjalan bila
// `php artisan schedule:run` dipanggil tiap menit (cron / Task Scheduler).
Schedule::command('chatbot:sweep-expired')
    ->dailyAt('00:10')
    ->timezone((string) config('chatbot.timezone'));
