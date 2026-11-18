# Dokumen Desain Sistem: Kamart (Business Center POS)

- **Nama Proyek**: Kamart (Business Center POS)
- **Konteks**: Sistem Informasi Kasir (POS) dan Manajemen Stok Barang untuk fasilitas Teaching Factory (TEFA) sekolah (dikembangkan tim RPL, dioperasikan jurusan BDP)
- **Tanggal**: 19 November 2026
- **Status**: Menunggu Persetujuan Desain
- **Acuan Utama**: [PRD_Business_Center_POS.docx](../../../PRD_Business_Center_POS.docx)

---

## 1. Konteks, Tujuan, dan Alasan (Intent & The Why)

Bisnis Center TEFA sekolah sebelumnya mengelola penjualan dan stok secara manual atau terpisah, yang rentan terhadap antrean lambat, kesalahan hitung kembalian, selisih stok yang sulit ditelusuri, dan rekap laporan yang memakan waktu.

**Kamart** dibangun sebagai aplikasi web responsif sekaligus **Progressive Web App (PWA)** untuk satu lokasi toko guna mendigitalisasi operasional harian kasir dan admin toko dengan prinsip:

1. **Integritas stok mutlak**: Stok tidak boleh berkurang sebelum pembayaran dikonfirmasi lunas, dan transaksi bersamaan tidak boleh menyebabkan stok negatif atau *overselling*.
2. **Alur kasir seragam (Pending-to-Paid)**: Mendukung pembayaran Tunai maupun QRIS statis sekolah secara konsisten tanpa ketergantungan pada *payment gateway* berbayar di versi 1.0.
3. **Siap pakai di perangkat nyata toko**: Mendukung cetak struk thermal otomatis saat transaksi lunas (dengan deteksi koneksi perangkat printer dan kustomisasi isi struk), berjalan di desktop, laptop, tablet, maupun HP, serta dapat diinstal sebagai aplikasi PWA.

---

## 2. Target, Non-Target, dan Anti-Target

### 2.1 Target (Goals)
- Operasional **satu lokasi toko (Kamart)** dengan dua peran: **Admin** dan **Kasir**, di mana **Admin juga memiliki akses ke layar POS**.
- Modul **Shift Kasir (`cash_shifts`) aktif** untuk pencatatan modal kas awal dan rekonsiliasi kas fisik vs kas sistem saat tutup shift.
- Alur checkout dua tahap: tombol **Bayar** di POS langsung menyimpan transaksi dengan status `pending` (tanpa memotong stok). Konfirmasi pelunasan Tunai atau QRIS memotong stok secara atomik di PostgreSQL, mencatat `stock_movements`, dan mengubah status menjadi `completed` / `paid`.
- Fitur **Cetak Struk Thermal Otomatis** saat status pembayaran berubah menjadi `paid`, dilengkapi tombol aktif/nonaktif auto-print di Pengaturan Toko, indikator status koneksi printer secara real-time, dukungan berbagai printer thermal (WebUSB, Web Serial, Web Bluetooth ESC/POS, serta dialog cetak browser CSS thermal sebagai fallback), dan kustomisasi isi struk (logo on/off, judul struk, alamat & telepon, ukuran kertas 58mm/80mm, ucapan penutup, serta pratinjau langsung).
- Manajemen kategori & produk (produk yang pernah masuk transaksi dinonaktifkan dengan `is_active = false`, tidak dihapus permanen), manajemen stok masuk/keluar/penyesuaian dengan alasan wajib, pembatalan transaksi berjejak audit (pengembalian stok tepat satu kali), riwayat aktivitas, dan laporan penjualan/persediaan dengan ekspor **PDF** dan **Excel** serta cetak.
- Aplikasi **PWA** yang dapat diinstal di desktop, laptop, dan HP dengan antarmuka **Clean Retail Light** berbasis Tailwind CSS dan warna utama `#0072CE`.
- Memenuhi seluruh aturan bisnis `BR-01` hingga `BR-13` dan seluruh skenario uji `TC-01` hingga `TC-16` dari PRD.

### 2.2 Non-Target (Di luar v1.0)
- Manajemen banyak cabang atau banyak gudang.
- Aplikasi native Android/iOS (digantikan oleh Web Responsif + PWA).
- Integrasi otomatis QRIS dinamis melalui *payment gateway* (Midtrans/Xendit) dan webhook eksternal.
- Manajemen utang pelanggan, program loyalitas/poin, integrasi akuntansi penuh, dan pemesanan otomatis ke supplier.
- Fitur barcode scanner perangkat keras khusus atau stok opname terjadwal otomatis (walau pencarian kode produk manual/ketik tetap mendukung kode SKU/barcode).

### 2.3 Anti-Target (Kondisi Gagal)
- Stok berkurang saat transaksi masih `pending` atau menjadi negatif saat dua kasir menjual barang tersisa secara bersamaan (`TC-16`).
- Pembatalan berulang mengembalikan stok lebih dari satu kali (`TC-12`).
- Kasir dapat membuka rute, data, atau laporan khusus Admin (`TC-03`, `TC-15`).
- Cetak struk gagal diam-diam tanpa pemberitahuan saat printer belum terhubung.
- Tampilan POS atau tabel terpotong dan memicu *horizontal overflow* di layar HP.

---

## 3. Batasan & Ketentuan Teknis (Constraints)

