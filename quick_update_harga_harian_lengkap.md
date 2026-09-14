# Pengembangan Fitur: Quick Update Harga Harian

## Latar Belakang

Saat ini, proses pembaruan harga produk dilakukan melalui halaman
`admin/products.php`, di mana admin harus membuka dan mengedit setiap
produk satu per satu menggunakan modal formulir.

Metode tersebut kurang efisien, terutama untuk kategori produk dengan
harga yang sering berubah setiap hari seperti sayur, daging, ikan, dan
kebutuhan pasar lainnya. Jika terdapat sekitar 30--50 produk, admin
berpotensi lupa atau membutuhkan waktu terlalu lama hanya untuk
memperbarui harga.

------------------------------------------------------------------------

# Solusi yang Dikembangkan

Buat fitur baru bernama:

**Quick Update Harga Harian**\
atau\
**Update Harga Pasar Harian**

Fitur ini dibuat dalam halaman khusus yang memungkinkan admin
memperbarui banyak harga produk sekaligus dalam satu halaman.

------------------------------------------------------------------------

## 1. Halaman Update Harga Harian

Buat halaman khusus:

`admin/daily-price-update.php`

Tampilkan daftar seluruh produk aktif dalam bentuk tabel ringkas dan
mudah digunakan.

### Struktur Tabel

  -----------------------------------------------------------------------
  No        Produk     Harga Modal  Harga Modal   Harga Jual   Harga Jual
                          Saat Ini         Baru     Saat Ini         Baru
  --------- --------- ------------ ------------ ------------ ------------

  -----------------------------------------------------------------------

### Ketentuan

-   Hanya menampilkan produk dengan status aktif.
-   Produk dapat dikelompokkan berdasarkan kategori.
-   Kolom harga baru menggunakan input angka dengan format Rupiah.
-   Harga saat ini tetap ditampilkan sebagai referensi.
-   Admin dapat mengubah harga modal, harga jual, atau keduanya.
-   Produk yang tidak mengalami perubahan tidak wajib diisi ulang.
-   Sediakan fitur pencarian produk.
-   Sediakan filter berdasarkan kategori produk.

------------------------------------------------------------------------

## 2. Bulk / Batch Price Update

Tambahkan tombol utama:

**💾 Simpan Semua Harga**

Ketika tombol ditekan:

1.  Sistem melakukan validasi seluruh input harga.
2.  Sistem mendeteksi produk mana saja yang mengalami perubahan harga.
3.  Harga modal dan/atau harga jual diperbarui secara bersamaan.
4.  Sistem menyimpan riwayat perubahan harga.
5.  Sistem menampilkan notifikasi jumlah produk yang berhasil
    diperbarui.

### Contoh Notifikasi

> Berhasil memperbarui harga 24 produk.

Gunakan proses update yang aman dan efisien dengan **database
transaction** agar apabila terjadi kegagalan pada proses penyimpanan,
data tidak mengalami perubahan sebagian.

------------------------------------------------------------------------

## 3. Riwayat Update Harga

Buat sistem **Price Update History** untuk mencatat setiap perubahan
harga produk.

Buat halaman:

`admin/price-history.php`

### Data Riwayat

Setiap perubahan harga minimal menyimpan:

-   ID Produk
-   Nama Produk
-   Harga Modal Lama
-   Harga Modal Baru
-   Harga Jual Lama
-   Harga Jual Baru
-   Tanggal dan Jam Update
-   Admin yang melakukan update
-   ID Batch Update

### Tampilan Riwayat

Riwayat dapat ditampilkan dalam tabel dengan fitur:

-   Filter tanggal
-   Filter produk
-   Filter kategori
-   Filter admin
-   Pencarian
-   Detail perubahan harga
-   Pengelompokan berdasarkan batch update

### Contoh Batch

**Update Harga Pasar**

-   Tanggal: 7 September 2026
-   Admin: Administrator
-   Jumlah Produk: 24 Produk

Kemudian tampilkan daftar seluruh produk yang mengalami perubahan dalam
batch tersebut.

------------------------------------------------------------------------

## 4. Sistem Batch Update

Setiap kali admin menekan tombol **Simpan Semua Harga**, sistem membuat
satu identitas batch update.

### Contoh

`PRICE-20260907-001`

Tujuannya agar seluruh perubahan harga dalam satu proses dapat
dikelompokkan.

