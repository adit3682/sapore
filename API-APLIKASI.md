# API untuk aplikasi (APK) kasir, waiters, dapur, dan bar

Semua endpoint di bawah `/api/v1`, memakai token Bearer dari `POST auth/login`. Akun yang wajib ganti sandi hanya bisa
memanggil `auth/*` sampai sandi diganti. Kesalahan aturan bisnis dibalas HTTP 422 dengan `{ "message": "..." }`.

## Login dan kemampuan akun
- `POST auth/login` {email, password, device_name} -> token + `user`.
- `GET auth/me` -> `user.abilities`:
  `pay`, `void`, `delete_order`, `delete_menu`, `delete_needs_password`, `kitchen_screen`,
  `kitchen_station` (`food` = Dapur, `drink` = Bar, `null` = boleh memilih stasiun). Pakai ini untuk menampilkan tombol.

## Peran dan layar yang disarankan
| Peran | Layar aplikasi | Catatan |
|---|---|---|
| Kasir | Pesan, Bayar, Riwayat | semua fitur order termasuk bayar |
| Waiters | Pesan, Riwayat, status "siap" | seperti kasir, tanpa bayar (403 pada `/pay`) |
| Dapur / Bar | Layar tiket | hanya `kitchen/*` (terkunci pada stasiunnya) |

## Katalog dan meja
- `GET catalog[?updated_since=ISO8601]` -> `data` (menu/paket), `daily_stock`, `server_time`, dan **`note_presets`**
  (pilihan cepat catatan item, mis. Panas / Dingin). Dengan `updated_since`, menu yang dihapus ikut muncul sebagai `is_active=false`.
- `GET tables`, `POST tables/{id}/release`.

## Order
- `POST orders` {uuid, order_type, table_label?, dining_table_id?, **customer_name?**, notes?, items:[{type,id,qty,**notes?**}], pay?}
  Idempoten per `uuid`. `pay` hanya untuk akun yang boleh membayar.
- `PUT orders/{uuid}` ubah item/header. Waiters hanya bisa mengubah order buatannya sendiri dan kasir tidak mengubah order
  buatan waiters (422).
- `GET orders[?status=&date=&kitchen_status=ready]` dan `GET orders/{uuid}`. Waiters melihat semua order cabangnya, sama seperti kasir.
  Setiap order memuat `tickets: [{station, status, changes}]` (status: new, preparing, ready, done, cancelled). Waiters
  memantau `kitchen_status=ready` untuk mengantar pesanan.
- `POST orders/{uuid}/pay`, `POST orders/{uuid}/void` {reason?} (wajib bila sudah dikerjakan dapur/bar), `POST orders/{uuid}/returns`.
- `POST orders/{uuid}/delete` {reason, password?} hapus ke Sampah. Kasir/Waiters wajib `password` (password hapus); order
  yang sudah dibayar hanya Owner/Manager.
- `POST menus/{id}/delete` {reason, password?} hapus menu ke Sampah (aturan password sama). Ditolak bila menu masih ada di
  order belum dibayar atau di paket.

## Layar Dapur / Bar
- `GET kitchen/tickets[?station=food|drink]` -> `{station, locked, tickets:[...]}`. Dapur/Bar terkunci pada stasiunnya
  (parameter diabaikan); Owner/Manager memilih stasiun. Tiket: `id, status, order{number, table_label, customer_name, taken_by}`,
  `lines[{name, note, qty, from}]`, `changes` (peringatan perubahan), `waiting_minutes`.
- `POST kitchen/tickets/{id}/{aksi}` aksi: `start`, `ready`, `served` (sudah diantar), `acknowledge` (perubahan dibaca),
  `close` (tutup tiket batal). 404 bila tiket bukan milik stasiun/cabang akun, 422 bila perpindahan status tidak berlaku.
- Muat ulang daftar tiap 5 detik. Tiket baru atau berubah ditandai `status=new` atau `changes != null`.
