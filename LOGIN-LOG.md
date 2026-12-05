# Log Login: panel pemantauan login semua user

## Pemasangan
Salin `app/`, `database/`, `resources/`, `tests/` ke proyek (gabungkan), lalu:

```bash
php artisan migrate
php artisan test --filter=LoginLogTest
php artisan test
php artisan optimize:clear   # di server: lalu php artisan config:cache
```
File lama yang tertimpa (tambalan kecil): `User`, `AppServiceProvider`, `AuthController` (API), `Access`.

## Isi
- **Pengaturan > Log Login** (Owner saja): satu tabel semua user dengan login terakhir, jalur (Panel web / Aplikasi kasir),
  IP, dan jumlah percobaan gagal 24 jam. Ada filter peran dan "pernah login", tombol **Riwayat** (30 kejadian terakhir per user),
  ringkasan di atas, serta daftar percobaan gagal terbaru termasuk email yang tidak terdaftar.
- Yang dicatat: login berhasil dan gagal dari panel web dan dari aplikasi kasir (API), lengkap dengan IP, user agent, nama perangkat.

## Catatan
- Login panel web ikut tercatat saat sesi dipulihkan lewat cookie "ingat saya", jadi satu orang bisa muncul beberapa kali per hari.
- Di server di belakang proxy/Cloudflare, IP yang tercatat benar hanya bila proxy tepercaya sudah diatur (`bootstrap/app.php`: `trustProxies`).
- Log tidak dihapus otomatis. Bila sudah ribuan baris, hapus yang lama: `LoginLog::where('created_at', '<', now()->subMonths(6))->delete()`.