### Struktur Data yang Disarankan

#### Tabel `price_update_batches`

-   `id`
-   `batch_code`
-   `updated_by`
-   `total_products`
-   `created_at`

#### Tabel `price_histories`

-   `id`
-   `batch_id`
-   `product_id`
-   `old_cost_price`
-   `new_cost_price`
-   `old_selling_price`
-   `new_selling_price`
-   `created_at`

------------------------------------------------------------------------

## 5. Generate Broadcast WhatsApp

Tambahkan tombol:

**📱 Generate Broadcast WhatsApp**

Tombol ini akan menghasilkan daftar produk beserta harga terbaru yang
baru saja diperbarui.

Format broadcast harus otomatis mengambil data dari batch update
terakhir atau batch yang dipilih.

### Contoh Format Broadcast WhatsApp

📢 **UPDATE HARGA HARI INI**

Assalamu'alaikum,

Berikut update harga produk terbaru hari ini:

🥬 **Sayur & Bumbu**

• Brokoli\
Rp15.000

• Wortel\
Rp10.000

• Kentang\
Rp18.000

🥩 **Daging & Protein**

• Daging Sapi\
Rp125.000

• Ayam Fillet\
Rp45.000

📅 Update Harga: 7 September 2026

Harga dapat berubah mengikuti kondisi pasar.

Terima kasih 🙏

------------------------------------------------------------------------

## 6. Fitur Copy Broadcast

Setelah broadcast berhasil dibuat, tampilkan:

-   Preview pesan WhatsApp
-   Tombol **Copy Pesan**
-   Tombol **Copy dengan Format WhatsApp**
-   Informasi tanggal update
-   Jumlah produk dalam broadcast

Admin dapat langsung menyalin pesan dan mengirimkannya melalui WhatsApp
tanpa harus menyusun ulang daftar harga secara manual.

------------------------------------------------------------------------

## 7. Opsi Generate Broadcast

Sediakan beberapa pilihan sebelum generate.

### Pilihan Produk

-   Semua produk aktif
-   Hanya produk yang baru diperbarui
-   Berdasarkan kategori
-   Produk tertentu

### Pilihan Format

#### Format Ringkas

`Nama Produk - Harga`

#### Format Detail

``` text
Nama Produk
Harga: RpXX.XXX
```

#### Format Kategori

Produk dikelompokkan berdasarkan kategori.

------------------------------------------------------------------------

## 8. Dashboard Ringkasan

Tambahkan informasi singkat pada halaman Update Harga Harian:

-   Total Produk Aktif
-   Produk yang Diubah Hari Ini
-   Update Harga Terakhir
-   Admin Terakhir yang Melakukan Update
-   Jumlah Batch Update Hari Ini

### Contoh

-   📦 Total Produk Aktif: 52
-   🔄 Produk Diupdate Hari Ini: 24
-   🕒 Update Terakhir: 08:15
-   👤 Admin: Andi

------------------------------------------------------------------------

## 9. Tujuan Pengembangan

Fitur ini bertujuan untuk:

1.  Mempercepat proses update harga harian.
2.  Mengurangi risiko admin lupa memperbarui harga.
3.  Memungkinkan update puluhan produk dalam satu halaman.
4.  Menyediakan riwayat perubahan harga yang transparan.
5.  Memudahkan monitoring perubahan harga dari waktu ke waktu.
6.  Memudahkan pembuatan daftar harga untuk broadcast WhatsApp.
7.  Mengurangi pekerjaan manual dan duplikasi input.
8.  Menjaga konsistensi harga antara database, admin, dan informasi
    pelanggan.

------------------------------------------------------------------------

## 10. User Experience yang Diharapkan

Alur penggunaan:

``` text
Admin membuka Update Harga Harian
        ↓
Melihat seluruh produk aktif
        ↓
Mengubah harga modal dan/atau harga jual
        ↓
Klik Simpan Semua Harga
        ↓
Sistem membuat Batch Update
        ↓
Sistem menyimpan Riwayat Harga
        ↓
Admin klik Generate Broadcast WhatsApp
        ↓
Sistem membuat daftar harga terbaru
        ↓
Admin copy dan kirim ke WhatsApp
```

Prioritaskan tampilan yang cepat, sederhana, responsif, dan nyaman
digunakan untuk memperbarui sekitar 30--100 produk sekaligus tanpa perlu
membuka halaman edit produk satu per satu.

