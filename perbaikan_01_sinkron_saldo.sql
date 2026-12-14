-- =====================================================================
--  PERBAIKAN DATA 01 — Menyamakan saldo dengan riwayat transaksi
--  Database : tabungansampahku
--  Tanggal  : 2026-09-23
--
--  LATAR BELAKANG
--  --------------
--  Sebelum kolom `harga_satuan` ditambahkan (migrasi 01), nilai sebuah
--  transaksi selalu dihitung ulang memakai harga TERBARU. Akibatnya,
--  ketika transaksi lama diedit atau dihapus setelah harga berubah,
--  saldo nasabah dikurangi memakai angka yang berbeda dari yang dulu
--  ditambahkan. Saldo pun perlahan melenceng dari riwayatnya.
--
--  Penyebabnya sudah ditutup, tetapi selisih yang terlanjur terjadi
--  masih tersimpan pada tiga akun. Skrip ini menyelaraskannya.
--
--  RUMUS
--  -----
--      saldo = total nilai seluruh setoran
--            - total penarikan yang sudah disetujui
--
--  Nilai setoran memakai `harga_satuan` (harga pada saat setoran
--  dicatat), bukan harga hari ini, sehingga hasilnya stabil meski
--  daftar harga berubah lagi di kemudian hari.
--
--  CATATAN PENTING
--  ---------------
--  Skrip ini MENIMPA kolom saldo. Jalankan hanya setelah memastikan
--  data transaksi memang sumber kebenarannya — pada proyek ini data
--  tersebut adalah data uji coba, sehingga aman disamakan.
--  Untuk data produksi, selisihnya harus divalidasi pengelola bank
--  sampah lebih dulu, karena bisa jadi ada setoran tunai atau koreksi
--  manual yang sah tetapi tidak pernah tercatat sebagai transaksi.
--
--  Lakukan backup database sebelum menjalankan.
-- =====================================================================

UPDATE saldo s
JOIN account a ON a.id_user = s.id_user AND a.role = 'user'
SET s.saldo =
      COALESCE((SELECT SUM(t.jumlah_setoran * t.harga_satuan)
                FROM `transaction` t
                WHERE t.id_user = s.id_user), 0)
    - COALESCE((SELECT SUM(p.jumlah)
                FROM penarikan p
                WHERE p.id_user = s.id_user AND p.status = 'disetujui'), 0);
