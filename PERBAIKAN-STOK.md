# Perbaikan stok

## Aturan baru
- Stok bahan berkurang saat order **disimpan** (bukan saat dibayar). Ubah order = selisihnya, batal = bahan kembali.
- Order lama yang masih Tersimpan dipotong saat dibayar atau saat isinya diubah.
- Porsi di Stok Menu Harian ikut menghitung order yang dibuat sebelum kuota diatur / sebelum baris dihapus.
- Kasir web: uang tunai kurang = order tidak disimpan.
- API: `POST /orders` yang pembayarannya gagal tetap menyimpan order (stok sudah berkurang). Aplikasi harus melanjutkan
  dengan `/pay` pada order itu, atau `/void`. Jangan membuat order baru.

## Pemasangan
1. Backup database dan file.
2. Salin isi folder `app/` dan `tests/` ke proyek (timpa).
3. `php artisan optimize:clear` lalu `php artisan config:cache`
4. `php artisan sapore:recount-porsi` (memperbaiki angka "Terpesan" hari ini dan seterusnya)

Tidak ada migrasi.