| Aspek | Ketentuan |
|---|---|
| **Backend** | Laravel 12 (PHP 8.5) |
| **Database** | PostgreSQL (wajib transaksi ACID & *row locking* `SELECT ... FOR UPDATE`) |
| **Frontend & Styling** | Blade Templates + **Tailwind CSS** + Alpine.js + Vite |
| **Lingkungan Akses** | Berjalan di **`localhost`** untuk operasional saat ini (*Secure Context* browser penuh untuk PWA & Web API printer; siap ditingkatkan ke HTTPS jika suatu saat diakses via domain/LAN) |
| **PWA** | Web App Manifest (`manifest.webmanifest`) + Service Worker (`sw.js`) + ikon aplikasi |
| **Printer Thermal** | Multi-mode: WebUSB & Web Serial (ESC/POS), Web Bluetooth (BLE GATT) + RawBT Android Intent (Bluetooth Classic SPP), dan fallback CSS Thermal `window.print()` (Driver OS) |
| **Bahasa Antarmuka** | Bahasa Indonesia (sesuai pengguna operasional BDP & tim RPL) |
| **Quality Gate UI** | Audit `antislop` dijalankan dalam mode **AFTER** (audit setelah proyek selesai dibangun) |
| **Keamanan** | Password hashing (Bcrypt/Argon2), proteksi CSRF, validasi ulang harga & total di server, pembatasan akses per role di middleware & controller/policy |

---

## 4. Pendekatan Arsitektur (Approaches)

Tiga pendekatan arsitektur telah dipertimbangkan bersama pengguna:

1. **Pendekatan 1: Laravel Monolith + Blade + Alpine.js + Modul WebThermal ESC/POS + PWA (DIPILIH)**
   - **Cara kerja**: Seluruh routing, autentikasi, validasi bisnis, dan halaman admin dirender oleh Laravel Blade dengan Tailwind CSS. Layar POS interaktif, keranjang belanja, modal pembayaran Tunai/QRIS, kustomisasi *live preview* struk, dan komunikasi printer thermal (WebUSB/WebSerial/WebBluetooth ESC/POS) dikelola oleh Alpine.js dan modul JS khusus yang memanggil endpoint JSON Laravel.
   - **Trade-off**: Keranjang POS sangat responsif tanpa jeda jaringan di setiap klik tambah/ubah jumlah barang, struktur proyek rapi untuk pemeliharaan tim RPL sesuai arsitektur *three-tier* PRD, dan tidak membutuhkan toolchain SPA terpisah.
2. **Pendekatan 2: Laravel + Livewire 3 + Tailwind CSS**
   - **Cara kerja**: Interaksi keranjang dan modal diproses di server melalui komponen Livewire.
   - **Trade-off**: Setiap aksi tambah/kurang item keranjang memicu *round-trip* HTTP ke server sehingga terasa kurang instan di jaringan lokal sekolah yang padat, serta tetap membutuhkan JavaScript terpisah untuk WebUSB/WebBluetooth printer.
3. **Pendekatan 3: Laravel API + Inertia.js (Vue/React SPA) + Tailwind CSS**
   - **Cara kerja**: Pemisahan penuh backend Laravel dengan SPA React/Vue.
   - **Trade-off**: Menambah kompleksitas *state management*, build, dan sinkronisasi dua ekosistem untuk lingkup satu toko TEFA.

---

## 5. Rancangan Teknis Terperinci

### 5.1 Identitas Visual & Tema Antarmuka (Keputusan Pengguna)
- **Nama Toko & Aplikasi**: **Kamart** (dengan keterangan operasional *Business Center POS*).
- **Logo**: Menggunakan logo vektor (SVG) ikon toko/keranjang ritel Kamart sebagai bawaan awal, serta dapat diganti oleh Admin dengan mengunggah berkas gambar logo di menu **Pengaturan Toko**.
- **Tema**: **Clean Retail Light** berbasis Tailwind CSS:
  - Latar utama halaman: `slate-50` (`#F8FAFC`), permukaan kartu/panel: putih (`#FFFFFF`) dengan batas halus `slate-200`.
  - Teks utama: `slate-900` (`#0F172A`), teks sekunder: `slate-600` (`#475569`) untuk menjaga kontras keterbacaan minimal WCAG AA.
  - Warna merek & aksi utama: **Biru `#0072CE`** (hover `#005BA6`, surface lembut `#EFF6FF`).
  - Warna semantik status: Hijau (`#16A34A`) untuk status lunas/stok aman, Kuning-Amber (`#D97706`) untuk status `pending`/peringatan stok menipis, Merah (`#DC2626`) untuk status `cancelled`/stok habis/error.

### 5.2 Skema Database PostgreSQL (10 Tabel Inti)

Selain tabel bawaan Laravel (`migrations`, `sessions`, `cache`, `jobs`), skema utama menggunakan **PostgreSQL** dengan `BIGSERIAL` / `id()` primary key, foreign key eksplisit, indeks pencarian, dan `CHECK` constraint (pengganti ENUM MySQL agar migrasi PostgreSQL fleksibel dan bersih).

1. **`users`**
   - `id` (PK), `name` (VARCHAR 100), `username` (VARCHAR 50, UNIQUE), `password` (VARCHAR 255), `role` (VARCHAR 20, CHECK `role IN ('admin','kasir')`), `is_active` (BOOLEAN default `true`), `remember_token`, `created_at`, `updated_at`.
   - Aturan: Akun `admin` terakhir yang berstatus `is_active = true` tidak dapat dinonaktifkan atau diubah rolenya menjadi `kasir` (`FR-09`).

2. **`categories`**
   - `id` (PK), `name` (VARCHAR 100, UNIQUE), `description` (TEXT nullable), `created_at`, `updated_at`.
   - Aturan: Kategori yang masih memiliki produk tidak dapat dihapus paksa (harus pindahkan atau kosongkan produknya terlebih dahulu, atau tampilkan pesan penolakan yang jelas).

