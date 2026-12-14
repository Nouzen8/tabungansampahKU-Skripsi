-- =====================================================================
--  SKEMA AWAL tabungansampahku (untuk instalasi baru)
--  Diturunkan dari salinan basis data 4 Oktober 2026 (setelah migrasi 01-05).
--  Hanya struktur tabel serta data kategori dan jenis sampah yang disertakan.
--  Data akun, transaksi, saldo, penarikan, dan titik lokasi TIDAK disertakan
--  karena berisi nama dan nomor telepon orang.
--
--  Urutan instalasi (phpMyAdmin > tab SQL):
--    1. database/skema_awal.sql      (berkas ini; membuat basis data tabungansampahku)
--    2. migrasi_06_pulihkan_nama_jenis.sql
--    3. migrasi_07_berat_desimal.sql
--    4. database/akun_awal.sql       (akun super admin pertama)
-- =====================================================================
-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: localhost    Database: tabungansampahku
-- ------------------------------------------------------
-- Server version	10.4.32-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Current Database: `tabungansampahku`
--

CREATE DATABASE /*!32312 IF NOT EXISTS*/ `tabungansampahku` /*!40100 DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci */;

USE `tabungansampahku`;

--
-- Table structure for table `account`
--

DROP TABLE IF EXISTS `account`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `account` (
  `id_user` int(11) NOT NULL AUTO_INCREMENT,
  `nama` varchar(200) NOT NULL,
  `password` varchar(200) NOT NULL,
  `no_hp` varchar(15) NOT NULL,
  `alamat` varchar(100) NOT NULL,
  `role` enum('admin','user','super_admin') NOT NULL DEFAULT 'user',
  `status_verifikasi` enum('belum','terverifikasi') NOT NULL DEFAULT 'belum',
  `id_verifikator` int(11) DEFAULT NULL,
  `tanggal_verifikasi` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id_user`),
  UNIQUE KEY `no_hp` (`no_hp`),
  UNIQUE KEY `nama` (`nama`),
  KEY `idx_status_verifikasi` (`status_verifikasi`),
  KEY `acc_verifikator` (`id_verifikator`),
  CONSTRAINT `acc_verifikator` FOREIGN KEY (`id_verifikator`) REFERENCES `account` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `account`
--

LOCK TABLES `account` WRITE;
/*!40000 ALTER TABLE `account` DISABLE KEYS */;
/*!40000 ALTER TABLE `account` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `history`
--

DROP TABLE IF EXISTS `history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `history` (
  `id_history` int(50) NOT NULL AUTO_INCREMENT,
  `id_user` int(50) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `jumlah_setoran` int(50) NOT NULL,
  PRIMARY KEY (`id_history`),
  KEY `iduser` (`id_user`),
  KEY `jumlah_setoran` (`jumlah_setoran`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `history`
--

LOCK TABLES `history` WRITE;
/*!40000 ALTER TABLE `history` DISABLE KEYS */;
/*!40000 ALTER TABLE `history` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `jenis_sampah`
--

DROP TABLE IF EXISTS `jenis_sampah`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `jenis_sampah` (
  `id_jenis` int(10) NOT NULL AUTO_INCREMENT,
  `id_kategori` int(10) NOT NULL,
  `jenis` varchar(100) NOT NULL,
  `harga` int(10) NOT NULL,
  PRIMARY KEY (`id_jenis`),
  KEY `id_kat` (`id_kategori`),
  CONSTRAINT `id_kat` FOREIGN KEY (`id_kategori`) REFERENCES `kategori` (`id_kategori`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `jenis_sampah`
--

LOCK TABLES `jenis_sampah` WRITE;
/*!40000 ALTER TABLE `jenis_sampah` DISABLE KEYS */;
INSERT INTO `jenis_sampah` VALUES (1,1,'Botol PET',5500),(2,1,'HDPE (Jerigen, Botol',6000),(3,1,'PP (gelas plastik, s',4500),(4,1,'Kresek',1000),(5,1,'Plastik Keras (Mika,',3500),(6,2,'Kardus',2000),(7,2,'Kertas HVS',1500),(8,2,'Kertas Koran',1000),(9,2,'Buku Tulis',3500),(10,2,'Majalah, Brosur, Ker',3500),(11,3,'Kaleng Alumunium',7500),(12,3,'Besi Bekas (Paku, Se',8500),(13,3,'Aluminium',8000),(14,3,'Tembaga (kabel listr',5500),(15,3,'Kuningan (Perunggu, ',6500),(16,4,'Botol Kaca',3500),(17,4,'Pecahan Kaca',2500),(18,4,'Kaca Warna (Tanpa Kr',3500),(19,6,'Minyak Jelantah',1000),(20,6,'Aki Bekas',4500),(21,5,'Laptop Rusak',6500),(22,6,'Ban Bekas',3500),(23,6,'Tekstil (Baju Bekas)',5500),(30,2,'Bungkus Rokok',1000);
/*!40000 ALTER TABLE `jenis_sampah` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `kategori`
--

DROP TABLE IF EXISTS `kategori`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `kategori` (
  `id_kategori` int(50) NOT NULL AUTO_INCREMENT,
  `kategori` varchar(50) NOT NULL DEFAULT 'Plastik',
  PRIMARY KEY (`id_kategori`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `kategori`
--

LOCK TABLES `kategori` WRITE;
/*!40000 ALTER TABLE `kategori` DISABLE KEYS */;
INSERT INTO `kategori` VALUES (1,'Plastik'),(2,'Kertas'),(3,'Logam'),(4,'Kaca'),(5,'Elektronik'),(6,'Lain-lain');
/*!40000 ALTER TABLE `kategori` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `location_points`
--

DROP TABLE IF EXISTS `location_points`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `location_points` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `type` enum('Pengepul','TPS','Bank Sampah','Lainnya') NOT NULL DEFAULT 'Pengepul',
  `phone` varchar(20) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `lat` decimal(10,7) NOT NULL,
  `lng` decimal(10,7) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_active_type` (`active`,`type`),
  KEY `idx_lat_lng` (`lat`,`lng`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `location_points`
--

LOCK TABLES `location_points` WRITE;
/*!40000 ALTER TABLE `location_points` DISABLE KEYS */;
/*!40000 ALTER TABLE `location_points` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `penarikan`
--

DROP TABLE IF EXISTS `penarikan`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `penarikan` (
  `id_tarik` int(11) NOT NULL AUTO_INCREMENT,
  `id_user` int(11) NOT NULL,
  `id_admin` int(11) DEFAULT NULL,
  `jumlah` int(11) NOT NULL,
  `status` enum('pending','disetujui','ditolak') NOT NULL DEFAULT 'pending',
  `catatan` varchar(255) DEFAULT NULL,
  `tanggal_pengajuan` timestamp NOT NULL DEFAULT current_timestamp(),
  `tanggal_proses` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id_tarik`),
  KEY `id_user` (`id_user`),
  KEY `id_admin` (`id_admin`),
  KEY `status` (`status`),
  CONSTRAINT `penarikan_admin` FOREIGN KEY (`id_admin`) REFERENCES `account` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `penarikan_user` FOREIGN KEY (`id_user`) REFERENCES `account` (`id_user`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `penarikan`
--

LOCK TABLES `penarikan` WRITE;
/*!40000 ALTER TABLE `penarikan` DISABLE KEYS */;
/*!40000 ALTER TABLE `penarikan` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `riwayat_harga`
--

DROP TABLE IF EXISTS `riwayat_harga`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `riwayat_harga` (
  `id_riwayat` int(11) NOT NULL AUTO_INCREMENT,
  `id_jenis` int(10) NOT NULL,
  `harga_lama` int(10) NOT NULL,
  `harga_baru` int(10) NOT NULL,
  `id_admin` int(11) DEFAULT NULL,
  `tanggal` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id_riwayat`),
  KEY `idx_rh_jenis` (`id_jenis`),
  KEY `idx_rh_admin` (`id_admin`),
  CONSTRAINT `rh_admin` FOREIGN KEY (`id_admin`) REFERENCES `account` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `rh_jenis` FOREIGN KEY (`id_jenis`) REFERENCES `jenis_sampah` (`id_jenis`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `riwayat_harga`
--

LOCK TABLES `riwayat_harga` WRITE;
/*!40000 ALTER TABLE `riwayat_harga` DISABLE KEYS */;
/*!40000 ALTER TABLE `riwayat_harga` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `saldo`
--

DROP TABLE IF EXISTS `saldo`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `saldo` (
  `id_saldo` int(100) NOT NULL AUTO_INCREMENT,
  `id_user` int(100) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `saldo` int(100) NOT NULL,
  PRIMARY KEY (`id_saldo`),
  KEY `user_id` (`id_user`),
  KEY `name` (`nama`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `saldo`
--

LOCK TABLES `saldo` WRITE;
/*!40000 ALTER TABLE `saldo` DISABLE KEYS */;
/*!40000 ALTER TABLE `saldo` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `transaction`
--

DROP TABLE IF EXISTS `transaction`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `transaction` (
  `id_trans` int(100) NOT NULL AUTO_INCREMENT,
  `id_user` int(100) NOT NULL,
  `id_admin` int(11) DEFAULT NULL,
  `no_hp` varchar(15) NOT NULL,
  `id_jenis` int(10) NOT NULL,
  `tanggal` timestamp(6) NOT NULL DEFAULT current_timestamp(6),
  `jumlah_setoran` int(50) NOT NULL,
  `harga_satuan` int(10) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id_trans`),
  KEY `id_user` (`id_user`),
  KEY `no_hp` (`no_hp`),
  KEY `jenis` (`id_jenis`),
  KEY `idx_trans_admin` (`id_admin`),
  CONSTRAINT `jenis` FOREIGN KEY (`id_jenis`) REFERENCES `jenis_sampah` (`id_jenis`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `trans_admin` FOREIGN KEY (`id_admin`) REFERENCES `account` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `transaction`
--

LOCK TABLES `transaction` WRITE;
/*!40000 ALTER TABLE `transaction` DISABLE KEYS */;
/*!40000 ALTER TABLE `transaction` ENABLE KEYS */;
UNLOCK TABLES;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-10-04 23:02:23
