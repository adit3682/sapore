# API ubah order tersimpan (untuk "Simpan Order" di aplikasi kasir)

Salin ke proyek (gabungkan), lalu `php artisan test --filter=OrderUpdateApiTest` dan `php artisan optimize:clear`
(di server: lalu `php artisan route:cache`). Tidak ada migrasi.

`PUT /api/v1/orders/{uuid}` mengganti isi order yang masih **Open**: `items` (wajib), `order_type`, `table_label`, `dining_table_id`
(kunci ada dengan nilai null = lepas meja). Harga, pajak, dan service dihitung ulang server. Kuota porsi, aturan meja, dan item tambahan ke dapur
(mode "saat order dibuat") memakai logika yang sama dengan kasir web. Order yang sudah dibayar atau di-void: 422.

File bersama yang tertimpa: `OrderController` dan `routes/api.php` (paket Cetak Dapur dan Manajemen Meja memuat versi terbarunya juga).
