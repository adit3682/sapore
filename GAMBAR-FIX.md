# Foto menu tidak tampil

## Penyebab yang umum
1. `php artisan storage:link` belum dijalankan atau gagal. Di **Windows** perintah itu butuh hak administrator (atau Developer Mode), jadi sering gagal.
   Hosting tertentu juga melarang symlink. Tanpa tautan itu, `http://IP/storage/menu-images/...` menghasilkan 404.
2. `APP_URL` di `.env` berbeda dari alamat yang dipakai (mis. `http://localhost` padahal diakses lewat `http://192.168.1.10:8000`),
   sehingga alamat foto menunjuk ke "localhost" HP.

## Perbaikan di paket ini (tanpa `storage:link`)
- `routes/web.php`: rute cadangan `/storage/{path}` yang melayani foto dari `storage/app/public` bila symlink tidak ada. Dibatasi ke folder
  `menu-images` dan `package-images`, nama file sederhana (tidak bisa keluar folder). Bila symlink ada, server web tetap melayani file langsung.
- `config/filesystems.php`: alamat disk `public` menjadi relatif (`/storage`), sehingga thumbnail di admin benar di host/port mana pun.
- `Menu`/`Package`: alamat foto di API dan kasir web dibentuk dari host yang dipanggil klien (bukan dari APP_URL).

## Pemasangan
Salin ke proyek, lalu:
```bash
php artisan test --filter=MediaFallbackTest
php artisan optimize:clear      # di server: lalu config:cache dan route:cache
```
Tetap disarankan menjalankan `php artisan storage:link` bila bisa (lebih cepat); paket ini membuatnya tidak wajib.

## Cek cepat bila masih tidak tampil
1. Di web: Penjualan > Menu, apakah kolom Foto menampilkan gambar? Jika tidak, masalahnya di server (berkas tidak tersimpan atau tidak bisa dibuka).
2. Buka di browser HP: `http://IP-SERVER:PORT/storage/menu-images/<nama-file>` (nama file ada di database, kolom `menus.image_path`). Harus menampilkan gambar.
3. Buka `http://IP-SERVER:PORT/api/v1/catalog` (perlu token) atau tekan lama kartu menu di app: alamat foto yang dipakai app tampil di bawah layar.
