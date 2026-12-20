<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'google_sheets' => [
        'webhook_url' => env('GOOGLE_SHEET_WEBHOOK_URL', ''),
        'spreadsheet_id' => env('GOOGLE_SPREADSHEET_ID', '1oBtqSEj0IZKzZAMQKquuyve242uKPEzShn4-uI92cCE'),
        'rates_csv_url' => env('GOOGLE_SHEET_RATES_CSV_URL', 'https://docs.google.com/spreadsheets/d/1fd-3VqrxFxU_1icUOh2AaKlNulOQKF-32A3WJ2UeLn4/export?format=csv&gid=1319753844'),
        'rates_cache_db' => storage_path('app/freight_rates.sqlite'),
    ],

    // Dokumen Gudang (Memo/DO) diteruskan ke SCM Arsip; token sama dengan WHMS_INTEGRATION_TOKEN di SCM Arsip
    'scm_arsip' => [
        'url' => env('SCM_ARSIP_URL'),
        'token' => env('SCM_ARSIP_TOKEN'),
    ],

    'whatsapp' => [
        'otp_expires_in' => (int) env('WHATSAPP_OTP_EXPIRES_IN', 300),
    ],

    'whatsapp_gateway' => [
        // An empty WAG_URL= line still falls back to WagHub.
        'url' => env('WAG_URL') ?: 'https://waghub.mekayastudio.com',
        'token' => env('WAG_TOKEN'),
        'timeout' => (float) env('WAG_TIMEOUT', 15),
        'connect_timeout' => (float) env('WAG_CONNECT_TIMEOUT', 5),
        'ca_bundle' => env('WAG_CA_BUNDLE'),
    ],

    // Bot Telegram untuk tanya data Surat Jalan; token dari @BotFather, secret bebas (dicek di setiap webhook)
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        // Awalan kode hubungkan akun (t.me/bot?start=wms_KODE) supaya bot gabungan tahu link itu milik WMS
        'start_prefix' => env('TELEGRAM_START_PREFIX', 'wms_'),
        // Token untuk bot gabungan (web lain pemilik bot) yang meneruskan pesan WMS ke /api/telegram-bridge
        'bridge_token' => env('TELEGRAM_BRIDGE_TOKEN'),
    ],

    // AI (API kompatibel OpenAI) untuk menjawab pertanyaan bebas di bot Telegram; kosong = bot pakai perintah kata kunci saja
    'ai' => [
        'base_url' => env('OPENAI_COMPATIBLE_BASE_URL'),
        'api_key' => env('OPENAI_COMPATIBLE_API_KEY'),
        'model' => env('OPENAI_COMPATIBLE_MODEL'),
        'timeout' => (int) env('OPENAI_COMPATIBLE_TIMEOUT', 45),
    ],

    // Verifikasi foto nota. Provider, model, dan on/off hanya diatur di panel (Pengaturan > AI);
    // dari .env hanya API key yang dibaca, dan hanya bila di panel masih kosong.
    'nota_ocr' => [
        'claude' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
        ],
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
        ],
    ],

    // Link download aplikasi mobile WMS (sam-app), dikirim via WhatsApp saat akun baru dibuat
    'wms_app' => [
        'name' => env('WMS_APP_NAME', 'WMS'),
        'playstore_url' => env('WMS_APP_PLAYSTORE_URL'),
        'testflight_url' => env('WMS_APP_TESTFLIGHT_URL'),
    ],

];
