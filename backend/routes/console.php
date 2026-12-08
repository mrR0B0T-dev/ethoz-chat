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

// Ringkasan biaya hari kemarin (WIB). Dasbor membaca ringkasan untuk hari
// lampau dan buku besar hanya untuk hari ini; selama ringkasan kemarin belum
// ada, dasbor membaca hari itu dari buku besar juga — benar, hanya lebih
// lambat. Pukul 00.20 memberi jeda bagi jawaban yang dimulai sebelum tengah
// malam (aliran terlama 10 menit).
Schedule::command('chatbot:usage-rollup')
    ->dailyAt('00:20')
    ->timezone((string) config('chatbot.timezone'))
    ->withoutOverlapping();

// Rekonsiliasi dengan laporan biaya Anthropic (bulan lalu + bulan berjalan).
// Tanpa ANTHROPIC_ADMIN_KEY hanya total buku besar untuk faktur manual yang
// diperbarui. Laporan Anthropic tertinggal ±5 menit — pukul 06.15 aman.
Schedule::command('chatbot:usage-reconcile')
    ->dailyAt('06:15')
    ->timezone((string) config('chatbot.timezone'))
    ->withoutOverlapping();
