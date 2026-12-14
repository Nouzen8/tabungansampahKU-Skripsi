-- =====================================================================
--  DATA 01 — Menambahkan jenis sampah "Kertas Buram"
--  Database : tabungansampahku
--  Tanggal  : 2026-11-29
--
--  LATAR BELAKANG
--  --------------
--  Pada wawancara 12 November 2026, warga meminta jenis sampah kertas
--  buram ditambahkan (masukan WW-03). Jenis sampah memang dirancang untuk
--  dikelola lewat menu, jadi skrip ini TIDAK mengubah struktur tabel —
--  hanya menambah satu baris data. Karena itu namanya berawalan "data_",
--  bukan "migrasi_" (ubah struktur) atau "perbaikan_" (timpa data).
--
--  CARA YANG DISARANKAN
--  --------------------
--  Tambahkan lewat menu Jenis Sampah (dasbor admin atau super admin),
--  kategori "Kertas". Sejak pembaruan 29-11-2026, penambahan jenis baru
--  lewat menu otomatis tercatat di riwayat harga (harga lama = 0).
--
--  Skrip ini hanya untuk memasang data yang sama tanpa membuka aplikasi,
--  misalnya saat menyiapkan basis data uji.
--
--  WAJIB SEBELUM MENJALANKAN
--  -------------------------
--  1. Isi @harga_kertas_buram dengan harga per kg HASIL KESEPAKATAN
--     pengepul dan kalurahan. Selama nilainya 0, skrip tidak menambah apa
--     pun (lihat klausa WHERE @harga_kertas_buram > 0).
--  2. Cadangkan basis data, sama seperti migrasi lain:
--       mysqldump -u root tabungansampahku > backup_sebelum_data_01_YYYYMMDD_HHMM.sql
--
--  AMAN DIJALANKAN ULANG
--  ---------------------
--  Baris jenis dan baris riwayatnya hanya ditambahkan bila belum ada.
-- =====================================================================

SET @harga_kertas_buram = 0;   -- <<< GANTI dengan harga kesepakatan (Rp per kg)

-- 1) Tambah jenis pada kategori Kertas
INSERT INTO `jenis_sampah` (`id_kategori`, `jenis`, `harga`)
SELECT k.`id_kategori`, 'Kertas Buram', @harga_kertas_buram
  FROM `kategori` k
 WHERE k.`kategori` = 'Kertas'
   AND @harga_kertas_buram > 0
   AND NOT EXISTS (SELECT 1 FROM `jenis_sampah` j WHERE j.`jenis` = 'Kertas Buram')
 LIMIT 1;

-- 2) Catat sebagai jenis baru pada riwayat harga (harga lama 0),
--    agar kalurahan dapat menelusuri kapan jenis ini mulai diterima.
--    id_admin dibiarkan kosong karena dipasang lewat skrip, bukan akun.
INSERT INTO `riwayat_harga` (`id_jenis`, `harga_lama`, `harga_baru`, `id_admin`)
SELECT j.`id_jenis`, 0, j.`harga`, NULL
  FROM `jenis_sampah` j
 WHERE j.`jenis` = 'Kertas Buram'
   AND NOT EXISTS (SELECT 1 FROM `riwayat_harga` rh WHERE rh.`id_jenis` = j.`id_jenis`);

-- ---------------------------------------------------------------------
--  PEMERIKSAAN
--  Hasil yang diharapkan: satu baris Kertas Buram pada kategori Kertas
--  dengan harga sesuai kesepakatan, dan satu baris riwayat harga 0 -> harga.
--  Bila kosong, periksa apakah @harga_kertas_buram sudah diisi.
-- ---------------------------------------------------------------------
SELECT j.`id_jenis`, k.`kategori`, j.`jenis`, j.`harga`
  FROM `jenis_sampah` j JOIN `kategori` k ON k.`id_kategori` = j.`id_kategori`
 WHERE j.`jenis` = 'Kertas Buram';

SELECT rh.`id_riwayat`, rh.`harga_lama`, rh.`harga_baru`, rh.`tanggal`
  FROM `riwayat_harga` rh JOIN `jenis_sampah` j ON j.`id_jenis` = rh.`id_jenis`
 WHERE j.`jenis` = 'Kertas Buram';
