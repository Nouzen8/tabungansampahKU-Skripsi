# tabungansampahKU

Sistem informasi bank sampah digital berkonsep deposito untuk Kalurahan Karangsewu,
Kulon Progo. Dikembangkan dari sistem hasil KKN Informatika UII sebagai bagian dari
skripsi. PHP native, MySQL/MariaDB (XAMPP), Bootstrap 4.6, AdminLTE 3.2, Leaflet 1.9.

## Instalasi di XAMPP

1. Salin folder ini ke `htdocs`, lalu salin `koneksi.example.php` menjadi `koneksi.php`
   dan sesuaikan pengguna serta kata sandi MySQL. `koneksi.php` tidak ikut diunggah.
2. Di phpMyAdmin (tab SQL), jalankan berurutan:
   `database/skema_awal.sql` → `migrasi_06_pulihkan_nama_jenis.sql` →
   `migrasi_07_berat_desimal.sql` → `database/akun_awal.sql`.
3. Buka `home.php`, masuk dengan akun super admin awal (lihat `database/akun_awal.sql`),
   lalu **segera ganti kata sandinya**.

Salinan basis data pengembangan (akun, transaksi, saldo, titik lokasi) tidak disertakan
karena berisi nama dan nomor telepon. Membutuhkan PHP 8.0 atau lebih baru.

## Pembaruan 23 Desember 2026 (malam) — lebar 360 px dan ukuran sasaran sentuh

Ditemukan saat seluruh halaman diukur ulang pada lebar 360 px.

- `mobile.css` (v=5): angka rupiah pada kotak ringkasan Laporan (super admin)
  keluar dari kotaknya, sehingga halaman melebar menjadi 367 px. Ukuran hurufnya
  kini mengikuti lebar layar dan halaman tepat 360 px.
- `home.css` (v=17): titik penggeser gambar di beranda setinggi 9 px. Bentuknya
  tetap kecil, tetapi area sentuhnya kini minimal 24 x 24 px.
- `mobile.css` (v=5): tautan menu di kaki beranda dan tautan "Dashboard" di atas
  judul halaman setinggi 20 px; pada perangkat sentuh kini 24 px.
- `super_admin.php` dan `admin.php`: total berat pada kotak ringkasan Laporan
  (super admin) dan Ikhtisar (admin) masih dipotong menjadi bilangan bulat,
  misalnya 518 padahal jumlahnya 518,75 kg. Sisa dari sebelum migrasi 07;
  sekarang desimalnya ditampilkan. Data dan tabel laporan tidak terpengaruh.

## Pembaruan 23 Desember 2026 — tautan pada kotak pemberitahuan di tema gelap

- `tema.css` (v=4): tautan "harga sampah" dan "lokasi pengepul" pada kotak
  "Akun Anda belum diverifikasi" nyaris tidak terbaca di tema gelap karena
  warna bawaan AdminLTE hampir sama dengan latar kotak. Sekarang hijau muda.
  Ditemukan saat menjalankan skenario layanan di telepon genggam.
- `tema.css` (v=4): ikon menu (tiga garis) di beranda kini terang pada tema
  gelap; sebelumnya nyaris tidak terlihat.

## Pembaruan 22 Desember 2026 (malam) — kunci deposito memakai jam basis data

Ditemukan saat uji batas 30 × 24 jam (KH-03): 88 detik setelah batas, halaman
Tarik Saldo masih terkunci.

- `user.php`: `withdrawal_eligibility()` dulu membandingkan `strtotime()` atas
  waktu setoran dari basis data dengan `time()` milik PHP. Waktu setoran
  disimpan oleh `NOW()` MySQL (jam Windows, WIB), sedangkan PHP di XAMPP memakai
  zona waktu bawaan `php.ini` (Europe/Berlin), sehingga kunci terbuka enam jam
  terlambat. Sekarang status kunci, waktu buka, dan sisa detik dihitung di SQL
  dengan `NOW()` dan `MIN(tanggal) + INTERVAL 30 DAY`.
- `user.js` (v=14): lencana menampilkan sisa dalam jam atau menit bila kurang
  dari satu hari, bukan "1 hari lagi".

## Pembaruan 22 Desember 2026 — perbaikan tampilan dari uji di telepon genggam

Ditemukan saat penulis membuka sistem di HP Android melalui hotspot laptop.