3. **`products`**
   - `id` (PK), `category_id` (FK -> `categories.id`, restrict on delete), `code` (VARCHAR 30, UNIQUE), `name` (VARCHAR 150, indexed), `image` (VARCHAR 255 nullable, path berkas foto produk di storage `public/products`), `purchase_price` (DECIMAL 12,2, CHECK >= 0), `selling_price` (DECIMAL 12,2, CHECK >= 0), `stock` (INTEGER, CHECK >= 0), `min_stock` (INTEGER, CHECK >= 0), `unit` (VARCHAR 20), `is_active` (BOOLEAN default `true`), `created_at`, `updated_at`.
   - Aturan (`FR-03`, `BR-04`): Produk yang sudah pernah direferensikan di `sale_items` atau `stock_movements` tidak dihapus permanen; penghapusan diarahkan ke nonaktif (`is_active = false`). Peringatan stok menipis aktif jika `stock <= min_stock` dan `is_active = true` (`TC-13`).
   - Aturan Gambar Produk (Keputusan Pengguna): Unggah gambar produk bersifat **opsional** (`jpg`, `jpeg`, `png`, `webp`, maks 2MB). Jika tidak diunggah, kartu produk di katalog POS dan daftar produk menampilkan placeholder visual yang bersih (ikon kategori/inisial produk). Admin dapat mengganti atau menghapus gambar produk saat mengedit barang.

4. **`cash_shifts`**
   - `id` (PK), `user_id` (FK -> `users.id`), `opening_cash` (DECIMAL 12,2, CHECK >= 0), `closing_cash` (DECIMAL 12,2 nullable, CHECK >= 0), `expected_cash` (DECIMAL 12,2 nullable), `difference` (DECIMAL 12,2 nullable), `opened_at` (TIMESTAMP), `closed_at` (TIMESTAMP nullable), `status` (VARCHAR 20, CHECK `status IN ('open','closed')`), `notes` (TEXT nullable), `created_at`, `updated_at`.
   - Indeks unik parsial (PostgreSQL partial unique index): satu `user_id` hanya boleh memiliki maksimal 1 baris dengan `status = 'open'` pada satu waktu.

5. **`sales`**
   - `id` (PK), `invoice_number` (VARCHAR 50, UNIQUE), `user_id` (FK -> `users.id`), `cash_shift_id` (FK nullable -> `cash_shifts.id`), `transaction_date` (TIMESTAMP), `total_amount` (DECIMAL 12,2, CHECK >= 0), `status` (VARCHAR 20, CHECK `status IN ('pending','completed','cancelled')`), `cancelled_by` (FK nullable -> `users.id`), `cancelled_at` (TIMESTAMP nullable), `cancellation_reason` (TEXT nullable), `created_at`, `updated_at`.
   - Indeks pada `(status, transaction_date)` dan `user_id`.

6. **`sale_items`**
   - `id` (PK), `sale_id` (FK -> `sales.id`, cascade on delete), `product_id` (FK -> `products.id`), `product_name` (VARCHAR 150, snapshot nama saat transaksi), `price` (DECIMAL 12,2, snapshot harga jual saat transaksi), `quantity` (INTEGER, CHECK > 0), `subtotal` (DECIMAL 12,2), `created_at`, `updated_at`.

7. **`payments`**
   - `id` (PK), `sale_id` (FK UNIQUE -> `sales.id`, cascade on delete), `method` (VARCHAR 20, CHECK `method IN ('cash','qris')`), `amount_paid` (DECIMAL 12,2, CHECK >= 0), `change_amount` (DECIMAL 12,2, CHECK >= 0), `payment_status` (VARCHAR 20, CHECK `payment_status IN ('pending','paid','failed','refunded')`), `reference_number` (VARCHAR 100 nullable), `paid_at` (TIMESTAMP nullable), `created_at`, `updated_at`.

8. **`stock_movements`**
   - `id` (PK), `product_id` (FK -> `products.id`), `user_id` (FK -> `users.id`), `type` (VARCHAR 30, CHECK `type IN ('in','out','adjustment','sale','cancellation')`), `quantity` (INTEGER, selisih absolut atau bertanda yang terdokumentasi konsisten: `quantity > 0` untuk besar perubahan, disertai `stock_before` dan `stock_after`), `stock_before` (INTEGER), `stock_after` (INTEGER), `reference_type` (VARCHAR 50 nullable, misal `'sale'`), `reference_id` (BIGINT nullable), `reason` (VARCHAR 100 nullable), `description` (TEXT nullable), `created_at` (TIMESTAMP).

9. **`activity_logs`**
   - `id` (PK), `user_id` (FK -> `users.id`), `activity` (VARCHAR 100), `description` (TEXT), `ip_address` (VARCHAR 45 nullable), `created_at` (TIMESTAMP).

10. **`store_settings`**
    - `id` (PK), `store_name` (VARCHAR 150, default `'Kamart'`), `address` (TEXT nullable), `phone` (VARCHAR 30 nullable), `logo` (VARCHAR 255 nullable), `qris_image` (VARCHAR 255 nullable), `receipt_title` (VARCHAR 150, default `'KAMART - BUSINESS CENTER'`), `receipt_footer` (TEXT, default `'Terima kasih telah berbelanja di Kamart.'`), `show_logo_on_receipt` (BOOLEAN default `true`), `auto_print_receipt` (BOOLEAN default `true`), `receipt_paper_size` (VARCHAR 10, CHECK `receipt_paper_size IN ('58mm','80mm')`, default `'58mm'`), `updated_at` (TIMESTAMP), `created_at` (TIMESTAMP).

### 5.3 Alur Operasional & Aturan Transaksi

