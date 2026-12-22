<?php
ob_start();
session_start();
require 'koneksi.php';

$register_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nama     = trim($_POST['nama'] ?? '');
    $no_hp    = trim($_POST['no_hp'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $alamat   = trim($_POST['alamat'] ?? '');   // boleh kosong, dilengkapi saat verifikasi

    // Normalisasi nomor HP: buang non-digit (opsional)
    $no_hp_digits = preg_replace('/\D+/', '', $no_hp);

    // ---- Validasi dasar ----
    if ($nama === '' || $no_hp === '' || $password === '') {
        $register_error = "Semua field wajib diisi!";
    } elseif (strlen($password) < 6) {
        $register_error = "Password minimal 6 karakter.";
    } elseif (strlen($no_hp_digits) < 8) {
        $register_error = "Nomor HP tidak valid.";
    }

    if ($register_error === '') {
        // Cek duplikasi no_hp
        $stmt_check = $conn->prepare("SELECT id_user FROM account WHERE no_hp = ? LIMIT 1");
        $stmt_check->bind_param("s", $no_hp);
        $stmt_check->execute();
        $res_check = $stmt_check->get_result();

        if ($res_check && $res_check->num_rows > 0) {
            $register_error = "Nomor HP sudah terdaftar!";
        }
    }

    /* Kolom `nama` pada tabel account bersifat UNIQUE, tetapi sebelumnya
       tidak pernah diperiksa di sini — hanya no_hp. Akibatnya nama kembar
       membuat simpanan gagal dan warga hanya melihat pesan "Terjadi
       kesalahan saat registrasi", tanpa pernah tahu sebabnya. */
    if ($register_error === '') {
        $cek_nama = $conn->prepare("SELECT id_user FROM account WHERE nama = ? LIMIT 1");
        $cek_nama->bind_param("s", $nama);
        $cek_nama->execute();
        $res_nama = $cek_nama->get_result();
        if ($res_nama && $res_nama->num_rows > 0) {
            $register_error = "Nama ini sudah dipakai. Tambahkan nama padukuhan atau nama belakang agar berbeda, misalnya \"Budi Dalen\".";
        }
    }

    if ($register_error === '') {
        /* Kolom `alamat` berjenis NOT NULL tanpa nilai bawaan. INSERT lama
           tidak menyertakannya, sehingga hanya berhasil di MySQL yang mode
           ketatnya mati. Di server dengan STRICT_TRANS_TABLES — bawaan MySQL
           modern dan kebanyakan hosting — seluruh pendaftaran mandiri akan
           gagal. Karena itu alamat kini selalu ikut dikirim.

           status_verifikasi diisi 'belum': akun hasil pendaftaran mandiri
           baru sah menyetor setelah dicocokkan pengepul di meja timbang. */
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt_insert = $conn->prepare(
            "INSERT INTO account (nama, no_hp, alamat, password, role, status_verifikasi)
             VALUES (?, ?, ?, ?, 'user', 'belum')"
        );
        $stmt_insert->bind_param("ssss", $nama, $no_hp, $alamat, $hash);

        if ($stmt_insert->execute()) {
            // Flag agar login.php otomatis buka tab "Masuk" + tampilkan alert
            $_SESSION['registered_ok'] = 1;
            header('Location: login.php?registered=1');
            exit();
        } else {
            $register_error = "Terjadi kesalahan saat registrasi. Coba lagi.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Bank Sampah Karangsewu - Daftar</title>
  <link rel="stylesheet" href="login.css?v=6">
  <!-- Mode gelap diterapkan SEBELUM halaman digambar agar tidak berkedip putih -->
  <script>(function(){try{var t=localStorage.getItem('tema');if(t!=='terang'&&(t==='gelap'||matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('tema-gelap','dark-mode');}}catch(e){}})();</script>
  <link rel="stylesheet" href="tema.css?v=2"/>
  <link rel="stylesheet" href="mobile.css?v=4"/>
  <link rel="stylesheet" href="desain.css?v=1"/></head>
<body>
  <button type="button" class="tombol-tema tombol-tema--pojok" title="Ganti mode gelap"></button>

<div class="container">
  <!-- Kiri -->
  <div class="left">
    <a href="home.php" class="back-btn">← Kembali ke Beranda</a>
    <div class="content">
      <div class="logo">🌱 Bank Sampah <br><small>Desa Karangsewu</small></div>
      <h1>Bersama Membangun Desa Hijau & Berkelanjutan</h1>
      <p>Kelola sampah dengan bijak, raih nilai ekonomi, dan ciptakan lingkungan yang bersih serta sehat.</p>
      <ul>
        <li>♻️ Sistem pengelolaan sampah yang efisien</li>
        <li>🌍 Kontribusi nyata untuk lingkungan</li>
        <li>🤝 Komunitas yang peduli dan saling mendukung</li>
      </ul>
    </div>
  </div>

  <!-- Kanan -->
  <div class="right">
    <!-- Dulu di sini hanya ada satu tombol "Daftar" yang tidak melakukan
         apa-apa saat diklik. Kini keduanya tautan antar halaman, sehingga
         pengunjung bisa berpindah dari sini. -->
    <div class="tabs" aria-label="Masuk atau Daftar">
      <a href="login.php" class="tab">Masuk</a>
      <a href="register.php" class="tab active" aria-current="page">Daftar</a>
    </div>

    <form id="registerForm" class="form active" method="POST" novalidate>
      <h2>Bergabung dengan Kami</h2>
      <p>Daftarkan diri Anda untuk memulai</p>

      <input type="text"   name="nama"     placeholder="Nama Lengkap" required autocomplete="name" maxlength="200" />
      <input type="text"   name="no_hp"    placeholder="Nomor HP" required inputmode="numeric" autocomplete="tel" maxlength="15" />
      <input type="text"   name="alamat"   placeholder="Padukuhan / alamat (boleh dikosongi)" autocomplete="street-address" maxlength="100" />
      <input type="password" name="password" placeholder="Minimal 6 karakter" required autocomplete="new-password" />

      <button type="submit" class="btn">Daftar Sekarang</button>

      <!-- Warga perlu tahu sejak awal bahwa akunnya belum langsung bisa
           dipakai menyetor, supaya tidak bingung saat pertama datang. -->
      <p style="margin-top:14px; padding:12px 14px; background:#eef6ee; border-left:4px solid #2e7d32; border-radius:8px; font-size:13px; line-height:1.6; color:#1b3a22;">
        Setelah mendaftar, Anda sudah bisa masuk untuk melihat harga sampah dan lokasi pengepul.
        <strong>Setoran pertama Anda akan dicocokkan lebih dulu oleh pengepul</strong> — cukup datang
        membawa sampah, petugas akan menyelesaikan verifikasinya di tempat.
      </p>

      <!-- Pasangan dari tautan "Daftar di sini" pada login.php, supaya
           warga yang ternyata sudah punya akun tidak buntu di halaman ini. -->
      <p style="margin-top:16px; text-align:center; font-size:14px;">
        Sudah punya akun?
        <a href="login.php" style="color:#2e7d32; font-weight:700;">Masuk di sini</a>
      </p>

      <?php if ($register_error): ?>
        <p class="error-msg" style="margin-top:10px;"><?= htmlspecialchars($register_error) ?></p>
      <?php endif; ?>
    </form>
  </div>
</div>

<!-- Boleh pakai login.js untuk efek tombol & toggle mata password -->
<script src="login.js?v=5"></script>
<script src="tema.js?v=1"></script>
</body>
</html>