- `mobile.css` (v=4): kotak cari daftar harga di beranda setinggi 250 px pada
  layar sempit, karena `flex-basis` 250px berlaku sebagai tinggi ketika arah
  flex menjadi kolom; ikon kaca pembesar jatuh jauh di bawah isian. Sekarang
  `flex:0 0 auto`, tinggi mengikuti isian (41 px).
- `home.css` (v=16): tombol "Lihat daftar harga" di atas foto hero memakai teks
  putih dan garis tepi terang; sebelumnya hijau tua yang nyaris tak terbaca.
- `tema.css` (v=2): pada tema gelap, bagian peta tidak lagi memudar ke hijau
  muda di bagian bawah, dan keterangan "Titik pengepul aktif" kini terbaca.

## Pembaruan 14 Desember 2026 (siang) — perbaikan hasil uji kotak hitam

- **KH-11-05 (ukuran tombol):** tombol ikon `.btn-xs` pada tabel super admin hanya
  21–22 × 24 piksel di layar desktop. Aturan baru di `mobile.css` memberi semua
  `.btn-xs`, `.btn-sm`, dan `.btn.sm` ukuran minimum 28 × 28 piksel di semua
  perangkat (sebelumnya hanya di layar sentuh). Diukur ulang di Chromium: 28 × 28
  di desktop, 33–35 × 38 di mode sentuh 360 piksel.
- **KH-09-01 dan KH-09-06 (hapus akun aktif ≤90 hari):** tombol hapus sebelumnya
  dinonaktifkan sehingga pesan penolakan server tidak pernah terlihat (hanya tooltip,
  yang tidak muncul di layar sentuh). Sekarang tombol tampak redup tetapi tetap bisa
  ditekan; permintaan dikirim tanpa konfirmasi dan alasan dari server tampil sebagai
  notifikasi. Aturan 90 hari tetap dijaga di server.
- Berkas berubah: `super_admin.js` (v=11), `mobile.css` (v=3), rujukan versi CSS di
  semua halaman.

## Pembaruan 14 Desember 2026 — berat setoran desimal (iterasi setelah UAT)

Tindak lanjut catatan penguji peran admin pada uji penerimaan pengguna
12 Desember 2026: *"penimbangan per kilonya diganti desimal, soalnya masih
bilangan bulat"*.

- **Jalankan `migrasi_07_berat_desimal.sql` lebih dulu** (cadangkan basis data).
  Kolom `transaction.jumlah_setoran` berubah dari `INT` menjadi `DECIMAL(10,2)`.
  Data lama tetap utuh; kueri pemeriksaan di akhir berkas harus menunjukkan
  selisih 0 untuk semua nasabah.
- Isian **Berat (kg)** di Catat Setoran dan di formulir Edit transaksi menerima
  pecahan sampai dua angka desimal (2,5 atau 0,75). Server memeriksa ulang:
  berat harus > 0 dan paling banyak dua angka di belakang koma.
- Berkas baru `berat.php`: berat diolah sebagai perseratus kilogram (bilangan
  bulat) dan nilai rupiah setiap setoran dibulatkan ke rupiah terdekat. Semua
  kueri memakai `ROUND(jumlah_setoran * harga_satuan)` dengan aturan yang sama,
  sehingga saldo tersimpan, mutasi saldo, riwayat, laporan, dan ekspor CSV
  tetap saling cocok.
- Tampilan berat memakai koma desimal (2,5 kg) di riwayat admin, riwayat dan
  mutasi nasabah, serta laporan super admin.
- Berkas berubah: `admin.php`, `admin.js`, `user.php`, `user.js`,
  `super_admin.php`, `home.php`; baru: `berat.php`, `migrasi_07_berat_desimal.sql`.

Sudah diuji di luar XAMPP: pengurai berat dan pembulatan (PHP dan JS memberi hasil
sama, termasuk 2,35 kg × Rp1.333 = Rp3.133), serta formulir Catat Setoran di
peramban (2,5 kg Kardus → Rp5.000; 2,355 ditolak). **Belum diuji dengan MySQL:**
migrasi, penyimpanan, edit, hapus, dan kecocokan saldo — jalankan kasus uji
KH-05-08 sampai KH-05-10 di Lampiran H.

## Pembaruan 1 Desember 2026

### Catat Setoran: saran nama dan status nasabah langsung
- Isian **Nama penyetor** kini memberi saran nama dari daftar nasabah
  (`<datalist id="nasabahList">`, diisi dari `readUser`). Pengepul tidak perlu lagi
  mengetik nama "persis".