#### A. Shift Kasir (`FR-10`)
1. Ketika **Kasir** atau **Admin** masuk ke layar POS dan belum memiliki baris `cash_shifts` berstatus `open`, layar menampilkan modal **Buka Shift Kasir** untuk memasukkan `opening_cash` (minimal `Rp 0`, catatan opsional).
2. Setelah shift terbuka, setiap transaksi POS yang dibuat terikat ke `cash_shift_id` milik shift aktif tersebut.
3. Di menu **Shift Kasir** (atau tombol Tutup Shift di header POS), pengguna melihat ringkasan shift: modal awal, total transaksi tunai lunas (`completed` + `cash` + `paid`), total transaksi QRIS lunas, serta daftar transaksi `pending` yang masih terbuka.
4. **Kebijakan Tutup Shift Wajib Bersih (Keputusan Pengguna)**:
   - Penutupan shift **ditolak secara ketat (*hard-blocked*)** oleh backend selama masih terdapat transaksi berstatus `pending` yang terikat pada shift tersebut.
   - Antarmuka menampilkan daftar transaksi `pending` yang tersisa agar kasir dapat melunasinya atau membatalkannya satu per satu, sekaligus menyediakan tombol praktis **"Batalkan Semua Transaksi Pending & Tutup Shift"**. Aksi tersebut berjalan dalam satu transaksi database: membatalkan semua transaksi `pending` pada shift terkait dengan alasan `"Dibatalkan saat penutupan shift"`, lalu menghitung kas akhir dan menutup shift. Dengan aturan ini, tidak pernah ada transaksi `pending` yang menggantung lintas shift atau lintas hari.
   - `expected_cash = opening_cash + SUM(total_amount seluruh transaksi sales pada shift ini dengan status='completed' dan payment.method='cash' dan payment.payment_status='paid')`. (Catatan: menggunakan `total_amount` setara dengan `amount_paid - change_amount` sehingga uang kembalian tidak ikut terhitung sebagai kas laci).
   - Pengguna menginput `closing_cash` (uang fisik di laci), sistem menghitung `difference = closing_cash - expected_cash`, mengubah status menjadi `closed`, mencatat `closed_at`, dan menyimpan `activity_logs`.
5. **Konfirmasi Lintas Pengguna oleh Admin (Keputusan Teknis Builder)**:
   - Selain Kasir pemilik transaksi, **Admin** juga dapat mengonfirmasi pelunasan atau membatalkan transaksi `pending` milik Kasir (misalnya melalui halaman Detail/Riwayat Transaksi untuk mengecek mutasi QRIS di perangkat Admin) tanpa Admin harus membuka shift sendiri. Untuk pembayaran tunai pada skenario tersebut, nominalnya tetap diatribusikan ke `cash_shift_id` tempat transaksi tersebut dibuat (yang dijamin masih `open` oleh aturan wajib bersih di atas).

#### B. Alur Checkout POS: Klik Bayar -> Pending -> Konfirmasi Lunas -> Auto-Print
1. **Tahap 1: Penyusunan Keranjang (Di Client / Alpine.js)**
   - Kasir mencari produk berdasarkan nama atau kode (`products.is_active = true`), memfilter per kategori, lalu menambahkan ke keranjang.
   - Stok belum berubah. Tampilan memperlihatkan peringatan jika jumlah melebihi stok tersedia saat ini.
2. **Tahap 2: Klik Tombol "Bayar" -> Buat Transaksi `pending`**
   - Request `POST /pos/checkout` dikirim dengan daftar `items: [{ product_id, quantity }]` dan metode awal pilihan kasir (`cash` atau `qris`).
   - Backend memvalidasi: shift kasir aktif tersedia, `items` tidak kosong, semua `quantity > 0`, semua produk berstatus `is_active = true`, dan `products.stock >= quantity`. (Harga selalu diambil dari `products.selling_price` di server, bukan dari payload client, sesuai `BR-12` dan prinsip `9.1`).
   - Dalam transaksi DB, sistem membuat:
     - `sales` (`invoice_number` unik, `status = 'pending'`, `total_amount` dihitung server)
     - `sale_items` (menyimpan snapshot `product_name`, `price`, `quantity`, `subtotal`)
     - `payments` (`method`, `amount_paid = 0`, `change_amount = 0`, `payment_status = 'pending'`)
   - **Stok produk TIDAK dipotong pada tahap ini** (`BR-05`, `TC-09`).
   - Respons mengembalikan detail invoice `pending`, lalu UI langsung membuka **Panel/Modal Pembayaran** untuk invoice tersebut (serta menambahkannya ke daftar **Antrean Pending** di POS bila kasir ingin menunda pembayaran QRIS dan melayani pembeli berikutnya).
