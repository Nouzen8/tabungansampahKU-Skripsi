-- =====================================================================
--  MIGRASI 07 — Berat setoran desimal
--  Database : tabungansampahku
--  Tanggal  : 2026-12-14
--
--  LATAR BELAKANG
--  --------------
--  Uji penerimaan pengguna 12 Desember 2026, catatan penguji peran admin
--  (pengepul): "penimbangan per kilonya diganti desimal, soalnya masih
--  bilangan bulat". Kolom jumlah_setoran bertipe INT, sehingga setoran
--  2,5 kg tidak dapat dicatat apa adanya.
--
--  PERUBAHAN
--  ---------
--    transaction.jumlah_setoran  INT  ->  DECIMAL(10,2)
--
--  Data lama berupa bilangan bulat dan tetap utuh (4 menjadi 4.00).
--  Nilai rupiah setiap setoran = ROUND(jumlah_setoran * harga_satuan),
--  dibulatkan ke rupiah terdekat. Aturan yang sama dipakai di berat.php,
--  sehingga saldo, mutasi saldo, dan laporan tetap saling cocok.
--  Untuk data lama hasil perkaliannya sudah bulat, jadi tidak ada saldo
--  yang berubah.
--
--  CARA MENJALANKAN
--  ----------------
--  phpMyAdmin -> pilih basis data tabungansampahku -> tab SQL -> tempel
--  seluruh isi berkas ini -> Kirim. Buat cadangan (Ekspor) lebih dahulu.
-- =====================================================================

ALTER TABLE `transaction`
  MODIFY `jumlah_setoran` DECIMAL(10,2) NOT NULL;

-- ---------------------------------------------------------------------
--  PEMERIKSAAN: saldo tersimpan dibandingkan dengan saldo yang dihitung
--  ulang dari transaksi dan penarikan yang disetujui. Kolom selisih
--  seharusnya 0 untuk semua nasabah.
-- ---------------------------------------------------------------------
SELECT a.id_user, a.nama,
       COALESCE(s.saldo, 0) AS saldo_tersimpan,
       COALESCE(t.masuk, 0) - COALESCE(p.keluar, 0) AS saldo_hitung,
       COALESCE(s.saldo, 0) - (COALESCE(t.masuk, 0) - COALESCE(p.keluar, 0)) AS selisih
FROM account a
LEFT JOIN saldo s ON s.id_user = a.id_user
LEFT JOIN (SELECT id_user, SUM(ROUND(jumlah_setoran * harga_satuan)) AS masuk
           FROM `transaction` GROUP BY id_user) t ON t.id_user = a.id_user
LEFT JOIN (SELECT id_user, SUM(jumlah) AS keluar
           FROM penarikan WHERE status = 'disetujui' GROUP BY id_user) p ON p.id_user = a.id_user
WHERE a.role = 'user';