------------------------------------------------------------------------

# 11. Indikator Status dan Reminder Update Harga di Dashboard Admin

Tambahkan sistem **indikator status dan pengingat visual** pada
Dashboard Admin untuk memastikan admin melakukan pembaruan harga secara
rutin setiap hari.

Tujuannya adalah mencegah harga produk menjadi tidak актуal karena admin
lupa melakukan update harga sebelum transaksi dimulai.

## 11.1. Banner Reminder Pagi

Apabila pada hari berjalan belum terdapat aktivitas **Batch Price
Update**, sistem harus menampilkan banner peringatan pada Dashboard
Admin.

### Contoh Tampilan

> 🔔 **Peringatan Update Harga**
>
> Harga produk belum diperbarui hari ini.
>
> Terakhir diperbarui: **Kemarin, 17:30**
>
> Pastikan harga pasar sudah sesuai sebelum membuka transaksi hari ini.
>
> **\[Update Harga Sekarang\]**

Tombol **Update Harga Sekarang** langsung mengarahkan admin ke halaman:

`admin/daily-price-update.php`

------------------------------------------------------------------------

## 11.2. Indikator Status Harga Hari Ini

Tambahkan indikator status pada Dashboard Admin.

### 🔴 Status: Belum Update

Ditampilkan apabila belum ada Batch Update Harga pada hari berjalan.

Informasi yang ditampilkan:

-   Status: Belum Update
-   Update terakhir
-   Admin terakhir yang melakukan update
-   Jumlah produk pada update terakhir

### 🟢 Status: Sudah Update

Ditampilkan apabila sudah terdapat Batch Update Harga pada hari
berjalan.

Informasi yang ditampilkan:

-   Waktu update terakhir
-   Admin yang melakukan update
-   Jumlah produk yang diperbarui
-   Kode Batch Update

### Contoh

> 🟢 **Harga Sudah Diperbarui Hari Ini**
>
> Terakhir Update: 7 September 2026, 08:15
>
> Produk Diperbarui: 24 Produk
>
> Admin: Andi
>
> Batch: `PRICE-20260907-001`

------------------------------------------------------------------------

## 11.3. Status Berdasarkan Waktu

Sistem dapat menggunakan indikator waktu untuk memberikan status yang
lebih informatif.

### 🟢 Aman

Harga telah diperbarui hari ini.

### 🟡 Perlu Perhatian

Harga belum diperbarui, tetapi masih berada dalam jam operasional awal.

Contoh:

> Harga belum diperbarui hari ini. Silakan cek harga pasar sebelum
> memulai transaksi.

### 🔴 Mendesak

Harga belum diperbarui hingga melewati jam yang telah ditentukan.

Contoh:

> ⚠️ Harga produk belum diperbarui hari ini.
>
> Transaksi sudah berjalan, tetapi harga pasar belum dikonfirmasi.
>
> Segera lakukan pembaruan harga untuk menghindari kesalahan harga.

------------------------------------------------------------------------

## 11.4. Konfigurasi Jam Reminder

Sediakan pengaturan waktu reminder.

Contoh konfigurasi:

-   Jam mulai reminder: `06:00`
-   Jam status peringatan: `08:00`
-   Jam status mendesak: `10:00`

### Logika Sistem

``` text
Jika belum ada update harga hari ini:

06:00 – 07:59
→ Status: Perlu Update

08:00 – 09:59
→ Status: Peringatan

10:00 ke atas
→ Status: Mendesak

Jika sudah ada update harga hari ini:
→ Status: Harga Sudah Diperbarui
```

------------------------------------------------------------------------

## 11.5. Widget Dashboard Quick Price Status

Tambahkan widget khusus pada Dashboard Admin.

### Kondisi Belum Update

``` text
┌──────────────────────────────────────────┐
│ 🔔 STATUS HARGA HARI INI                 │
├──────────────────────────────────────────┤
│                                          │
│ 🔴 Belum Diperbarui                      │
│                                          │
│ Terakhir Update                          │
│ Kemarin, 17:30                           │
│                                          │
│ Pastikan harga pasar sudah sesuai        │
│ sebelum membuka transaksi hari ini.      │
│                                          │
│ [ Update Harga Sekarang ]                │
│                                          │
└──────────────────────────────────────────┘
```

### Kondisi Sudah Update

