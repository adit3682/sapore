# Manajemen Meja

## Pemasangan
Salin `app/`, `database/`, `resources/`, `routes/`, `tests/` ke proyek (gabungkan), lalu:

```bash
php artisan migrate
php artisan test --filter=TableManagementTest
php artisan test
php artisan optimize:clear      # di server: lalu php artisan config:cache dan route:cache
```
Paket ini mengubah `routes/api.php` (rute `GET /api/v1/tables`). Bila rute Anda sudah diubah sendiri, tambahkan baris itu secara manual.
File lama yang tertimpa (tambalan kecil): `OrderService`, `Order`, `SettingsService`, `Access`, `BusinessSettings`, `PosPage` + `pos.blade.php`,
`StoreOrderRequest`, `OrderResource` (API), `routes/api.php`. Paket Stok Harian dan Log Login boleh dipasang lebih dulu; urutan bebas
untuk paket yang `Access.php`-nya sudah menyertakan semua izin (paket ini yang terbaru: pasang paling akhir).

## Cara memakai
1. **Penjualan > Meja**: tambah meja. Begitu ada meja aktif, manajemen meja **otomatis menyala** (kasir memilih meja dari daftar, tidak mengetik, dan status terisi/kosong berubah sendiri).
   Di **Pengaturan > Pengaturan Usaha > Manajemen meja** Anda bisa mematikannya dengan sadar, atau mengaktifkan "Dine In wajib memilih meja".
2. Isi daftar meja per cabang (nama, area, kapasitas, aktif) atau **Buat banyak meja** (mis. Meja 1 sampai Meja 20).
3. **Kasir**: untuk Dine In muncul pilihan meja (hanya yang kosong, plus meja order yang sedang dibuka). Take Away tidak memakai meja.
4. **Penjualan > Status Meja**: denah ringkas kosong/terisi, diperbarui otomatis tiap 15 detik. Klik meja terisi untuk melanjutkan ordernya,
   klik meja kosong untuk membuka kasir dengan meja itu sudah terpilih.

## Meja tetap terisi setelah dibayar
Tombol **Bayar** di kasir langsung melunasi order, jadi bila meja hanya dianggap terisi selama order belum dibayar, pelanggan yang bayar di depan
tidak pernah membuat meja terisi. Karena itu ada tiga keadaan:
- **Kosong** (hijau), **Menunggu bayar** (oranye: ada order belum dibayar), **Terisi** (kuning: sudah dibayar, pelanggan masih duduk).
- Meja Terisi kembali Kosong lewat tombol **Kosongkan** (papan Status Meja, daftar Meja, dan app kasir), atau otomatis N menit setelah dibayar.
- Pengaturan di **Pengaturan Usaha > Manajemen meja > Meja kosong kembali**: *Tetap terisi sampai dikosongkan* (bawaan) atau *Kosong otomatis begitu order dibayar*
  (untuk restoran yang membayar di belakang), serta *Kosongkan otomatis setelah N menit* (0 = hanya manual).
- Meja Terisi tetap bisa dipilih untuk **tambah pesanan**; meja Menunggu bayar tidak. Meja dengan order belum dibayar tidak bisa dikosongkan (bayar atau void dulu).
- Void tidak pernah menahan meja. Aksi Kosongkan dibatasi oleh hak akses (Owner, Manager, Kasir).
- Pasang migrasi baru: `php artisan migrate` (menambah `orders.table_released_at`).

## Aturan
- Satu meja hanya boleh punya satu order Open. Meja kosong lagi saat order dibayar atau di-void; menambah pesanan = ubah order yang sama.
- Pindah meja: ubah pilihan meja pada order tersimpan, lalu simpan.
- Nama meja disalin ke `table_label`, jadi struk, riwayat, dan laporan lama tetap benar walau meja kemudian diganti nama atau dihapus.
- Meja nonaktif tidak muncul di kasir. Menghapus meja tidak menghapus order lama (kolom meja di order menjadi kosong, `table_label` tetap).
- API: `GET /api/v1/tables` mengembalikan `enabled`, `required`, dan daftar meja (`occupied`, `order_number`); `POST /api/v1/orders`
  menerima `dining_table_id`. Bila meja dipakai order lain: 422 "Meja X sedang dipakai order ORD-...".

## Batasan
- Belum ada reservasi, gabung/pisah bagian pesanan antar meja, atau denah visual yang bisa digeser.
- Kolom **Tersedia** di daftar Meja hanya untuk menutup meja (rusak/renovasi), bukan status terisi. Status **terisi/kosong** otomatis dan diperbarui tiap 10 detik.
- Meja tidak otomatis "kotor/perlu dibersihkan" setelah dibayar; langsung dianggap kosong.
