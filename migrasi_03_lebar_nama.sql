-- =====================================================================
--  MIGRASI 03 — Melebarkan kolom nama jenis & kategori sampah
--  Database : tabungansampahku
--  Tanggal  : 2026-09-22
--
--  LATAR BELAKANG
--  --------------
--  Kolom `jenis_sampah.jenis` dibatasi VARCHAR(20). Batas itu terlalu
--  sempit untuk nama jenis sampah yang lazim dipakai bank sampah,
--  sehingga MySQL memotong nama saat disimpan. Delapan jenis tersimpan
--  terpotong di tengah kata:
--
--     "HDPE (Jerigen, Botol"     "PP (gelas plastik, s"
--     "Plastik Keras (Mika,"     "Majalah, Brosur, Ker"
--     "Besi Bekas (Paku, Se"     "Tembaga (kabel listr"
--     "Kuningan (Perunggu, "     "Kaca Warna (Tanpa Kr"
--
--  Nama terpotong itu muncul apa adanya di dropdown transaksi, di
--  riwayat, dan di seluruh berkas laporan CSV.
--
--  PENTING
--  -------
--  Melebarkan kolom TIDAK mengembalikan huruf yang sudah hilang —
--  teksnya sudah tidak ada di database. Setelah migrasi ini, nama
--  lengkapnya perlu diketik ulang lewat menu Jenis Sampah. Yang
--  dipastikan migrasi ini adalah nama panjang tidak terpotong lagi
--  ke depannya.
--
--  Kategori ikut dilebarkan dengan alasan yang sama, meski datanya
--  sekarang belum ada yang terpotong.
-- =====================================================================

ALTER TABLE `jenis_sampah`
  MODIFY `jenis` VARCHAR(100) NOT NULL;

ALTER TABLE `kategori`
  MODIFY `kategori` VARCHAR(50) NOT NULL DEFAULT 'Plastik';