3. **Tahap 3: Konfirmasi Pembayaran (`POST /pos/sales/{sale}/confirm-payment`)**
   - Kasir memilih/memastikan metode (`cash` atau `qris`):
     - **Jika `cash`**: Input `amount_paid`. Ditolak jika `amount_paid < sales.total_amount` (`TC-07`). Sistem menghitung `change_amount = amount_paid - sales.total_amount`.
     - **Jika `qris`**: Menampilkan gambar `qris_image` milik toko (dari `store_settings`, atau peringatan jelas jika Admin belum mengunggah gambar QRIS) dan total tagihan. Opsional mengisi `reference_number` (ID/RRN mutasi merchant). Kasir menekan tombol **Konfirmasi Dana Masuk (Lunas)** hanya setelah mengecek aplikasi merchant resmi.
   - **Eksekusi Atomik & Anti-Overselling (`TC-16`, `BR-13`)**:
     - Seluruh konfirmasi dibungkus `DB::transaction()`.
     - Kunci baris `sales` (`SELECT ... FOR UPDATE`) dan pastikan `sales.status === 'pending'` (jika sudah `completed`/`cancelled`, tolak).
     - Ambil semua `sale_items` beserta `product_id`, urutkan `product_id` secara menaik (mencegah deadlock PostgreSQL), lalu kunci baris `products` dengan `lockForUpdate()`.
     - Validasi ulang untuk setiap item: produk masih aktif dan `product.stock >= item.quantity`. Jika ada item yang stoknya kalah cepat oleh kasir lain (`TC-16`), transaksi dibatalkan (rollback) dan mengembalikan error informatif nama produk & sisa stok terkini (transaksi tetap aman di status `pending`, tidak ada stok negatif).
     - Kurangi `products.stock -= item.quantity`, simpan baris `stock_movements` (`type = 'sale'`, `quantity = item.quantity`, `stock_before`, `stock_after`, `reference_type = 'sale'`, `reference_id = sale.id`).
     - Update `payments`: `method`, `amount_paid`, `change_amount`, `payment_status = 'paid'`, `reference_number`, `paid_at = now()`.
     - Update `sales`: `status = 'completed'`.
     - Catat `activity_logs` (`sale_completed`).
   - Respons JSON mengembalikan data struk lengkap (toko, pengaturan struk, invoice, item, pembayaran) -> memicu modul **Auto-Print Struk** di frontend jika `auto_print_receipt` aktif.

#### C. Pembatalan Transaksi (`FR-07`, `BR-11`, `TC-12`)
- **Membatalkan Transaksi `pending`**:
  - Dapat dilakukan oleh Kasir pemilik transaksi tersebut atau Admin melalui tombol **Batalkan Pesanan Pending** (wajib alasan singkat).
  - Mengubah `sales.status = 'cancelled'`, `payments.payment_status = 'failed'`, menyimpan `cancelled_by`, `cancelled_at`, `cancellation_reason`, dan mencatat `activity_logs`. Tidak ada pengembalian stok karena stok belum pernah dipotong.
- **Membatalkan Transaksi `completed` (`paid`)**:
  - **Hanya dapat dilakukan oleh Admin** (Kasir ditolak oleh middleware & policy).
  - Wajib mengisi `cancellation_reason`.
  - Dalam `DB::transaction()`: kunci baris `sales` (`FOR UPDATE`), pastikan `sales.status === 'completed'` (jika sudah `cancelled`, tolak agar tidak pernah mengembalikan stok dua kali `TC-12`).
  - Kunci seluruh `products` terkait secara terurut (`ORDER BY product_id`), tambahkan kembali `products.stock += item.quantity`, catat `stock_movements` (`type = 'cancellation'`, `stock_before`, `stock_after`, `reference_id = sale.id`, `reason = cancellation_reason`).
  - Ubah `sales.status = 'cancelled'`, `payments.payment_status = 'refunded'`, isi `cancelled_by`, `cancelled_at`, `cancellation_reason`, dan catat `activity_logs`.
- **Kebijakan Pembatalan Setelah Shift Ditutup (Keputusan Teknis Builder)**:
  - Rekaman `cash_shifts` yang berstatus `closed` bersifat **beku (*immutable*)** sebagai arsip audit laci kas yang telah diserahterimakan.
  - Apabila Admin membatalkan transaksi tunai `completed` yang berasal dari shift yang sudah `closed` (misal koreksi keesokan hari), pengembalian stok tetap diproses satu kali dan status transaksi berubah menjadi `cancelled` / `refunded`, namun nilai historis `expected_cash` dan `difference` pada baris `cash_shifts` yang sudah ditutup tidak diubah secara retroaktif. Sistem mencatatnya di `activity_logs` sebagai pengembalian dana pasca-shift (ditangani di luar laci kasir aktif).

#### D. Manajemen Stok Manual (`FR-06`)
- Hanya **Admin**:
  - **Barang Masuk (`in`)**: Menambah stok (`stock_after = stock_before + qty`), keterangan/pemasok opsional, catat `stock_movements`.
  - **Barang Keluar (`out`)**: Wajib memilih/mengisi alasan (`rusak`, `hilang`, `kedaluwarsa`, `kebutuhan internal`, atau lainnya) dan keterangan. Validasi `stock_before - qty >= 0` (`BR-04`). Catat `stock_movements`.
  - **Penyesuaian Stok (`adjustment`)**: Menginput stok fisik aktual (atau selisih yang langsung divalidasi menjadi `stock_after >= 0`) dengan alasan wajib. Sistem mencatat `stock_before`, `stock_after`, `quantity = abs(stock_after - stock_before)` serta keterangan arah penyesuaian dan `activity_logs`.

#### E. Laporan & Ekspor (`FR-08`)
- Hanya **Admin** (`TC-15`).
- Filter periode: Hari Ini, Minggu Ini, Bulan Ini, atau Rentang Tanggal kustom (`start_date` s/d `end_date`), ditambah filter **Kasir** (`user_id`) dan **Metode Pembayaran** (`cash` / `qris`).
- **Atribusi Tanggal Laporan (Keputusan Teknis Builder)**: Laporan penjualan memfilter dan mengelompokkan transaksi lunas (`status = 'completed'`) berdasarkan waktu pelunasan (`payments.paid_at`), sedangkan halaman Riwayat Transaksi menampilkan waktu pembuatan invoice (`sales.transaction_date`) sekaligus waktu pelunasan (`payments.paid_at`).
- Metrik & data yang ditampilkan (hanya menghitung transaksi `status = 'completed'` untuk omzet bersih, serta menampilkan jumlah/nilai transaksi `pending` dan `cancelled` secara terpisah agar transparan):
  - Total omzet penjualan, jumlah transaksi selesai, rata-rata nilai transaksi, rincian Tunai vs QRIS, estimasi laba kotor (`SUM((sale_items.price - products.purchase_price) * quantity)` sebagai metrik ringkasan laporan Admin).
  - Daftar produk terlaris (kuantitas & omzet) pada periode terpilih.
  - Ringkasan status persediaan (stok aman, stok menipis `<= min_stock`, stok habis `0`).
