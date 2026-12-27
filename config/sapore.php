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

    // Keamanan printer thermal jaringan (anti-SSRF): hanya IP privat LAN dan port raw printing.
    'printer' => [
        'allowed_ports' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) (env('SAPORE_PRINTER_PORTS') ?: implode(',', range(9100, 9109))))
        ), fn (int $p) => $p >= 1 && $p <= 65535)),
        'allow_cgnat' => (bool) env('SAPORE_PRINTER_ALLOW_CGNAT', false), // 100.64.0.0/10 (mis. Tailscale)
    ],
];