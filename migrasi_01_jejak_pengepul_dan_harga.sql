-- =====================================================================
--  MIGRASI 01 — Jejak Pengepul & Penguncian Harga
--  Database : tabungansampahku
--  Tanggal  : 2026-09-22
--
--  LATAR BELAKANG
--  --------------
--  Tabel `transaction` versi lama menyimpan SIAPA yang menyetor
--  (id_user = nasabah) tetapi tidak menyimpan SIAPA yang mencatat
--  (pengepul/admin), dan tidak menyimpan harga yang berlaku saat
--  setoran itu terjadi.
--
--  Akibatnya muncul dua masalah:
--
--  1. Kinerja pengepul tidak bisa diukur sama sekali, karena tidak ada
--     kolom yang menghubungkan transaksi dengan admin yang melayaninya.
--
--  2. Nilai rupiah sebuah setoran selalu dihitung ulang memakai harga
--     TERBARU (lihat admin.php: "t.jumlah_setoran * j.harga"). Jadi bila
--     harga diubah, nilai setoran masa lalu ikut berubah. Lebih parah,
--     saat transaksi lama dihapus, saldo nasabah dikurangi memakai harga
--     baru padahal dulu ditambahkan memakai harga lama — saldo warga
--     menjadi tidak akurat.
--
--  Migrasi ini menambahkan dua kolom dan satu tabel untuk menutup
--  kedua masalah tersebut.
--
--  CARA MENJALANKAN (bila dijalankan manual)
--  -----------------------------------------
--  phpMyAdmin -> pilih database "tabungansampahku" -> tab SQL ->
--  tempel seluruh isi file ini -> Go.
--
--  Skrip ini aman dijalankan lebih dari sekali (memakai IF NOT EXISTS).
-- =====================================================================

-- ---------------------------------------------------------------------
-- LANGKAH 1 — Jejak pengepul pada setiap transaksi
--
-- id_admin diisi dari session admin yang sedang login saat mencatat
-- setoran. Dibuat NULL-able karena 5 transaksi lama tidak punya
-- informasi ini (dan memang tidak akan pernah punya).
--
-- ON DELETE SET NULL: bila akun admin dihapus, transaksinya TIDAK ikut
-- hilang — hanya kehilangan atribusi. Data setoran warga harus tetap
-- utuh apa pun yang terjadi pada akun petugas.
-- ---------------------------------------------------------------------
ALTER TABLE `transaction`
  ADD COLUMN IF NOT EXISTS `id_admin` INT(11) NULL DEFAULT NULL AFTER `id_user`;

ALTER TABLE `transaction`
  ADD KEY IF NOT EXISTS `idx_trans_admin` (`id_admin`);

ALTER TABLE `transaction`
  ADD CONSTRAINT `trans_admin` FOREIGN KEY IF NOT EXISTS (`id_admin`)
      REFERENCES `account` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE;


-- ---------------------------------------------------------------------
-- LANGKAH 2 — Mengunci harga pada saat transaksi terjadi
--
-- harga_satuan adalah "foto" harga per kilogram pada detik setoran
-- dicatat. Setelah kolom ini ada, mengubah harga jenis sampah TIDAK
-- lagi mengubah nilai transaksi yang sudah lewat.
-- ---------------------------------------------------------------------
ALTER TABLE `transaction`
  ADD COLUMN IF NOT EXISTS `harga_satuan` INT(10) NOT NULL DEFAULT 0 AFTER `jumlah_setoran`;

-- Mengisi transaksi lama. Harga yang berlaku sekarang dipakai sebagai
-- perkiraan terbaik, karena harga historis memang tidak pernah dicatat.
UPDATE `transaction` t
  JOIN `jenis_sampah` j ON j.id_jenis = t.id_jenis
  SET t.harga_satuan = j.harga
WHERE t.harga_satuan = 0;


-- ---------------------------------------------------------------------
-- LANGKAH 3 — Riwayat perubahan harga
--
-- Setiap kali harga sebuah jenis sampah diubah — baik dari dashboard
-- Super Admin maupun dari dashboard Admin — satu baris dicatat di sini:
-- harga lama, harga baru, siapa yang mengubah, dan kapan.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `riwayat_harga` (
  `id_riwayat` INT(11)  NOT NULL AUTO_INCREMENT,
  `id_jenis`   INT(10)  NOT NULL,
  `harga_lama` INT(10)  NOT NULL,
  `harga_baru` INT(10)  NOT NULL,
  `id_admin`   INT(11)  DEFAULT NULL,
  `tanggal`    TIMESTAMP NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id_riwayat`),
  KEY `idx_rh_jenis` (`id_jenis`),
  KEY `idx_rh_admin` (`id_admin`),
  CONSTRAINT `rh_jenis` FOREIGN KEY (`id_jenis`)
      REFERENCES `jenis_sampah` (`id_jenis`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `rh_admin` FOREIGN KEY (`id_admin`)
      REFERENCES `account` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