- **Ekspor & Cetak**:
  - Tombol **Cetak Laporan** (halaman/CSS `@media print` yang rapi).
  - Tombol **Unduh PDF** (menggunakan paket `barryvdh/laravel-dompdf`).
  - Tombol **Unduh Excel (.xlsx)** (menggunakan generator Excel kompatibel PHP 8.5, misal `openspout/openspout` atau `phpoffice/phpspreadsheet`).

### 5.4 Modul Cetak Struk Thermal, Deteksi Koneksi, dan Kustomisasi Struk

#### A. Pengaturan Kustomisasi di `store_settings`
Di halaman **Pengaturan Toko (Admin)** terdapat panel khusus **Struk & Printer Thermal** beserta *live preview* struk di samping formulir:
1. **Cetak Struk Otomatis saat Lunas (`auto_print_receipt`)**: Toggle Aktif / Nonaktif.
2. **Tampilkan Logo pada Struk (`show_logo_on_receipt`)**: Toggle Ya / Tidak (menggunakan logo unggahan atau ikon default Kamart).
3. **Judul Struk (`receipt_title`)**: Teks judul besar di bagian atas struk (default: `KAMART - BUSINESS CENTER`), diikuti alamat dan telepon toko.
4. **Ukuran Kertas Thermal (`receipt_paper_size`)**: Pilihan `58mm` (32 karakter/baris) atau `80mm` (48 karakter/baris).
5. **Ucapan Penutup / Footer (`receipt_footer`)**: Teks multi-baris di bagian bawah struk (misal ucapan terima kasih dan catatan barang tidak dapat ditukar).

#### B. Deteksi Perangkat & Multi-Mode Printer Thermal (`ThermalPrinter` JS Module)
Karena aplikasi saat ini dijalankan pada **`localhost`** (yang diakui browser sebagai *Secure Context* penuh untuk akses perangkat keras) dan perlu mendukung berbagai jenis printer thermal di komputer, laptop, maupun HP, modul `ThermalPrinter` menyediakan **ketiga opsi koneksi sekaligus** yang dapat dipilih dan diganti langsung oleh kasir/admin:

1. **Opsi 1: Koneksi USB / Serial Kabel Langsung (`WebUSB` & `Web Serial API`)**
   - Mengirimkan perintah byte **ESC/POS** langsung dari browser ke printer thermal USB atau USB-Serial/COM port di komputer/laptop (tanpa dialog cetak browser).
   - Mendukung deteksi otomatis perangkat yang pernah diberi izin saat halaman dibuka (`navigator.usb.getDevices()`, `navigator.serial.getPorts()`).
2. **Opsi 2: Koneksi Bluetooth (`Web Bluetooth BLE GATT` & `RawBT Android Intent`)**
   - **Web Bluetooth (BLE GATT)**: Terhubung langsung dari Chrome/Edge ke printer thermal BLE menggunakan Service/Characteristic GATT serial umum (seperti `000018f0-...`, `0000ffe0-...`, `6e400001-...`) dengan pemecahan paket byte (*chunking*) agar stabil.
   - **Mode RawBT Bridge (Khusus HP Android / Printer Bluetooth Classic SPP)**: Karena standar Web Bluetooth pada browser tidak mendukung printer Bluetooth Classic (SPP) yang umum di Indonesia, sistem menyediakan pilihan mode **RawBT (`rawbt:base64,...`)** agar kasir di HP Android tetap bisa mencetak struk ESC/POS langsung ke printer Bluetooth Classic melalui aplikasi pendamping RawBT tanpa dialog cetak sistem.
3. **Opsi 3: Cetak Sistem / Driver OS (`window.print()` CSS Thermal `58mm`/`80mm`)**
   - Fallback universal yang selalu tersedia di semua browser dan OS (Windows, macOS, Linux, Android/iOS) untuk printer thermal yang terpasang via driver standar sistem operasi atau untuk simpan struk ke PDF, menggunakan tata letak `@media print` khusus ukuran `58mm` atau `80mm`.
4. **Deteksi Status Terhubung / Belum Terhubung**:
   - Modul `ThermalPrinter` menjaga status koneksi secara real-time di browser (`connected`, `connecting`, `disconnected`, atau `browser_print` / `rawbt_bridge`), menampilkan badge indikator jelas di bilah atas POS dan halaman Pengaturan Toko (misal **`Printer Terhubung: [Nama Perangkat]`** atau **`Printer Belum Terhubung`**), dan menyediakan tombol **Hubungkan Printer (Pilih USB / Serial / Bluetooth)** serta **Tes Cetak Struk**.
   - Listener event browser (`usb.addEventListener('disconnect', ...)`, `serial.addEventListener('disconnect', ...)`, `gattserverdisconnected`) otomatis memperbarui status menjadi **Belum Terhubung** seketika saat kabel USB dicabut atau daya printer dimatikan.
