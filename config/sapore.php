<?php

return [
    // Persen dari subtotal. Ubah lewat .env: SAPORE_TAX_RATE=11
    'tax_rate' => (float) env('SAPORE_TAX_RATE', 10),
    'service_rate' => (float) env('SAPORE_SERVICE_RATE', 5),
    'food_cost_target' => (float) env('SAPORE_FOOD_COST_TARGET', 35),

    // Backup: dienkripsi dengan BACKUP_PASSPHRASE lalu dikirim ke Google Drive (opsional).
    'backup' => [
        'passphrase' => env('BACKUP_PASSPHRASE'),
        'keep_daily' => (int) env('BACKUP_KEEP_DAILY', 14),
        'keep_weekly' => (int) env('BACKUP_KEEP_WEEKLY', 8),
        'google_client_id' => env('GOOGLE_CLIENT_ID'),
        'google_client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'google_refresh_token' => env('GOOGLE_REFRESH_TOKEN'),
    ],
];