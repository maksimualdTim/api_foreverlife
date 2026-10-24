<?php

/*
|--------------------------------------------------------------------------
| MITI learning module
|--------------------------------------------------------------------------
| Videos are hosted by Bunny Stream (upload, encoding, signed embed player);
| downloadable materials live in a private Bunny Storage zone and are
| streamed through the API after the access check.
*/

return [
    /** Content languages: the platform locales. */
    'languages' => array_values(array_filter(array_map('trim', explode(',', (string) env('MITI_CONTENT_LANGUAGES', 'ru,uz,kk'))))),

    /** Lifetime of a signed player URL. It bounds how long a copied URL keeps working. */
    'playback_ttl_minutes' => (int) env('MITI_PLAYBACK_TTL_MINUTES', 15),

    /** Lifetime of the TUS upload signature handed to the admin's browser. */
    'upload_ttl_hours' => (int) env('MITI_UPLOAD_TTL_HOURS', 6),

    /** Laravel disk for new materials: "bunny" (production) or any configured disk. */
    'materials_disk' => env('MITI_MATERIALS_DISK', 'bunny'),

    /** Largest material upload, in kilobytes. */
    'material_max_kb' => (int) env('MITI_MATERIAL_MAX_KB', 512000),

    'bunny' => [
        'stream' => [
            'api_url' => env('BUNNY_STREAM_API_URL', 'https://video.bunnycdn.com'),
            'library_id' => env('BUNNY_STREAM_LIBRARY_ID'),
            'api_key' => env('BUNNY_STREAM_API_KEY'),
            /** Signs the Bunny webhook (the legacy API used the read-only key). */
            'webhook_secret' => env('BUNNY_STREAM_WEBHOOK_SECRET', env('BUNNY_STREAM_READ_ONLY_API_KEY')),
            'embed_token_key' => env('BUNNY_STREAM_EMBED_TOKEN_KEY'),
            'player_url' => env('BUNNY_STREAM_PLAYER_URL', 'https://player.mediadelivery.net'),
            /** Pull zone of the library (vz-…b-cdn.net), for thumbnails when Bunny omits thumbnailUrl. */
            'cdn_hostname' => env('BUNNY_STREAM_CDN_HOSTNAME'),
        ],
        'storage' => [
            'host' => env('BUNNY_STORAGE_HOST', 'https://storage.bunnycdn.com'),
            'zone' => env('BUNNY_STORAGE_ZONE'),
            'access_key' => env('BUNNY_STORAGE_ACCESS_KEY'),
        ],
    ],

    'broadcasts' => [
        /** Messages per queued batch; Telegram allows ~30 messages per second per bot. */
        'batch_size' => (int) env('MITI_BROADCAST_BATCH_SIZE', 25),
        'max_attempts' => (int) env('MITI_BROADCAST_MAX_ATTEMPTS', 5),
    ],

    /** Where the legacy importer finds MITI data and assets. */
    'legacy' => [
        'content_connection' => env('MITI_LEGACY_CONTENT_CONNECTION', 'legacy_uz'),
        'assets_path' => env('MITI_LEGACY_ASSETS_PATH'),
        'assets_base_url' => env('MITI_LEGACY_ASSETS_BASE_URL'),
        /** Legacy MySQL TIMESTAMP/DATETIME values are local times of this zone. */
        'timezone' => env('MITI_LEGACY_TIMEZONE', 'Asia/Tashkent'),
        /** Token of the retired MITI bot, only for the one-time migration announcement. */
        'bot_token' => env('MITI_LEGACY_BOT_TOKEN'),
    ],
];
