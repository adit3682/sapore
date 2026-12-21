# Rekening & QRIS: tujuan pembayaran non-tunai di kasir

## Pemasangan
Salin ke proyek (gabungkan), lalu:
```bash
php artisan migrate
php artisan test --filter=PaymentAccountTest
php artisan optimize:clear      # di server: lalu config:cache dan route:cache
```
File bersama yang tertimpa (paket lain sudah memuat versi terbarunya): `Access`, `routes/api.php`, `routes/web.php`, `PosPage`, `pos.blade.php`.

## Cara memakai
1. Admin: **Pengaturan > Rekening & QRIS** > Tambah.
   - **QRIS**: pilih metode QRIS, isi nama (mis. "QRIS Toko"), **unggah gambar barcode** (wajib; unggah apa adanya agar tetap terbaca).
   - **Transfer bank**: isi nama bank, **nomor rekening**, dan **atas nama**; gambar QR bank bersifat opsional. Boleh banyak rekening (BCA, Mandiri, dst); atur urutannya dengan seret.
   - **Kartu (EDC)**: cukup nama dan catatan, mis. "Gesek di mesin EDC BCA".
   - **Tunai** tidak perlu diatur.
   - **Berlaku di**: semua cabang (bawaan untuk Owner) atau satu cabang tertentu (otomatis untuk Manager cabang).
2. Kasir web: begitu metode **QRIS / Kartu / Transfer** dipilih, di bawahnya tampil total yang harus dibayar, gambar barcode (klik untuk memperbesar),
   nomor rekening dengan tombol **Salin nomor**, atas nama, dan catatan. Tunai tidak menampilkan apa-apa.
3. Aplikasi kasir: lihat paket tambalan app (`sapore-kasir-rekening-qris-patch.zip`).
4. Bila metode QRIS/Transfer dipilih tetapi belum ada datanya, kasir melihat petunjuk "belum diatur".

## Catatan
- Gambar disajikan lewat `/storage/payment-images/...` (rute cadangan di `routes/web.php` bekerja tanpa `storage:link`).
- Hak akses: Owner penuh; Manager tambah dan ubah (cabangnya sendiri); Kasir hanya melihat lewat tampilan kasir.
- QRIS yang diunggah adalah QRIS statis: pelanggan memasukkan nominal sendiri, jadi kasir mencocokkan dengan **total** yang tampil di atas gambar.
