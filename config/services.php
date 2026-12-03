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

    'wabaileys' => [
        'url' => env('WABAILEYS_URL'),
        'api_key' => env('WABAILEYS_API_KEY'),
        'sender_phone' => env('WABAILEYS_SENDER_PHONE'),
        // Antrian outbox (lihat docs/whatsapp-queue.md): wa-high = notifikasi
        // langsung, wa-low = ringkasan & pengingat terjadwal.
        'queue_high' => env('WABAILEYS_QUEUE_HIGH', 'wa-high'),
        'queue_low' => env('WABAILEYS_QUEUE_LOW', 'wa-low'),
        // Jeda antar-pesan = gap + acak 0..jitter detik (batas gateway 30/menit).
        'gap_seconds' => (int) env('WABAILEYS_GAP_SECONDS', 3),
        'gap_jitter_seconds' => (int) env('WABAILEYS_GAP_JITTER_SECONDS', 2),
    ],

];
