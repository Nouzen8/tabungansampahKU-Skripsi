-- =====================================================================
--  MIGRASI 04 — Status verifikasi nasabah
--  Database : tabungansampahku
--  Tanggal  : 2026-09-23
--
--  LATAR BELAKANG
--  --------------
--  Sistem punya DUA pintu pendaftaran, dan keduanya memang dibutuhkan:
--
--    1. register.php      — warga mendaftar sendiri
--    2. admin.php         — pengepul mendaftarkan warga di meja timbang,
--                           untuk warga yang tidak punya/tidak terbiasa
--                           memakai HP, atau yang datang tanpa akun
--
--  Masalahnya bukan karena keduanya ada, melainkan karena keduanya
--  menghasilkan catatan dengan mutu berbeda: pendaftaran mandiri tidak
--  mengisi alamat, tidak memeriksa nama kembar, dan tidak pernah
--  dicocokkan dengan orang aslinya. Akibatnya bisa muncul akun "mirip"
--  (Budi, Budi Santoso, Pak Budi) yang sebenarnya satu orang, dan
--  pengepul tidak tahu warga itu dari padukuhan mana.
--
--  ATURAN BISNIS YANG DITERAPKAN
--  -----------------------------
--    Daftar mandiri     -> akun berstatus "belum" terverifikasi.
--                          Warga tetap bisa masuk, melihat harga sampah
--                          dan peta pengepul, TETAPI setorannya belum
--                          dapat dicatat.
--
--    Setoran pertama    -> pengepul mencocokkan orangnya, melengkapi
--                          alamat, lalu menandai "terverifikasi".
--
--    Ditambah pengepul  -> langsung "terverifikasi", karena petugas
--                          sudah bertatap muka dengan warganya.
--
--  Dengan begitu duplikat mirip tersaring oleh penilaian petugas, warga
--  tanpa HP tetap terlayani, dan alamat dipastikan terisi.
--
--  CATATAN
--  -------
--  Kolom dibuat berdefault 'belum' (gagal ke sisi aman): jalur kode yang
--  lupa menetapkan status tidak akan diam-diam membuat akun terverifikasi.
--  Seluruh akun yang SUDAH ada ditandai terverifikasi, karena mereka
--  memang sudah berjalan sebelum aturan ini diberlakukan.
--
--  Lakukan backup database sebelum menjalankan.
-- =====================================================================

ALTER TABLE `account`
  ADD COLUMN IF NOT EXISTS `status_verifikasi`
      ENUM('belum','terverifikasi') NOT NULL DEFAULT 'belum' AFTER `role`;

ALTER TABLE `account`
  ADD COLUMN IF NOT EXISTS `id_verifikator` INT(11) NULL DEFAULT NULL AFTER `status_verifikasi`;

ALTER TABLE `account`
  ADD COLUMN IF NOT EXISTS `tanggal_verifikasi` TIMESTAMP NULL DEFAULT NULL AFTER `id_verifikator`;

ALTER TABLE `account`
  ADD KEY IF NOT EXISTS `idx_status_verifikasi` (`status_verifikasi`);

-- Petugas yang melakukan verifikasi. ON DELETE SET NULL: bila akun
-- petugasnya dihapus, catatan verifikasi warga tidak ikut hilang.
ALTER TABLE `account`
  ADD CONSTRAINT `acc_verifikator` FOREIGN KEY IF NOT EXISTS (`id_verifikator`)
      REFERENCES `account` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE;

-- Akun lama dianggap sudah sah: mereka berjalan sebelum aturan ini ada.
UPDATE `account`
   SET `status_verifikasi` = 'terverifikasi'
 WHERE `status_verifikasi` = 'belum';