``` text
┌──────────────────────────────────────────┐
│ 🔔 STATUS HARGA HARI INI                 │
├──────────────────────────────────────────┤
│                                          │
│ 🟢 Harga Sudah Diperbarui                │
│                                          │
│ Update Terakhir                          │
│ Hari Ini, 08:15                          │
│                                          │
│ Produk Diperbarui: 24 Produk             │
│ Admin: Administrator                     │
│                                          │
│ [ Lihat Riwayat Update ]                 │
│                                          │
└──────────────────────────────────────────┘
```

------------------------------------------------------------------------

## 11.6. Logika Validasi Dashboard

Gunakan tabel `price_update_batches` untuk menentukan status update
harga.

### Logika

``` text
Cek apakah terdapat Batch Update
dengan tanggal hari ini.

Jika TIDAK ADA:
    Tampilkan Reminder Update Harga

Jika ADA:
    Tampilkan Status Harga Sudah Diperbarui
```

### Pseudocode

``` php
$todayUpdate = getLatestPriceUpdateToday();

if (!$todayUpdate) {
    $status = 'not_updated';
    $message = 'Harga produk belum diperbarui hari ini.';
} else {
    $status = 'updated';
    $message = 'Harga produk sudah diperbarui hari ini.';
}
```

------------------------------------------------------------------------

## 11.7. Prioritas Reminder

Banner reminder harga harus ditempatkan pada area yang mudah terlihat di
Dashboard Admin.

Prioritas tampilan:

1.  🔴 Peringatan Harga Belum Update
2.  🟡 Peringatan Stok Menipis
3.  🔴 Pesanan Baru
4.  📦 Ringkasan Produk
5.  📊 Statistik Penjualan

Hal ini karena kesalahan harga dapat langsung berdampak pada:

-   Keuntungan
-   Margin produk
-   Kesalahan transaksi
-   Kepercayaan pelanggan
-   Kerugian akibat perubahan harga pasar

------------------------------------------------------------------------

## 11.8. Tujuan Fitur Reminder

Fitur ini bertujuan untuk:

1.  Mengurangi risiko admin lupa memperbarui harga.
2.  Menjadikan update harga sebagai rutinitas operasional harian.
3.  Memberikan indikator yang jelas mengenai status harga.
4.  Mencegah transaksi menggunakan harga lama.
5.  Membantu menjaga margin keuntungan.
6.  Mempercepat akses ke halaman Update Harga Harian.
7.  Memberikan kontrol operasional yang lebih baik kepada admin.

------------------------------------------------------------------------

# 12. Ringkasan Implementasi

Fitur utama yang harus tersedia:

### Quick Update Harga

-   [x] Halaman Quick Update Harga Harian
-   [x] Bulk Update Harga Modal
-   [x] Bulk Update Harga Jual
-   [x] Database Transaction
-   [x] Batch Update
-   [x] Riwayat Perubahan Harga
-   [x] Filter dan Pencarian Produk

### WhatsApp Broadcast

-   [x] Generate Broadcast WhatsApp
-   [x] Preview Broadcast
-   [x] Copy Pesan WhatsApp
-   [x] Filter Produk untuk Broadcast
-   [x] Pilihan Format Broadcast
-   [x] Pengelompokan Produk Berdasarkan Kategori

### Dashboard Reminder

-   [x] Banner Reminder Update Harga
-   [x] Indikator Status Harga Hari Ini
-   [x] Informasi Update Terakhir
-   [x] Informasi Admin Terakhir
-   [x] Indikator Aman / Perhatian / Mendesak
-   [x] Konfigurasi Jam Reminder
-   [x] Tombol Update Harga Sekarang
-   [x] Widget Status Harga di Dashboard
-   [x] Integrasi dengan Batch Price Update
-   [x] Link ke Riwayat Update Harga

------------------------------------------------------------------------

# Prinsip Utama

> **Tidak cukup hanya menyediakan fitur update harga. Sistem juga harus
> membantu memastikan admin tidak lupa menggunakannya.**

Dashboard harus menjadi pusat kontrol operasional yang secara aktif
memberikan informasi penting kepada admin, bukan sekadar kumpulan angka
dan grafik yang terlihat sibuk tetapi tidak membantu pengambilan
keputusan.

Fitur ini harus memprioritaskan **kecepatan, kemudahan penggunaan,
keamanan data, konsistensi harga, dan pengurangan pekerjaan manual**.