5. **Alur Auto-Print saat Status `paid`**:
   - Ketika `auto_print_receipt = true`:
     - Jika mode koneksi aktif sudah siap (USB/Serial/BLE terhubung, atau mode RawBT/Cetak Sistem dipilih sebagai metode cetak utama di perangkat tersebut), sistem otomatis merender data transaksi + pengaturan struk (`store_settings`) dan memicu cetak segera setelah status berubah menjadi `paid`.
     - Jika perangkat hardware (USB/Serial/BLE) belum terhubung dan pengguna belum memilih mode Cetak Sistem/RawBT, sistem menampilkan notifikasi/modal jelas: *"Pembayaran berhasil, namun printer thermal belum terhubung"* dengan tombol cepat **Hubungkan Printer Thermal**, **Cetak via Dialog Sistem (58mm/80mm)**, atau **Tutup**.
   - Ketika `auto_print_receipt = false`:
     - Setelah bayar lunas, modal sukses tampil dengan tombol **Cetak Struk** manual apabila pelanggan memintanya.

### 5.5 Progressive Web App (PWA) & Tata Letak Responsif

#### A. Komponen PWA
1. **`public/manifest.webmanifest`**:
   - `name`: `"Kamart - Business Center POS"`
   - `short_name`: `"Kamart"`
   - `start_url`: `"/"`
   - `display`: `"standalone"`
   - `background_color`: `"#F8FAFC"`
   - `theme_color`: `"#0072CE"`
   - `icons`: ikon raster PNG 192x192 dan 512x512 (`purpose: "any maskable"`) yang digenerate dari ikon Kamart.
2. **`public/sw.js` (Service Worker)**:
   - Pre-cache aset statis inti (manifest, ikon, halaman `/offline.html`).
   - Strategi **Cache-First** untuk berkas aset `/build/assets/*` dan ikon statis.
   - Strategi **Network-First** untuk navigasi halaman HTML agar data login, role, stok, dan laporan selalu segar dari server (tidak menyajikan HTML cache lama yang berisiko CSRF kadaluarsa atau stok basi), dengan fallback `/offline.html` jika jaringan terputus total. Request `POST`/`PUT`/`PATCH`/`DELETE` serta endpoint `/api/*` atau `/pos/*` tidak di-cache.
3. **Instalasi di Desktop, Laptop, & HP**:
   - Listener `beforeinstallprompt` di layout utama memunculkan tombol **Install Aplikasi** di header/sidebar pada browser Chromium (Chrome/Edge Desktop & Android) saat aplikasi memenuhi syarat installability PWA, dan otomatis tersembunyi ketika sudah berjalan dalam mode `standalone`.

#### B. Struktur Halaman & Tata Letak Responsif (Clean Retail Light)
Seluruh halaman memakai kerangka navigasi responsif:
- **Desktop/Laptop (`>= 1024px`)**: Sidebar navigasi kiri yang dapat diciutkan (collapsible) dengan label kelompok menu sesuai role + bilah atas (nama halaman, status shift, status printer thermal, tombol install PWA bila tersedia, profil user).
- **HP / Tablet Kecil (`< 1024px`)**: Header ringkas + laci navigasi (*slide-over drawer*) yang dapat dibuka/tutup dan ditutup dengan tombol `Escape`. Semua target tombol sentuh minimal tinggi `44px`.
- **Khusus Layar POS (`/pos`)**:
  - **Desktop/Laptop**: Tata letak 2 kolom (*split-screen*). Kiri (60-65% lebar): bilah pencarian nama/kode produk + tab kategori + grid kartu produk (thumbnail foto produk opsional atau placeholder rapi, nama, kode, harga jual, badge sisa stok, indikator stok menipis). Kanan (35-40% lebar): panel keranjang sticky (daftar item, tombol `-` / `+` / hapus, catatan jumlah, ringkasan total, tombol **Bayar (`#0072CE`)**, dan tab/tombol cepat **Antrean Pending**).
  - **HP (`< 1024px`)**: Katalog produk tampil penuh satu kolom/dua kolom ringkas; keranjang tampil sebagai **sticky bottom bar** (jumlah item + total + tombol lihat keranjang/bayar) yang membuka **slide-up drawer** keranjang penuh ketika ditekan, sehingga kasir tetap nyaman mencari barang di layar kecil tanpa *horizontal scroll*.

**Daftar Halaman Aplikasi (sesuai PRD bagian 10 + Shift & Antrean Pending)**:
1. `/login` : Halaman Masuk (Admin & Kasir)
2. `/dashboard` : Dashboard Admin (omzet hari ini, jumlah transaksi, produk aktif, peringatan stok menipis, grafik penjualan 7/30 hari, produk terlaris, transaksi terbaru) & Dashboard Kasir (pintasan POS, ringkasan transaksi saya hari ini, status shift aktif, transaksi terakhir saya)
3. `/pos` : Halaman POS Kasir & Panel Pembayaran Tunai/QRIS + Daftar Transaksi Pending + Modal Buka/Tutup Shift
4. `/products` : Daftar Produk (Admin & Kasir; foto opsional, filter kategori, pencarian, status stok menipis) + Tambah/Edit (termasuk unggah/hapus gambar produk opsional)/Nonaktifkan Produk (Admin only)
5. `/categories` : Manajemen Kategori Produk (Admin only)
6. `/stock` : Manajemen Stok dengan tab/halaman terpisah atau terpadu jelas untuk **Barang Masuk**, **Barang Keluar**, **Penyesuaian Stok**, serta **Riwayat Pergerakan Stok (`stock_movements`)** (Admin only)
7. `/transactions` & `/transactions/{sale}` : Riwayat Transaksi & Detail/Struk Transaksi (Admin melihat semua + dapat mengonfirmasi/membatalkan transaksi `pending` maupun membatalkan transaksi `completed`; Kasir hanya melihat transaksi miliknya + dapat mengonfirmasi/membatalkan transaksi `pending` miliknya)
8. `/shifts` : Riwayat & Manajemen Shift Kasir (Admin melihat semua shift; Kasir mengelola shift miliknya)
9. `/reports` : Laporan Penjualan & Persediaan + Cetak + Ekspor PDF & Excel (Admin only)
10. `/users` : Manajemen Akun Pengguna / Kasir & Reset Password (Admin only)
11. `/activity-logs` : Riwayat Aktivitas Pengguna (Admin only)
12. `/settings` : Pengaturan Toko (Identitas toko, upload logo, upload gambar QRIS statis, kustomisasi struk + *live preview*, toggle auto-print, pengujian koneksi printer thermal) (Admin only)

