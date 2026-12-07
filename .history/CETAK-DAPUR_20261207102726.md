# Cetak Dapur, Cetak Struk ke Printer Jaringan, dan Rekap Harian

## Pemasangan
Salin `app/`, `database/`, `resources/`, `routes/`, `tests/` ke proyek (gabungkan), lalu:

```bash
php artisan migrate
php artisan test --filter=KitchenPrintTest
php artisan test
php artisan optimize:clear      # di server: lalu config:cache dan route:cache
```
Syarat jaringan: **server web harus berada di jaringan yang sama dengan printer** (printer LAN, port 9100). Beri printer IP tetap.
Server tidak membutuhkan worker antrean: cetak dikirim setelah respons web terkirim.

File lama yang tertimpa (tambalan kecil): `OrderService`, `SettingsService`, `Category`, `CategoryResource`, `Access`, `ReceiptPage` + `receipt.blade.php`,
`ViewOrder`, `OrderController`, `routes/api.php`. Paket lain (Log Login, Stok Harian, Manajemen Meja) memuat versi file bersama yang sama; pasang paket ini
terakhir atau pakai ulang semua paket terbaru.

## Cara memakai
1. **Pengaturan > Printer**: daftarkan printer (cabang, nama, peran, IP, port 9100, lebar 58/80 mm). Tombol **Tes cetak** langsung mengirim uji.
   Peran: *Kasir* (struk dan rekap), *Dapur: makanan*, *Dapur: minuman*, *Dapur: gabungan*.
2. **Pengaturan > Kategori**: pada kategori menu isi **Stasiun dapur** (Makanan / Minuman). Kosong = makanan.
3. **Pengaturan > Cetak Dapur**: aktifkan, pilih **bentuk struk** (satu gabungan, atau dipisah makanan/minuman), **kapan dicetak**, jumlah salinan, catatan.
   - *Ikut tercetak saat kasir mencetak struk* (bawaan): tombol Cetak di web, Cetak ke printer kasir, dan aplikasi kasir yang mencetak struk ikut memicu dapur.
   - *Langsung saat order dibuat*: tambahan pesanan pada order yang sama dicetak sebagai **TAMBAHAN** (hanya item barunya).
   - *Hanya tombol*: tombol **Cetak ke Dapur** di halaman order.
4. **Penjualan > Antrean Cetak**: semua pekerjaan cetak beserta status (Menunggu, Tercetak, Gagal). Yang gagal bisa **Kirim ulang**; **Lihat** menampilkan isi struk.
5. **Penjualan > Rekap Harian**: ringkasan penjualan, retur, metode bayar, tunai di laci, menu terjual, stok menu harian. **Cetak (browser)** atau
   **Cetak ke printer kasir**.

## Aturan
- Mode dipisah: makanan ke printer makanan, minuman ke printer minuman. Bila peran yang diminta tidak ada, dipakai printer gabungan; bila tidak ada sama sekali,
  pekerjaan dicatat **Gagal** ("Belum ada printer aktif") dan bisa dikirim ulang setelah printer ditambahkan, tanpa mengganggu transaksi.
- Paket diurai menjadi menu isinya; tiap menu mengikuti stasiun kategorinya, ditulis di bawah "PAKET Nx Nama".
- Dapur tidak dicetak dua kali otomatis untuk order yang sama; cetak lagi lewat tombol manual ditandai **CETAK ULANG**.
- Struk kasir dan rekap memakai lebar kertas printer berperan Kasir; struk dapur memakai lebar printer tujuannya.
- API aplikasi kasir: `POST /api/v1/orders/{uuid}/print-kitchen?trigger=receipt` (setelah mencetak struk di HP; hanya mencetak bila pengaturannya
  "ikut tercetak saat struk dicetak" dan order belum ke dapur), tanpa parameter untuk tombol manual.

## Batasan
- Hanya printer jaringan (ESC/POS lewat TCP). Printer USB/Bluetooth di komputer kasir belum didukung untuk jalur server.
- Pengurangan atau pembatalan item pada order yang sudah dikirim ke dapur belum dicetak sebagai "BATAL".
- Karakter di luar ASCII (mis. É) disederhanakan pada struk (SAPORÉ tercetak SAPORE).
- Rekap menu terjual menghitung jumlah penjualan kotor (belum dikurangi retur).
