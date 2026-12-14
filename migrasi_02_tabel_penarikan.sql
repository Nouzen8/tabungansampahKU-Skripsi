-- =====================================================================
--  MIGRASI 02 — Membuat tabel `penarikan` yang hilang
--  Database : tabungansampahku
--  Tanggal  : 2026-09-22
--
--  LATAR BELAKANG
--  --------------
--  Tabel `penarikan` sudah dirancang dan tertulis di berkas skema proyek
--  (tabungansampahku.sql), tetapi TIDAK pernah ikut terimpor ke database
--  yang sedang berjalan. Akibatnya seluruh fitur penarikan saldo mati:
--
--    - user.php   : ajukan penarikan & riwayat penarikan gagal
--    - admin.php  : daftar pengajuan & proses setujui/tolak gagal
--    - super_admin.php : panel "Penarikan Saldo" tidak bisa memuat data
--
--  Statistik penarikan tidak menampilkan error karena query-nya dibungkus
--  pemeriksaan, sehingga hanya menampilkan angka 0 — itu sebabnya
--  masalah ini tidak terlihat dari layar.
--
--  Definisi di bawah disalin apa adanya dari tabungansampahku.sql, jadi
--  tidak ada rancangan baru yang diperkenalkan di sini.
--
--  KONSEP DEPOSITO
--  ---------------
--  Saldo baru boleh diajukan untuk ditarik setelah 30 hari sejak setoran
--  pertama milik user (aturan tersebut ada di user.php, bukan di tabel).
-- =====================================================================

CREATE TABLE IF NOT EXISTS `penarikan` (
  `id_tarik`          INT(11) NOT NULL AUTO_INCREMENT,
  `id_user`           INT(11) NOT NULL,
  `id_admin`          INT(11) DEFAULT NULL,
  `jumlah`            INT(11) NOT NULL,
  `status`            ENUM('pending','disetujui','ditolak') NOT NULL DEFAULT 'pending',
  `catatan`           VARCHAR(255) DEFAULT NULL,
  `tanggal_pengajuan` TIMESTAMP NOT NULL DEFAULT current_timestamp(),
  `tanggal_proses`    TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id_tarik`),
  KEY `id_user` (`id_user`),
  KEY `id_admin` (`id_admin`),
  KEY `status` (`status`),
  CONSTRAINT `penarikan_user` FOREIGN KEY (`id_user`)
      REFERENCES `account` (`id_user`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `penarikan_admin` FOREIGN KEY (`id_admin`)
      REFERENCES `account` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
