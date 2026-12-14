-- ============================================================
--  MIGRASI 06 — Melengkapi nama jenis sampah yang terpotong
-- ============================================================
--
--  LATAR BELAKANG
--  Kolom `jenis_sampah`.`jenis` semula berjenis varchar(20).
--  Delapan nama yang lebih panjang dari itu terpangkas tepat di
--  karakter ke-20 ketika pertama kali dimasukkan, menghasilkan
--  teks menggantung seperti 'Tembaga (kabel listr' dan
--  'Besi Bekas (Paku, Se' — lengkap dengan tanda kurung yang
--  tidak pernah tertutup.
--
--  Pemotongan itu terjadi tanpa pesan galat apa pun karena
--  sql_mode pada server ini tidak memuat STRICT_TRANS_TABLES.
--  Tanpa mode ketat, MySQL memangkas kelebihan huruf secara
--  diam-diam alih-alih menolak perintahnya, sehingga pembuat
--  sistem tidak punya cara untuk mengetahui datanya tergerus.
--  Lebar kolomnya sendiri sudah dibetulkan menjadi varchar(100)
--  oleh migrasi 03, jadi berkas ini hanya mengisi ulang teksnya.
--
--  SEBERAPA SAHIH NAMA DI BAWAH INI
--  Teks aslinya TIDAK dapat dipulihkan: seluruh berkas dump yang
--  ada di proyek ini dibuat setelah pemotongan terjadi, sehingga
--  semuanya sudah membawa versi terpangkas. Yang tersisa hanyalah
--  20 karakter pertama — dan justru itu petunjuknya, karena ia
--  menyebutkan huruf-huruf awal kata yang hilang.
--
--  Lima nama pertama di bawah direkonstruksi dengan dasar huruf:
--    'listr' -> listrik          (tidak ada kata lain yang masuk)
--    'Se'    -> Seng             (pasangan lazim paku pada rosok besi)
--    'Ker'   -> Kertas           (kelompoknya memang kertas)
--    's'     -> sedotan          (PP = gelas air mineral & sedotan)
--    'Botol' -> Botol Sampo      (HDPE memang jerigen & botol sampo)
--
--  Tiga nama terakhir terpotong tepat di koma atau spasi,
--  sehingga TIDAK meninggalkan satu huruf pun sebagai petunjuk.
--  Untuk ketiganya nama sengaja DIPENDEKKAN, bukan dikarang:
--  lebih baik menyebut lebih sedikit daripada mencantumkan isi
--  yang tidak pernah diketahui — terutama karena daftar ini
--  sekarang tercetak di halaman beranda yang dibaca warga.
--
--  Catatan ejaan: pada baris 18 penulis aslinya mengetik 'Kr',
--  yang berarti ejaannya "Kramik". Nama itu dipendekkan menjadi
--  'Kaca Warna' saja, jadi persoalan ejaan tersebut tidak ikut
--  terbawa ke halaman publik.
--
--  Nama yang benar menurut daftar harga di meja timbang tetap
--  lebih sahih daripada rekonstruksi ini. Bila daftar itu
--  tersedia, perbarui saja lewat menu jenis sampah di dashboard
--  admin — setiap perubahan harga di sana sudah tercatat pada
--  tabel riwayat_harga.
--
--  MENGAPA AMAN
--  Yang berubah hanya kolom `jenis`, yaitu label yang
--  ditampilkan. Tabel `transaction` merujuk `id_jenis`, bukan
--  namanya, dan nominal setiap setoran disimpan pada
--  `harga_satuan`. Jadi tidak ada transaksi, harga, maupun saldo
--  yang ikut berubah.
--
--  Setiap perintah menyertakan nama lamanya pada klausa WHERE.
--  Dengan begitu berkas ini aman dijalankan berulang kali — pada
--  jalan kedua tidak ada baris yang cocok, sehingga tidak ada
--  yang tertimpa — dan tidak mungkin salah sasaran bila nama
--  tersebut sudah pernah diperbaiki secara manual.
--
--  CARA PAKAI
--    mysqldump -u root --databases tabungansampahku > backup.sql
--    mysql -u root tabungansampahku < migrasi_06_pulihkan_nama_jenis.sql
-- ============================================================

-- ---- Direkonstruksi dengan dasar huruf ----

UPDATE `jenis_sampah` SET `jenis` = 'Tembaga (kabel listrik)'
 WHERE `id_jenis` = 14 AND `jenis` = 'Tembaga (kabel listr';

UPDATE `jenis_sampah` SET `jenis` = 'Besi Bekas (Paku, Seng)'
 WHERE `id_jenis` = 12 AND `jenis` = 'Besi Bekas (Paku, Se';

UPDATE `jenis_sampah` SET `jenis` = 'Majalah, Brosur, Kertas Campur'
 WHERE `id_jenis` = 10 AND `jenis` = 'Majalah, Brosur, Ker';

UPDATE `jenis_sampah` SET `jenis` = 'PP (gelas plastik, sedotan)'
 WHERE `id_jenis` = 3  AND `jenis` = 'PP (gelas plastik, s';

UPDATE `jenis_sampah` SET `jenis` = 'HDPE (Jerigen, Botol Sampo)'
 WHERE `id_jenis` = 2  AND `jenis` = 'HDPE (Jerigen, Botol';

-- ---- Dipendekkan karena tidak ada petunjuk huruf ----

UPDATE `jenis_sampah` SET `jenis` = 'Plastik Keras (Mika)'
 WHERE `id_jenis` = 5  AND `jenis` = 'Plastik Keras (Mika,';

UPDATE `jenis_sampah` SET `jenis` = 'Kuningan & Perunggu'
 WHERE `id_jenis` = 15 AND `jenis` = 'Kuningan (Perunggu, ';

UPDATE `jenis_sampah` SET `jenis` = 'Kaca Warna'
 WHERE `id_jenis` = 18 AND `jenis` = 'Kaca Warna (Tanpa Kr';

-- ---- Pemeriksaan hasil ----
-- Harapan: tidak ada lagi nama yang panjangnya tepat 20 karakter
-- sekaligus memiliki tanda kurung buka tanpa penutup.
SELECT j.`id_jenis`,
       k.`kategori`,
       j.`jenis`,
       CHAR_LENGTH(j.`jenis`) AS `panjang`,
       j.`harga`
  FROM `jenis_sampah` j
  LEFT JOIN `kategori` k ON k.`id_kategori` = j.`id_kategori`
 WHERE j.`id_jenis` IN (2, 3, 5, 10, 12, 14, 15, 18)
 ORDER BY j.`id_jenis`;
