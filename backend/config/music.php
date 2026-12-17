<?php

return [
    // Where streamed tracks are cached on the server, relative to storage/app.
    'cache_dir' => env('MUSIC_CACHE_DIR', 'music-cache'),

    // Server-side audio cache limit in megabytes; 0 keeps every file (needed when prefetching the whole library).
    // Above the limit, least recently played files are pruned first.
    'cache_max_mb' => (int) env('MUSIC_CACHE_MAX_MB', 0),

    // Download every song to the server in the background, so plays never wait on Telegram.
    'prefetch' => [
        'enabled' => (bool) env('MUSIC_PREFETCH', true),
        // Stop downloading when the disk has less free space than this.
        'min_free_mb' => (int) env('MUSIC_MIN_FREE_MB', 2048),
    ],

    'covers_dir' => 'covers',
    'avatars_dir' => 'avatars',

    // MadelineProto session directory, relative to storage/app.
    'telegram_session' => env('TELEGRAM_SESSION', 'telegram/session.madeline'),
    // App keys for the user-account session (discovery) when none were entered in the admin panel; the same
    // ones the local Bot API server uses.
    'telegram_api_id' => env('TELEGRAM_API_ID'),
    'telegram_api_hash' => env('TELEGRAM_API_HASH'),

    // Daily discovery: public channels read with the connected Telegram account for new songs by the artists
    // members follow or play most. Only songs posted in the last few days, and only so many per run.
    'discovery' => [
        'channels' => array_filter(explode(',', env('MUSIC_DISCOVERY_CHANNELS', 'ahangify,music_vip12,tehranmusic,behmusic'))),
        'days' => (int) env('MUSIC_DISCOVERY_DAYS', 7),
        'max_per_run' => (int) env('MUSIC_DISCOVERY_MAX', 30),
        'max_file_mb' => (int) env('MUSIC_DISCOVERY_MAX_FILE_MB', 60),
        'artists' => (int) env('MUSIC_DISCOVERY_ARTISTS', 40),
        // Artists like the most played ones are looked for too: this many top artists, so many similar each.
        'similar_of' => (int) env('MUSIC_DISCOVERY_SIMILAR_OF', 12),
        'similar_each' => (int) env('MUSIC_DISCOVERY_SIMILAR_EACH', 6),
    ],

    // Admin uploads.
    'upload_max_mb' => (int) env('MUSIC_UPLOAD_MAX_MB', 200),

    // Bot API mode: sync through a bot that is an admin of the channel (no my.telegram.org keys needed).
    // Android app releases: GitHub repository whose latest release carries harmony.apk.
    'android' => [
        'repo' => env('ANDROID_RELEASES_REPO', 'hosseinganji/harmuny'),
    ],

    'bot' => [
        'api_url' => env('TELEGRAM_BOT_API_URL', 'https://api.telegram.org'),
        // The public Bot API refuses downloads above 20 MB; a local Bot API server (docker compose
        // profile "bigfiles") allows up to 2000 MB.
        'max_file_bytes' => (int) env('TELEGRAM_BOT_MAX_FILE_MB', 20) * 1024 * 1024,
        // True when api_url is our own Bot API server running with --local (files arrive on its disk).
        'local_server' => (bool) env('TELEGRAM_BOT_API_LOCAL', false),
        // How many missing message ids in a row end a history scan.
        'scan_gap' => (int) env('TELEGRAM_SCAN_GAP', 60),
    ],

    // Optional proxy for reaching Telegram, e.g. socks5h://127.0.0.1:1080 or http://127.0.0.1:8080. Used by both modes.
    'telegram_proxy' => env('TELEGRAM_PROXY'),

    // Optional MTProxy for the user-account (MTProto) mode only, as a t.me/proxy?server=...&port=...&secret=... link.
    // The bot mode talks HTTPS to the Bot API, which an MTProxy cannot carry.
    'telegram_mtproxy' => env('TELEGRAM_MTPROXY'),

    // Song lists show a song's play count once it has been played more than this many times.
    'play_count_badge_min' => (int) env('PLAY_COUNT_BADGE_MIN', 10),

    // Admin reports bucket days and hours in this timezone (the listeners' local time).
    'reports_timezone' => env('REPORTS_TIMEZONE', 'Asia/Tehran'),

    // Minutes between automatic incremental channel syncs.
    'sync_interval' => (int) env('TELEGRAM_SYNC_INTERVAL', 10),

    'lyrics' => [
        'enabled' => (bool) env('LYRICS_ENABLED', true),
        'lrclib_url' => env('LRCLIB_URL', 'https://lrclib.net'),
    ],

    // Optional admin account created by `php artisan db:seed`.
    'admin' => [
        'username' => env('ADMIN_USERNAME'),
        'password' => env('ADMIN_PASSWORD'),
        'name' => env('ADMIN_NAME', 'Admin'),
    ],
];