- Begitu nama cocok, status nasabah langsung tampil di bawah isian:
  terverifikasi (dengan nomor HP dan alamat), belum terverifikasi (dengan tombol
  **Verifikasi** yang membuka formulir verifikasi), atau belum cocok dengan daftar.
- Server tetap menolak setoran untuk nasabah yang belum terverifikasi; pemeriksaan
  di browser hanya mempercepat kerja petugas.
- Berkas berubah: `admin.php`, `admin.js`.

### Skrip data uji: `data_02_rapikan_nama_data_uji.sql`
- Mengganti nama dan alamat akun uji coba yang tidak layak tampil di laporan
  dengan nama data uji yang wajar. Skrip ini khusus untuk salinan basis data
  pengembang dan tidak disertakan di repositori.
- Mengganti `account.nama` **dan** `saldo.nama` sekaligus (data rangkap, T-12).
- Setiap UPDATE dikunci pada id_user + nama lama, sehingga aman dijalankan ulang.
- **Cadangkan basis data dulu** sebelum menjalankannya.

## Pembaruan 29 November 2026

Tindak lanjut temuan penelusuran fitur saat demonstrasi 12 November 2026 (D-01 sampai D-03).

### 1. Riwayat mutasi saldo (nasabah)
- Kartu **Mutasi Saldo** baru di halaman Tarik Saldo: setoran (masuk) dan
  penarikan yang disetujui (keluar) beserta saldo berjalan.
- Endpoint baru `user.php?action=listMutasi`. Tidak ada tabel baru: mutasi
  disusun dari tabel `transaction` dan `penarikan`, lalu saldo berjalan dihitung
  oleh fungsi `hitung_mutasi()`.
- Saldo akhir mutasi dibandingkan dengan saldo tersimpan. Bila berbeda,
  nasabah melihat peringatan agar meminta pengepul memeriksa.
- Di layar HP (< 576 px), kolom Tanggal/Masuk/Keluar diringkas menjadi satu
  kolom Mutasi bertanda +/− agar kolom Saldo tetap terlihat.

### 2. Perbaikan halaman Tarik Saldo
- Ringkasan **saldo tersedia** dan **status deposito** (lengkap dengan jam,
  karena tenggang dihitung 30 × 24 jam) di atas formulir.
- Tombol **Tarik semua**.
- Nominal diperiksa saat diketik (lebih dari saldo atau 0 langsung ditandai).
- Alasan tombol dinonaktifkan dijelaskan: belum ada setoran, masih terkunci
  sampai tanggal dan jam tertentu, atau masih ada pengajuan yang menunggu.
- Riwayat pengajuan menampilkan **nama pengepul** yang memproses dan
  **alasan penolakan** yang ditonjolkan.
- Admin **wajib** mengisi alasan saat menolak pengajuan (`admin.js` dan
  pemeriksaan ulang di `admin.php`).

### 3. Jenis sampah kertas buram
- Skrip `data_01_tambah_kertas_buram.sql` menambah *Kertas Buram* pada kategori
  Kertas. **Isi dulu `@harga_kertas_buram`** dengan harga kesepakatan; selama
  masih 0, skrip tidak menambah apa pun.
- Cara yang disarankan tetap lewat menu Jenis Sampah.
- Penambahan jenis baru lewat menu (admin maupun super admin) kini ikut
  tercatat di riwayat harga sebagai *Jenis baru* (harga lama 0), dan kolom
  Keterangan ditambahkan pada ekspor `riwayat_harga.csv`.

### Berkas yang berubah
`user.php`, `user.js`, `user_lte.css`, `admin.php`, `admin.js`,
`super_admin.php`, `super_admin.js`, `README.md`, serta berkas baru
`data_01_tambah_kertas_buram.sql`. Struktur basis data **tidak berubah**,
sehingga tidak ada skrip migrasi baru.

### Pengujian yang sudah dilakukan
- `php -l` dan `node --check` pada semua berkas yang berubah.
- `hitung_mutasi()` diuji dengan data dari `backup_sebelum_migrasi_06_20261004_230222.sql`:
  saldo akhir mutasi kelima nasabah sama dengan saldo tersimpan.
- Tampilan Tarik Saldo diuji di peramban pada lebar 360 dan 1280 piksel untuk
  keadaan terbuka, terkunci, ada pengajuan menunggu, dan saldo tidak cocok.

### Yang belum diuji (perlu XAMPP)
Pengujian dengan basis data MySQL sungguhan: kueri `listMutasi`, penolakan tanpa
alasan, pencatatan jenis baru ke riwayat harga, dan skrip kertas buram.