---

## 6. Pembagian Keputusan: Pengguna vs. Builder

### 6.1 Keputusan dari Pengguna & PRD
- Nama toko/brand: **Kamart** (Business Center POS), logo awal berupa ikon ritel SVG (dapat diganti via upload), warna utama `#0072CE`, tema **Clean Retail Light**.
- Kelola barang: CRUD kategori & produk lengkap dengan opsi unggah/ganti/hapus gambar barang secara **opsional** (tampil di katalog POS dan daftar produk, atau placeholder bersih jika kosong).
- Stack teknologi: **Laravel + Tailwind CSS + PostgreSQL**, arsitektur **Blade + Alpine.js + Modul WebThermal**.
- Lingkungan akses saat ini: **`localhost`** (mendukung penuh PWA, WebUSB, Web Serial, dan Web Bluetooth).
- Pembayaran: Tunai & QRIS Statis dengan status **Pending** saat klik Bayar (stok belum dipotong), lalu stok dipotong atomik saat konfirmasi lunas.
- Fitur opsional PRD diaktifkan: **Shift Kasir (`cash_shifts`) aktif** (dengan aturan **wajib bersih** tanpa transaksi `pending` sebelum tutup shift) dan **Admin bisa mengakses layar POS**.
- Cetak Struk: Auto-print saat status menjadi `paid` (bisa dimatikan di pengaturan), deteksi status koneksi printer thermal, mendukung **ketiga opsi koneksi printer sekaligus** (USB/Serial langsung, Bluetooth BLE + RawBT Android, serta dialog cetak sistem OS), dan kustomisasi logo/judul/ucapan footer struk.
- Aplikasi wajib mendukung **PWA** (installable di Desktop, Laptop, HP) dan responsif penuh.
- Penerapan `antislop` dilakukan dengan mode **AFTER** (audit setelah proyek selesai).

### 6.2 Keputusan Teknis Builder (Siap Dikoreksi Jika Perlu)
1. **Format & Keamanan Nomor Invoice**: Format `INV-YYYYMMDD-XXXX` (misal `INV-20261119-0001`) yang digenerate di backend secara aman terhadap konkurensi menggunakan PostgreSQL lock/retry saat penyimpanan transaksi baru.
2. **Kebijakan Shift Kasir di POS**: Membuka layar POS mewajibkan ada shift aktif (`open`) milik pengguna tersebut melalui modal **Buka Shift** (modal awal boleh diisi `Rp 0`), sehingga seluruh penjualan selalu tercatat rapi pada `cash_shift_id`.
3. **Konfirmasi Lintas Pengguna oleh Admin**: Admin dapat mengonfirmasi/membatalkan transaksi `pending` milik Kasir dari halaman transaksi tanpa harus membuka shift pribadi; pembayaran tunai tetap masuk ke `cash_shift_id` terbuka milik transaksi tersebut.
4. **Shift Tertutup Bersifat Beku (Immutable)**: Pembatalan transaksi tunai `completed` oleh Admin setelah shift terkait ditutup (`closed`) tetap mengembalikan stok satu kali dan mencatat log aktivitas, tanpa mengubah nilai historis `expected_cash` shift yang sudah ditutup.
5. **Atribusi Tanggal Laporan**: Laporan penjualan (`FR-08`) mengelompokkan omzet berdasarkan waktu pelunasan (`payments.paid_at`) agar pendapatan tercatat pada hari/jam dana diterima.
6. **Penanganan Perbedaan Kemampuan Browser pada Printer Thermal**:
   - WebUSB/WebSerial tersedia di Chromium (Chrome/Edge); Web Bluetooth mendukung BLE GATT, sedangkan printer Bluetooth Classic (SPP) di HP Android didukung melalui opsi **RawBT Android Intent (`rawbt:`)**; seluruh browser/OS lainnya tetap didukung lewat opsi **Cetak Sistem (`window.print()` CSS Thermal `58mm`/`80mm`)**.
7. **Pengaturan Awal & Akun Seeder**: Menyediakan seeder bawaan untuk `store_settings` default (`Kamart`) dan akun awal Admin + Kasir (untuk mempermudah UAT/pengembangan awal, dengan catatan password wajib diganti saat produksi).
8. **Paket Ekspor Laporan**: Menggunakan `barryvdh/laravel-dompdf` untuk ekspor PDF dan pustaka Excel yang kompatibel dengan PHP 8.5 (`openspout/openspout` atau `maatwebsite/excel` jika dependensinya kompatibel di PHP 8.5) untuk file `.xlsx`.

### 6.3 Yang Diserahkan ke Implementer (What's Left to the Builder)
- Penamaan dan struktur detail Controller, FormRequest, Service (`SaleService`, `StockService`, `ShiftService`, `ReportExportService`), serta Policy Laravel.
- Penentuan detail indeks komposit tambahan jika diperlukan untuk performa kueri laporan.
- Desain detail komponen Blade/Tailwind CSS mengikuti palet Clean Retail Light (`#0072CE`) dan standar aksesibilitas.
- Implementasi unit/feature test PHPUnit/Pest yang mencakup seluruh `TC-01` hingga `TC-16` (termasuk pengujian konkurensi / simulasi anti-overselling `TC-16`).
