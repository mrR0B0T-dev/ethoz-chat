<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-haiku-4-5-20251001'),

        // Alamat Messages API. Ubah hanya untuk gateway/proxy perusahaan, atau
        // hulu tiruan saat menguji aliran SSE dari ujung ke ujung.
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),

        /*
         | Model murah untuk menulis ulang pertanyaan lanjutan ("ya boleh",
         | "kalau wewenangnya?") menjadi kueri pencarian — lihat
         | App\Services\FollowUpResolver. Sengaja terpisah dari model penjawab:
         | tugasnya sepele dan Haiku ±20× lebih murah.
         |
         | Permintaannya mematikan thinking. Claude Sonnet 5.5 dan Opus 5.5
         | menolak itu dengan 400 — jangan arahkan ke sana, atau penulisan ulang
         | selalu gagal dan jatuh ke heuristik (tercatat sebagai warning di log).
         */
        'rewrite_model' => env('ANTHROPIC_REWRITE_MODEL', 'claude-haiku-5-5'),

        /*
         | Kunci Admin API (sk-ant-admin01-…) — HANYA untuk membaca laporan
         | biaya organisasi (/v1/organizations/cost_report) saat rekonsiliasi.
         | Bukan kunci Messages API dan tidak pernah dikirim ke klien. Kosong =
         | rekonsiliasi otomatis mati; total faktur bisa diisi manual di dasbor.
         */
        'admin_key' => env('ANTHROPIC_ADMIN_KEY'),
        'admin_base_url' => env('ANTHROPIC_ADMIN_BASE_URL', 'https://api.anthropic.com'),

        // Bila organisasi Anthropic dipakai aplikasi lain juga, batasi
        // rekonsiliasi ke workspace Ethoz Chat ("default" = Default Workspace).
        'reconcile_workspace_id' => env('ANTHROPIC_RECONCILE_WORKSPACE_ID'),
    ],

];
