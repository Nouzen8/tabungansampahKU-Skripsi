-- ============================================================
--  MIGRASI 05 — Merapikan penempatan kategori jenis sampah
-- ============================================================
--
--  LATAR BELAKANG
--  Kategori "Elektronik" (id_kategori = 5) ternyata menampung
--  empat jenis sampah yang sama sekali bukan barang elektronik:
--  Minyak Jelantah, Aki Bekas, Ban Bekas, dan Tekstil (Baju
--  Bekas). Pada saat yang sama kategori "Lain-lain"
--  (id_kategori = 6) sudah tersedia tetapi kosong — tidak ada
--  satu pun jenis sampah yang memakainya.
--
--  Sebelum halaman beranda menampilkan daftar harga ke publik,
--  salah penempatan ini hanya terlihat oleh pengelola. Setelah
--  daftar harga dipasang di beranda, nama kategori ikut terbaca
--  warga maupun penguji, sehingga perlu dibetulkan.
--
--  MENGAPA AMAN
--  Tabel `transaction` menyimpan `id_jenis`, bukan
--  `id_kategori`. Jadi memindahkan sebuah jenis ke kategori
--  lain TIDAK mengubah satu pun transaksi, tidak mengubah
--  `harga`, dan tidak mengubah saldo siapa pun. Yang berpindah
--  hanya pengelompokan untuk keperluan tampilan dan laporan.
--
--  Aki Bekas sengaja ikut dipindah: meski mengandung komponen
--  listrik, di meja timbang ia ditangani sebagai limbah
--  terpisah, bukan bersama barang elektronik seperti laptop.
--
--  YANG TETAP DI "ELEKTRONIK"
--  Hanya Laptop Rusak (id_jenis = 21).
--
--  CARA PAKAI
--  Jalankan sesudah membuat salinan basis data, misalnya:
--    mysqldump -u root --databases tabungansampahku > backup.sql
--    mysql -u root tabungansampahku < migrasi_05_rapikan_kategori.sql
-- ============================================================

-- Dicari berdasarkan nama, bukan hanya id, supaya perintah ini
-- tidak salah sasaran apabila dijalankan di basis data lain yang
-- urutan id-nya berbeda.
UPDATE `jenis_sampah`
   SET `id_kategori` = 6
 WHERE `id_kategori` = 5
   AND `jenis` IN ('Minyak Jelantah', 'Aki Bekas', 'Ban Bekas', 'Tekstil (Baju Bekas)');

-- Pemeriksaan hasil. Harapan setelah migrasi:
--   Elektronik = 1 jenis, Lain-lain = 4 jenis.
SELECT k.`id_kategori`,
       k.`kategori`,
       COUNT(j.`id_jenis`) AS `jumlah_jenis`
  FROM `kategori` k
  LEFT JOIN `jenis_sampah` j ON j.`id_kategori` = k.`id_kategori`
 GROUP BY k.`id_kategori`, k.`kategori`
 ORDER BY k.`id_kategori`;
