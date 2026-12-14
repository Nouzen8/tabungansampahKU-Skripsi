<?php
$host     = "localhost";   // biasanya 'localhost' di XAMPP/Laragon
$user     = "root";        // default XAMPP user = root
$password = "";            // default XAMPP password = kosong
$dbname   = "tabungansampahku"; // ganti sesuai nama database

// Membuat koneksi
$conn = mysqli_connect($host, $user, $password, $dbname);

/**
 * Mencatat perubahan harga jenis sampah ke tabel `riwayat_harga`.
 *
 * Diletakkan di sini karena harga bisa diubah dari DUA tempat:
 * dashboard Admin (admin.php) dan dashboard Super Admin (super_admin.php).
 * Kalau pencatatan hanya dipasang di salah satu, riwayatnya jadi bohong.
 *
 * Tidak mencatat apa pun bila harga tidak benar-benar berubah.
 * Kegagalan pencatatan sengaja tidak menggagalkan perubahan harga —
 * riwayat bersifat pelengkap, bukan syarat.
 *
 * @param mysqli   $conn
 * @param int      $id_jenis   jenis sampah yang harganya berubah
 * @param int      $harga_lama harga sebelum diubah
 * @param int      $harga_baru harga sesudah diubah
 * @param int|null $id_admin   akun yang melakukan perubahan
 * @return bool    true bila satu baris riwayat tersimpan
 */
if (!function_exists('catat_riwayat_harga')) {
  function catat_riwayat_harga($conn, $id_jenis, $harga_lama, $harga_baru, $id_admin = null) {
    $id_jenis   = (int)$id_jenis;
    $harga_lama = (int)$harga_lama;
    $harga_baru = (int)$harga_baru;
    if ($id_jenis <= 0 || $harga_lama === $harga_baru) return false;

    $id_admin = (int)$id_admin;
    if ($id_admin <= 0) $id_admin = null;

    $st = $conn->prepare(
      "INSERT INTO riwayat_harga (id_jenis, harga_lama, harga_baru, id_admin) VALUES (?, ?, ?, ?)"
    );
    if (!$st) return false;
    $st->bind_param("iiii", $id_jenis, $harga_lama, $harga_baru, $id_admin);
    return $st->execute();
  }
}

