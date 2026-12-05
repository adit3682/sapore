# Stok Menu Harian + Gambar Produk

## Pemasangan
Salin `app/`, `database/`, `resources/`, `tests/` ke proyek (gabungkan), lalu:

```bash
php artisan migrate
php artisan storage:link        # sekali saja per server (tanpa ini foto tidak tampil)
php artisan test --filter=DailyStockTest
php artisan test
php artisan optimize:clear      # di server: lalu php artisan config:cache
```
Tambahkan `php artisan storage:link || true` di `deploy/deploy.sh` (sesudah `migrate`). Pastikan `APP_URL` di `.env` benar,
karena URL foto untuk aplikasi kasir dibentuk dari `APP_URL` + `/storage/...`.

File lama yang tertimpa (tambalan kecil): `OrderService`, `OrderReturnService`, `Menu`, `Package`, `Access`, `MenuResource`,
`PackageResource`, `PosPage` + `pos.blade.php`, `CatalogController`, `CatalogItemResource`.
`Access.php` di paket ini juga memuat baris `login_logs` dari paket Log Login, jadi urutan pemasangan kedua paket bebas.

## Gambar produk
- Menu dan Paket: kolom unggah foto (JPG/PNG maks. 2 MB, dipotong rasio 4:3, 800x600), tampil di tabel, kasir web, dan API.
- API katalog: tiap item punya `image_url` (null bila belum ada foto).

## Stok menu harian
- **Penjualan > Stok Menu Harian** (Owner, Manager, Chef bisa mengatur; Kasir hanya melihat): kuota per menu per cabang per tanggal.
  Tombol **Atur kuota menu** (membuat atau memperbarui), **Siapkan stok hari ini** (dari kuota harian default menu),
  **Salin dari hari lain**. Kolom: kuota, terpesan, sisa, status (Tersedia / Hampir habis / Habis).
- Di form Menu ada **Kuota harian default**: bila diisi, kuota itu dipakai otomatis tiap hari tanpa perlu menyiapkan.
  Menu tanpa baris kuota dan tanpa kuota default = tidak dibatasi.
- **Porsi dipesan saat order dibuat atau diubah** (bukan saat dibayar), supaya kasir berikutnya langsung melihat sisa yang benar.
  Order yang melebihi sisa ditolak ("Sapi BBQ hanya tersisa 1 porsi hari ini" / "sudah habis hari ini"), seluruh order batal tersimpan.
- Void mengembalikan porsi. Retur mode **restock** mengembalikan porsi; mode **waste** tidak. Paket memakai porsi menu isinya.
- Kasir web menampilkan foto, lencana "Sisa N" / "Habis", dan menolak menambah melebihi sisa untuk order baru.
- API katalog menyertakan `daily_stock` (kunci `menu-ID` / `package-ID`, hanya item yang dibatasi), selalu lengkap (bukan delta).

## Batasan yang perlu diketahui
- Order Open yang dibuat sebelum paket ini dipasang tidak punya pemesanan porsi (tidak dihitung).
- Order mengikuti tanggal pembuatannya: order Open dari kemarin yang diubah hari ini tetap memakai kuota kemarin.
- Kuota ditetapkan per cabang; ubah kuota ke angka di bawah yang sudah terpesan menghasilkan sisa 0 (tidak negatif).

## Catatan versi
Paket ini sudah menyertakan versi terbaru `OrderService`, `PosPage`, `pos.blade.php`, dan `Access` yang juga memuat perubahan paket
Manajemen Meja dan Log Login, sehingga ketiga paket aman dipasang dalam urutan apa pun.
