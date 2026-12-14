-- =====================================================================
--  AKUN SUPER ADMIN PERTAMA (instalasi baru)
--  Masuk dengan:  No HP 080000000000  ·  kata sandi GantiSegera123
--  SEGERA ganti kata sandi setelah masuk pertama kali (menu Ganti Password),
--  lalu ubah nomor HP akun ini ke nomor perangkat kalurahan.
-- =====================================================================
USE `tabungansampahku`;
INSERT INTO `account` (nama, password, no_hp, alamat, role, status_verifikasi)
VALUES ('Kalurahan Karangsewu', '$2y$10$SKldJdu0c9jtLOlBOXykhONNyDRv8Z3ooZSjBLHhllX81JPRokfbC', '080000000000', 'Kalurahan Karangsewu', 'super_admin', 'terverifikasi');
