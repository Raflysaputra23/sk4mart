# DESIGN.md: SK4MART (Business Center POS)

Dokumen ini mendefinisikan arah visual, identitas merek, tipografi, palet warna, dan alasan teknis di balik antarmuka **SK4MART** (sistem kasir POS dan manajemen stok Teaching Factory sekolah).

## 1. Identitas & Karakter Produk

- **Nama Merek**: **SK4MART** (operasional: *Business Center POS* untuk praktik jurusan BDP).
- **Tema Utama**: **Clean Retail Light**, dirancang khusus untuk pencahayaan ruangan toko/lab ritel sekolah agar teks harga, sisa stok, tombol transaksi, dan pratinjau struk tetap tajam, hemat tinta cetak, dan nyaman dibaca dalam shift panjang.
- **Logo**: Menggunakan emblem resmi SK4MART (`/icons/icon.png`, `/icons/icon-192.png`, `/icons/icon-512.png`) sebagai bawaan awal, yang dapat diganti dengan logo resmi sekolah/toko melalui menu Pengaturan Toko.

## 2. Dial Antarmuka (`antislop` Part 3)

| Dial | Nilai | Penjelasan |
|---|---|---|
| **ENERGY** | `1 (Calm)` | Fokus operasional kasir cepat dan akurasi angka transaksi tanpa ornamen promosi berlebihan. |
| **RHYTHM** | `1 (Uniform)` | Konsistensi panel putih berbatas `slate-200`, radius kartu `rounded-2xl`, dan kontrol tombol `min-h-[44px]` agar petugas BDP langsung hafal posisi aksi di setiap halaman. |
| **MOTION** | `1 (Hover & Transitions)` | Hanya transisi warna hover dan buka/tutup laci/modal yang berhenti otomatis saat `prefers-reduced-motion: reduce`. |

## 3. Palet Warna (Maksimal 2 Warna Inti + Semantik Operasional)

- **Latar & Permukaan Netral**:
  - Latar halaman: `#F8FAFC` (`slate-50`)
  - Permukaan kartu/panel/sidebar: `#FFFFFF` dengan batas `#E2E8F0` (`slate-200`)
  - Teks utama: `#0F172A` (`slate-900`)
  - Teks sekunder/label: `#475569` (`slate-600`, kontras `7.24:1` pada `#F8FAFC` dan `7.58:1` pada `#FFFFFF`)
- **Aksen Utama Merek**:
  - Primer: `#0072CE` (hover/aktif: `#005BA6`, kontras putih pada `#0072CE`: `4.89:1` WCAG AA)
  - Permukaan lunak aksen: `#EFF6FF` dengan teks `#005BA6` (`6.33:1` WCAG AA)
- **Status Semantik Transaksi & Stok**:
  - Lunas / Stok Aman: `#15803D` / `#166534` pada `#DCFCE7` (`6.49:1`)
  - Pending / Stok Menipis: `#92400E` pada `#FEF3C7` (`6.37:1`, indikator titik `#D97706`)
  - Batal / Stok Habis / Error: `#DC2626` / `#991B1B` pada `#FEE2E2` (`6.80:1`)

## 4. Tipografi (`R-06`, `R-31`)

- **Judul (`--font-display`, `font-display`)**: **Space Grotesk** (500/600/700) untuk semua `h1`-`h6`, judul halaman di topbar, dan wordmark SK4MART. Dipilih pemilik proyek.
- **UI & teks (`--font-sans`)**: **Poppins** (400/500/600/700) untuk teks isi, label form, tombol, tabel, dan angka Rupiah. Dipilih pemilik proyek.
- **Self-hosted**: Kedua font dibundel lewat paket `@fontsource` (subset latin) dan ikut di-build Vite ke `public/build/assets`, sehingga tidak ada request ke Google Fonts dan tetap tampil saat PWA offline (service worker cache-first untuk `/build/assets/`). Fallback ke font sistem bila file belum termuat.
- **Monospace Struk (`font-mono`)**: Dipakai khusus pada panel *Live Preview Struk* dan halaman cetak thermal (`58mm` / `80mm`) untuk mensimulasikan grid karakter tetap printer ESC/POS (`32` atau `48` kolom per baris), bukan sebagai hiasan judul halaman.

## 5. Penanda Navigasi Aktif (`R-01`, `R-24`, `R-31`, `R-39`)

- Pada sidebar desktop dan laci navigasi seluler (`resources/views/layouts/app.blade.php`), item rute yang sedang aktif menggunakan kombinasi `bg-[#EFF6FF]`, teks tebal `#005BA6`, `aria-current="page"`, serta garis batas kiri `border-l-4 border-[#0072CE]`.
- *Alasan*: Garis kiri tersebut bukan dekorasi kartu, melainkan penanda geometri non-warna (*shape/position indicator*) sesuai `R-39` dan `antislop-ui` (*Scaffold Sidebar*) agar pengguna dengan keterbatasan penglihatan warna atau saat sidebar diciutkan ke mode ikon tetap mengenali halaman yang sedang aktif.

## 6. Prinsip Aksesibilitas & Tata Letak (`R-03`, `R-27`, `R-32`, `R-39`)

- Seluruh kontrol interaktif memakai `<button>` atau `<a href>` dengan `cursor: pointer`, indikator `:focus-visible` `2px` `#0072CE`, dan ukuran sentuh minimum `44px` (`min-h-[44px]`).
- Setiap layar data menyediakan status kosong yang menuntun aksi berikutnya, status memuat, serta pesan galat spesifik per kolom input (`aria-invalid`, `aria-describedby`).
