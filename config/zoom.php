<?php

return [
    'max_concurrent_meetings' => (int) env('ZOOM_MAX_CONCURRENT_MEETINGS', 1),
    'queue_connection' => env('ZOOM_QUEUE_CONNECTION', 'database'),
    'account_id' => env('ZOOM_ACCOUNT_ID'),
    'client_id' => env('ZOOM_CLIENT_ID'),
    'client_secret' => env('ZOOM_CLIENT_SECRET'),
    'webhook_secret' => env('ZOOM_WEBHOOK_SECRET'),
    'host_id' => env('ZOOM_HOST_ID'),
    'terms_version' => '2026-11-07',
];
