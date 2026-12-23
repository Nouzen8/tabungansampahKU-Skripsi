<?php
/* -------------------------------------------------------
   USER DASHBOARD — Bank Sampah Karangsewu
   UI + API ringan (?action=...)
-------------------------------------------------------*/

/* ===== Session cookie di-root (/) agar lintas folder ===== */
if (PHP_VERSION_ID >= 70300) {
  session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => false,   // true jika sudah HTTPS
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
} else {
  session_set_cookie_params(0, '/');
}
if (session_status() === PHP_SESSION_NONE) session_start();

require 'koneksi.php';
require_once 'berat.php';

/* ==== Guard: wajib login role user ==== */
if (!isset($_SESSION['id_user']) || ($_SESSION['role'] ?? '') !== 'user') {
  header("Location: login.php");
  exit();
}
$id_user = (int)$_SESSION['id_user'];

/* ==== Helpers ==== */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function out_json($a){ header('Content-Type: application/json; charset=utf-8'); echo json_encode($a); exit(); }

/* ==== Konsep Deposito: saldo baru bisa ditarik 30 hari sejak setoran pertama ==== */
function withdrawal_eligibility($conn, $id_user){
  $saldo = 0;
  if ($st = $conn->prepare("SELECT saldo FROM saldo WHERE id_user=? LIMIT 1")) {
    $st->bind_param("i", $id_user);
    $st->execute(); $st->bind_result($s);
    if ($st->fetch()) $saldo = (int)$s;
    $st->close();
  }

  /* Kunci deposito dihitung seluruhnya dengan jam basis data. Waktu setoran
     disimpan oleh NOW() milik MySQL (jam Windows, WIB), sedangkan PHP di
     XAMPP memakai zona waktu bawaan php.ini (Europe/Berlin) bila tidak
     diatur. Membandingkan strtotime() atas teks waktu basis data dengan
     time() milik PHP membuat kunci terbuka enam jam terlambat; selisih ini
     ditemukan saat uji batas 30 x 24 jam pada 22 Desember 2026. */
  $first_tx = null; $unlock_at = null; $unlocked = false; $sisa_detik = null;
  if ($st = $conn->prepare("SELECT MIN(tanggal),
                                   MIN(tanggal) + INTERVAL 30 DAY,
                                   NOW() >= MIN(tanggal) + INTERVAL 30 DAY,
                                   TIMESTAMPDIFF(SECOND, NOW(), MIN(tanggal) + INTERVAL 30 DAY)
                              FROM `transaction` WHERE id_user=?")) {
    $st->bind_param("i", $id_user);
    $st->execute(); $st->bind_result($ft, $ua, $ul, $sd);
    if ($st->fetch() && $ft !== null) {
      $first_tx = $ft; $unlock_at = substr((string)$ua, 0, 19);
      $unlocked = (int)$ul === 1; $sisa_detik = max(0, (int)$sd);
    }
    $st->close();
  }

  $unlock_date = $unlock_at ? substr($unlock_at, 0, 10) : null;
  $days_left   = null;
  if ($first_tx) {
    /* Tenggang dihitung 30 x 24 jam sampai tingkat menit, jadi warga
       perlu tahu JAM-nya juga, bukan hanya tanggal. */
    $days_left = $unlocked ? 0 : (int)ceil($sisa_detik / 86400);
  }

  /* Pengajuan yang masih menunggu. Disertakan di sini agar halaman
     Tarik Saldo dapat langsung menjelaskan mengapa tombol dinonaktifkan
     tanpa harus menunggu riwayat pengajuan selesai dimuat. */
  $pending_count = 0; $pending_jumlah = 0;
  if ($st = $conn->prepare("SELECT COUNT(*), COALESCE(SUM(jumlah),0) FROM penarikan WHERE id_user=? AND status='pending'")) {
    $st->bind_param("i", $id_user);
    $st->execute(); $st->bind_result($pc, $pj);
    if ($st->fetch()) { $pending_count = (int)$pc; $pending_jumlah = (int)$pj; }
    $st->close();
  }

  return [
    'saldo'          => $saldo,
    'first_tx'       => $first_tx,
    'unlocked'       => $unlocked,
    'sisa_detik'     => $sisa_detik,
    'unlock_date'    => $unlock_date,
    'unlock_at'      => $unlock_at,
    'days_left'      => $days_left,
    'pending_count'  => $pending_count,
    'pending_jumlah' => $pending_jumlah,
  ];
}

/* ==== Riwayat mutasi saldo ====
   Menyusun mutasi dari dua sumber yang sudah ada, tanpa tabel baru:
     - setoran (transaction)         -> masuk  = berat x harga_satuan
     - penarikan berstatus disetujui -> keluar = jumlah
   Tabel mutasi tersendiri sengaja tidak dibuat: isinya bisa berbeda dari
   tabel transaksi/penarikan bila salah satunya disunting, sehingga ada
   dua "kebenaran". Dengan cara ini mutasi selalu turunan dari data asli.

   $rows harus sudah urut naik menurut waktu. Fungsi ini hanya menghitung
   saldo berjalan, sehingga dapat diuji tanpa basis data. */
function hitung_mutasi(array $rows){
  $saldo = 0; $out = [];
  foreach ($rows as $r) {
    $masuk  = (int)($r['masuk']  ?? 0);
    $keluar = (int)($r['keluar'] ?? 0);
    $saldo += $masuk - $keluar;
    $r['masuk'] = $masuk; $r['keluar'] = $keluar; $r['saldo'] = $saldo;
    $out[] = $r;
  }
  return ['rows' => $out, 'saldo_akhir' => $saldo];
}

/* =======================================================
   API ringan (JSON/CSV) — gunakan ?action=...
======================================================= */
if (isset($_GET['action'])) {
  $action = $_GET['action'];

  // 1) Statistik (saldo, total transaksi, jenis terbanyak)
  if ($action === 'getStats') {
    // saldo
    $saldo = 0.0;
    if ($st = $conn->prepare("SELECT saldo FROM saldo WHERE id_user=? LIMIT 1")) {
      $st->bind_param("i", $id_user);
      $st->execute();
      $st->bind_result($saldo_db);
      if ($st->fetch()) $saldo = (float)$saldo_db;
      $st->close();
    }
    // total transaksi
    $total = 0;
    if ($st = $conn->prepare("SELECT COUNT(*) FROM `transaction` WHERE id_user=?")) {
      $st->bind_param("i", $id_user);
      $st->execute(); $st->bind_result($c); if ($st->fetch()) $total = (int)$c;
      $st->close();
    }
    // jenis terbanyak
    $top = '-';
    $sql = "SELECT j.jenis, SUM(t.jumlah_setoran) kg
            FROM `transaction` t
            LEFT JOIN jenis_sampah j ON j.id_jenis=t.id_jenis
            WHERE t.id_user=?
            GROUP BY j.jenis
            ORDER BY kg DESC
            LIMIT 1";
    if ($st = $conn->prepare($sql)) {
      $st->bind_param("i", $id_user);
      $st->execute();
      $r = $st->get_result();
      if ($row = $r->fetch_assoc()) $top = $row['jenis'] ?? '-';
      $st->close();
    }
    out_json(['saldo'=>$saldo, 'total'=>$total, 'top'=>$top]);
  }

  // 1b) Info penarikan (saldo + status kunci deposito)
  if ($action === 'withdrawInfo') {
    out_json(withdrawal_eligibility($conn, $id_user));
  }

  // 1c) Ajukan penarikan saldo
  if ($action === 'requestWithdrawal' && $_SERVER['REQUEST_METHOD']==='POST') {
    $jumlah = (int)($_POST['jumlah'] ?? 0);
    if ($jumlah <= 0) out_json(['success'=>false,'error'=>'Jumlah tidak valid.']);

    $elig = withdrawal_eligibility($conn, $id_user);
    if (!$elig['unlocked']) out_json(['success'=>false,'error'=>'Saldo belum bisa ditarik. Tunggu 30 hari sejak setoran pertama.']);
    if ($jumlah > $elig['saldo']) out_json(['success'=>false,'error'=>'Jumlah melebihi saldo tersedia.']);

    $cek = $conn->prepare("SELECT COUNT(*) c FROM penarikan WHERE id_user=? AND status='pending'");
    $cek->bind_param("i",$id_user); $cek->execute();
    if ((int)$cek->get_result()->fetch_assoc()['c'] > 0) {
      out_json(['success'=>false,'error'=>'Masih ada pengajuan penarikan yang menunggu diproses pengepul.']);
    }

    $ins = $conn->prepare("INSERT INTO penarikan (id_user, jumlah, status, tanggal_pengajuan) VALUES (?, ?, 'pending', NOW())");
    $ins->bind_param("ii", $id_user, $jumlah);
    $ok = $ins->execute();
    out_json(['success'=>$ok, 'error'=>$ok ? null : $ins->error]);
  }

  // 1d) Riwayat pengajuan penarikan milik user
  // Nama pengepul yang memproses ikut diambil agar warga tahu kepada siapa
  // menanyakan pengajuan yang ditolak.
  if ($action === 'listWithdrawals') {
    $st = $conn->prepare("SELECT p.id_tarik, p.jumlah, p.status, p.catatan, p.tanggal_pengajuan, p.tanggal_proses,
                                 COALESCE(a.nama,'') AS diproses_oleh
                          FROM penarikan p
                          LEFT JOIN account a ON a.id_user = p.id_admin
                          WHERE p.id_user=? ORDER BY p.tanggal_pengajuan DESC");
    $st->bind_param("i", $id_user);
    $st->execute();
    out_json($st->get_result()->fetch_all(MYSQLI_ASSOC));
  }

  // 1e) Riwayat mutasi saldo (masuk, keluar, saldo berjalan)
  if ($action === 'listMutasi') {
    /* Penarikan memakai tanggal_proses karena saldo baru berkurang saat
       pengepul menyetujui, bukan saat warga mengajukan. Pada waktu yang
       sama persis, setoran didahulukan (urutan 'setor' < 'tarik'). */
    $sql = "SELECT 'setor' AS jenis_mutasi, t.id_trans AS ref, t.tanggal AS waktu,
                   j.jenis AS jenis_sampah, t.jumlah_setoran AS berat, t.harga_satuan,
                   ROUND(t.jumlah_setoran * t.harga_satuan) AS masuk, 0 AS keluar
            FROM `transaction` t
            LEFT JOIN jenis_sampah j ON j.id_jenis = t.id_jenis
            WHERE t.id_user = ?
            UNION ALL
            SELECT 'tarik', p.id_tarik, COALESCE(p.tanggal_proses, p.tanggal_pengajuan),
                   NULL, NULL, NULL, 0, p.jumlah
            FROM penarikan p
            WHERE p.id_user = ? AND p.status = 'disetujui'
            ORDER BY waktu ASC, jenis_mutasi ASC, ref ASC";
    $rows = [];
    if ($st = $conn->prepare($sql)) {
      $st->bind_param("ii", $id_user, $id_user);
      $st->execute();
      $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
      $st->close();
    }
    $hasil = hitung_mutasi($rows);

    // Pembanding: saldo yang tersimpan. Bila berbeda, ada transaksi yang
    // mengubah saldo tanpa tercatat (persamaan 3.2 tidak terpenuhi).
    $saldo_tersimpan = withdrawal_eligibility($conn, $id_user)['saldo'];
    out_json([
      'rows'            => array_reverse($hasil['rows']),   // terbaru di atas
      'saldo_akhir'     => $hasil['saldo_akhir'],
      'saldo_tersimpan' => $saldo_tersimpan,
      'cocok'           => $hasil['saldo_akhir'] === $saldo_tersimpan,
    ]);
  }

  // 2) Opsi jenis (dropdown filter)
  if ($action === 'jenisOptions') {
    $rs = $conn->query("SELECT id_jenis, jenis FROM jenis_sampah ORDER BY jenis ASC");
    $rows = $rs ? $rs->fetch_all(MYSQLI_ASSOC) : [];
    out_json($rows);
  }

  /* 2b) Daftar jenis sampah beserta harga yang BERLAKU SAAT INI.
     Warga perlu tahu berapa nilai sampah per kilogram sebelum menyetor —
     selama ini harga hanya diketahui pengepul. Dikelompokkan per kategori
     agar mudah dibaca.

     Catatan: ini harga yang berlaku hari ini. Nilai setoran yang sudah
     terjadi memakai harga saat setoran itu dicatat (kolom harga_satuan),
     jadi daftar ini tidak dipakai untuk menghitung ulang riwayat. */
  if ($action === 'hargaSampah') {
    $rs = $conn->query("
      SELECT j.id_jenis, j.jenis, j.harga, COALESCE(k.kategori,'Lainnya') AS kategori
      FROM jenis_sampah j
      LEFT JOIN kategori k ON k.id_kategori = j.id_kategori
      ORDER BY k.kategori ASC, j.harga DESC, j.jenis ASC
    ");
    out_json($rs ? $rs->fetch_all(MYSQLI_ASSOC) : []);
  }

  // 3) Daftar transaksi user (search + filter)
  if ($action === 'listTransactions') {
    $q     = trim($_GET['q'] ?? '');
    $jenis = (int)($_GET['jenis'] ?? 0);

    /* Kolom "nama_user" dihapus: query ini sudah dikunci ke t.id_user milik
       warga yang login, jadi isinya selalu namanya sendiri dan berulang di
       setiap baris. Tempatnya diisi nama pengepul yang mencatat setoran,
       yang jauh lebih berguna bagi warga. */
    /* harga_satuan adalah harga pada saat setoran dicatat, bukan harga hari
       ini. Karena itu nilai yang dilihat warga tidak berubah-ubah ketika
       pengelola memperbarui daftar harga. */
    $sql = "SELECT t.id_trans AS id_transaksi,
                   COALESCE(j.jenis,'-') AS jenis_sampah,
                   t.jumlah_setoran,
                   t.harga_satuan AS harga,
                   ROUND(t.jumlah_setoran * t.harga_satuan) AS nominal,
                   COALESCE(ad.nama,'-') AS dicatat_oleh,
                   t.tanggal
            FROM `transaction` t
            LEFT JOIN jenis_sampah j ON j.id_jenis=t.id_jenis
            LEFT JOIN account ad ON ad.id_user=t.id_admin
            WHERE t.id_user=?";
    $types='i'; $params=[$id_user];

    if ($jenis>0){ $sql.=" AND t.id_jenis=?"; $types.='i'; $params[]=$jenis; }
    /* Pencarian dulu memakai "a.nama LIKE ?" juga. Karena a.nama selalu nama
       warga itu sendiri, mencari namanya mengembalikan SEMUA baris dan
       mencari nama lain mengembalikan nol — menyesatkan. Kini hanya jenis
       sampah dan nama pengepul yang dicari. */
    if ($q!==''){
      $sql.=" AND (j.jenis LIKE ? OR ad.nama LIKE ?)";
      $types.='ss'; $like="%{$q}%"; $params[]=$like; $params[]=$like;
    }
    $sql.=" ORDER BY t.tanggal DESC, t.id_trans DESC";

    $st=$conn->prepare($sql);
    $st->bind_param($types, ...$params);
    $st->execute();
    $rows=$st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    out_json($rows);
  }

  // 4) Export CSV
  if ($action === 'exportCSV') {
    $q     = trim($_GET['q'] ?? '');
    $jenis = (int)($_GET['jenis'] ?? 0);

    // Kolom disamakan dengan tabel di layar agar berkas unduhan dan
    // tampilan tidak berbeda isi.
    $sql = "SELECT t.id_trans AS id_transaksi,
                   COALESCE(j.jenis,'-') AS jenis_sampah,
                   t.jumlah_setoran,
                   t.harga_satuan AS harga,
                   ROUND(t.jumlah_setoran * t.harga_satuan) AS nominal,
                   COALESCE(ad.nama,'-') AS dicatat_oleh,
                   t.tanggal
            FROM `transaction` t
            LEFT JOIN jenis_sampah j ON j.id_jenis=t.id_jenis
            LEFT JOIN account ad ON ad.id_user=t.id_admin
            WHERE t.id_user=?";
    $types='i'; $params=[$id_user];

    if ($jenis>0){ $sql.=" AND t.id_jenis=?"; $types.='i'; $params[]=$jenis; }
    if ($q!==''){
      $sql.=" AND (j.jenis LIKE ? OR ad.nama LIKE ?)";
      $types.='ss'; $like="%{$q}%"; $params[]=$like; $params[]=$like;
    }
    $sql.=" ORDER BY t.tanggal DESC, t.id_trans DESC";

    $st=$conn->prepare($sql);
    $st->bind_param($types, ...$params);
    $st->execute();
    $res=$st->get_result();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=riwayat_user_'.$id_user.'.csv');
    $out=fopen('php://output','w');
    fputs($out, "\xEF\xBB\xBF"); // penanda UTF-8 agar Excel tidak merusak huruf
    fputcsv($out, ['ID Transaksi','Jenis Sampah','Jumlah (kg)','Harga/kg','Nilai (Rp)','Dicatat Oleh','Tanggal']);
    $tKg = 0; $tRp = 0;
    while($r=$res->fetch_assoc()){
      $tKg += berat_db_ke_perseratus($r['jumlah_setoran']);
      $tRp += (int)$r['nominal'];
      fputcsv($out, [$r['id_transaksi'],$r['jenis_sampah'],$r['jumlah_setoran'],
                     $r['harga'],$r['nominal'],$r['dicatat_oleh'],$r['tanggal']]);
    }
    // Baris total agar berkas unduhan langsung bisa dicocokkan dengan saldo
    fputcsv($out, ['','TOTAL',perseratus_ke_teks($tKg),'',$tRp,'','']);
    fclose($out); exit();
  }

  // 5) Titik peta aktif
  if ($action === 'getPoints') {
    $rs = $conn->query("SELECT id,name,type,phone,address,lat,lng,active FROM location_points WHERE active=1 ORDER BY id DESC");
    $rows = $rs ? $rs->fetch_all(MYSQLI_ASSOC) : [];
    out_json($rows);
  }

  // 6) Ganti password
  if ($action === 'changePassword' && $_SERVER['REQUEST_METHOD']==='POST') {
    $old = $_POST['old_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    if (strlen(trim($new)) < 6) out_json(['success'=>false,'error'=>'Minimal 6 karakter.']);
    // user.js sudah menolak ini di sisi browser, tetapi pemeriksaan di sisi
    // server tetap perlu karena permintaan bisa dikirim langsung tanpa
    // melewati halaman. admin.php sudah punya penjagaan yang sama.
    if ($old === $new) out_json(['success'=>false,'error'=>'Password baru tidak boleh sama dengan password lama.']);

    // ambil password lama
    $st = $conn->prepare("SELECT password FROM account WHERE id_user=? LIMIT 1");
    $st->bind_param("i",$id_user);
    $st->execute(); $st->bind_result($pwd_db);
    if(!$st->fetch()){ $st->close(); out_json(['success'=>false,'error'=>'User tidak ditemukan.']); }
    $st->close();

    $valid = false;
    if (strpos($pwd_db,'$2y$')===0) { // hashed
      $valid = password_verify($old,$pwd_db);
    } else {
      $valid = hash_equals($pwd_db, $old); // legacy plaintext
    }
    if(!$valid) out_json(['success'=>false,'error'=>'Password lama salah.']);

    $hash = password_hash($new, PASSWORD_DEFAULT);
    $up = $conn->prepare("UPDATE account SET password=? WHERE id_user=?");
    $up->bind_param("si",$hash,$id_user);
    $ok = $up->execute();
    $up->close();
    out_json(['success'=>$ok]);
  }

  // default
  out_json(['error'=>'Invalid action']);
}

/* ====== Status verifikasi akun (untuk pemberitahuan di halaman) ======
   Akun hasil pendaftaran mandiri masuk berstatus 'belum'. Warga tetap bisa
   masuk dan melihat harga maupun peta, tetapi setorannya baru dapat dicatat
   setelah pengepul mencocokkan identitasnya di meja timbang. */
$sudah_verif = true;
if ($st = $conn->prepare("SELECT status_verifikasi FROM account WHERE id_user=? LIMIT 1")) {
  $st->bind_param("i", $id_user);
  $st->execute(); $st->bind_result($sv);
  if ($st->fetch()) $sudah_verif = ($sv === 'terverifikasi');
  $st->close();
}

/* ====== Initial saldo untuk render nilai awal kartu ====== */
$saldo = 0.0;
if ($st=$conn->prepare("SELECT saldo FROM saldo WHERE id_user=? LIMIT 1")){
  $st->bind_param("i",$id_user);
  $st->execute(); $st->bind_result($s);
  if($st->fetch()) $saldo=(float)$s;
  $st->close();
}

/* ====== Render Halaman ====== */
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1"/>
  <title>Dashboard User — Bank Sampah Karangsewu</title>
  <meta name="theme-color" content="#2e7d32"/>
  <link rel="icon" href="img/logoKP.png"/>

  <!-- Urutan CSS AdminLTE: Font Awesome -> AdminLTE -> plugin -> CSS kustom -->
  <link rel="stylesheet" href="assets/fonts/fonts.css"><!-- huruf Inter, sama dengan beranda -->
  <link rel="stylesheet" href="assets/fontawesome/css/all.min.css"/>
  <link rel="stylesheet" href="assets/adminlte/css/adminlte.min.css"/>
  <link rel="stylesheet" href="assets/leaflet/leaflet.css"/>
  <link rel="stylesheet" href="user_lte.css?v=2"/>
  <!-- Mode gelap diterapkan SEBELUM halaman digambar agar tidak berkedip putih -->
  <script>(function(){try{var t=localStorage.getItem('tema');if(t!=='terang'&&(t==='gelap'||matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('tema-gelap','dark-mode');}}catch(e){}})();</script>
  <link rel="stylesheet" href="tema.css?v=4"/>
  <link rel="stylesheet" href="mobile.css?v=4"/>
  <link rel="stylesheet" href="desain.css?v=1"/></head>

<body class="hold-transition sidebar-mini layout-fixed layout-navbar-fixed">
<div class="wrapper">

  <!-- ============================ NAVBAR ============================ -->
  <nav class="main-header navbar navbar-expand navbar-white navbar-light">
    <ul class="navbar-nav">
      <li class="nav-item">
        <a class="nav-link" data-widget="pushmenu" href="#" role="button" aria-label="Buka/tutup sidebar">
          <i class="fas fa-bars"></i>
        </a>
      </li>
      <li class="nav-item d-none d-sm-inline-block">
        <a href="home.php" class="nav-link">Beranda Situs</a>
      </li>
    </ul>

    <ul class="navbar-nav ml-auto">
      <li class="nav-item">
        <button type="button" class="tombol-tema nav-link" title="Ganti mode gelap">
          <i class="fas fa-moon"></i>
        </button>
      </li>      <li class="nav-item dropdown">
        <a class="nav-link" data-toggle="dropdown" href="#">
          <i class="far fa-user-circle mr-1"></i> <?= h($_SESSION['nama']) ?>
        </a>
        <div class="dropdown-menu dropdown-menu-right">
          <span class="dropdown-item dropdown-header">Nasabah</span>
          <div class="dropdown-divider"></div>
          <!-- Tombol ini yang didengarkan user.js untuk membuka modal -->
          <button type="button" class="dropdown-item" id="btnChangePass">
            <i class="fas fa-key mr-2"></i> Ganti Password
          </button>
          <div class="dropdown-divider"></div>
          <a href="logout.php" class="dropdown-item text-danger">
            <i class="fas fa-sign-out-alt mr-2"></i> Keluar
          </a>
        </div>
      </li>
    </ul>
  </nav>

  <!-- ============================ SIDEBAR =========================== -->
  <aside class="main-sidebar sidebar-dark-success elevation-4">
    <a href="#ikhtisar" class="brand-link" data-panel="ikhtisar">
      <i class="fas fa-leaf brand-image-icon"></i>
      <span class="brand-text font-weight-light">Karangsewu</span>
    </a>

    <div class="sidebar">
      <div class="user-panel mt-3 pb-3 mb-3 d-flex align-items-center">
        <div class="image"><i class="fas fa-user text-white"></i></div>
        <div class="info">
          <span class="d-block text-white"><?= h($_SESSION['nama']) ?></span>
          <small class="text-muted">Nasabah</small>
        </div>
      </div>

      <nav class="mt-2">
        <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu" data-accordion="false">
          <li class="nav-item">
            <a href="#ikhtisar" class="nav-link active" data-panel="ikhtisar">
              <i class="nav-icon fas fa-tachometer-alt"></i><p>Ikhtisar</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#riwayat" class="nav-link" data-panel="riwayat">
              <i class="nav-icon fas fa-receipt"></i><p>Riwayat Setoran</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#tarik" class="nav-link" data-panel="tarik">
              <i class="nav-icon fas fa-money-bill-wave"></i><p>Tarik Saldo</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#harga" class="nav-link" data-panel="harga">
              <i class="nav-icon fas fa-tags"></i><p>Harga Sampah</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#peta" class="nav-link" data-panel="peta">
              <i class="nav-icon fas fa-map-marked-alt"></i><p>Lokasi Pengepul</p>
            </a>
          </li>

          <li class="nav-header">AKUN</li>
          <li class="nav-item">
            <a href="logout.php" class="nav-link">
              <i class="nav-icon fas fa-sign-out-alt text-danger"></i><p>Keluar</p>
            </a>
          </li>
        </ul>
      </nav>
    </div>
  </aside>

  <!-- ========================== KONTEN UTAMA ======================== -->
  <div class="content-wrapper">

    <div class="content-header">
      <div class="container-fluid">
        <div class="row mb-2">
          <div class="col-sm-6">
            <h1 class="m-0" id="pageTitle">Ikhtisar</h1>
            <small class="text-muted" id="pageSub">Ringkasan tabungan sampah Anda.</small>
          </div>
          <div class="col-sm-6">
            <ol class="breadcrumb float-sm-right">
              <li class="breadcrumb-item"><a href="#ikhtisar" data-panel="ikhtisar">Dashboard</a></li>
              <li class="breadcrumb-item active" id="pageCrumb">Ikhtisar</li>
            </ol>
          </div>
        </div>
      </div>
    </div>

    <section class="content">
      <div class="container-fluid">

        <!-- ====================== PANEL: IKHTISAR ====================== -->
        <div class="content-panel" id="ikhtisar" data-title="Ikhtisar" data-sub="Ringkasan tabungan sampah Anda.">
          <?php if (!$sudah_verif): ?>
            <div class="callout callout-warning">
              <h5 class="mb-2"><i class="fas fa-user-clock mr-1"></i> Akun Anda belum diverifikasi</h5>
              <p class="mb-2">
                Halo, <strong><?= h($_SESSION['nama']) ?></strong>. Anda sudah bisa melihat
                <a href="#harga" data-panel="harga">harga sampah</a> dan
                <a href="#peta" data-panel="peta">lokasi pengepul</a>, tetapi setoran Anda belum
                dapat dicatat sebelum identitasnya dicocokkan petugas.
              </p>
              <p class="mb-0">
                <strong>Yang perlu Anda lakukan:</strong> datang ke pengepul terdekat membawa sampah
                seperti biasa. Petugas akan menyelesaikan verifikasinya di tempat, dan setoran
                pertama Anda langsung bisa ditimbang.
              </p>
            </div>
          <?php else: ?>
            <div class="callout callout-success">
              Halo, <strong><?= h($_SESSION['nama']) ?></strong> — selamat datang di dashboard Anda.
            </div>
          <?php endif; ?>

          <div class="row">
            <div class="col-lg-4 col-12">
              <div class="small-box bg-success">
                <div class="inner">
                  <h3 id="statSaldo" class="text-nowrap">Rp <?= number_format($saldo,0,',','.') ?></h3>
                  <p>Saldo Tabungan</p>
                </div>
                <div class="icon"><i class="fas fa-piggy-bank"></i></div>
                <a href="#tarik" data-panel="tarik" class="small-box-footer">
                  Tarik saldo <i class="fas fa-arrow-circle-right"></i>
                </a>
              </div>
            </div>
            <div class="col-lg-4 col-12">
              <div class="small-box bg-info">
                <div class="inner"><h3 id="statTotal">0</h3><p>Total Setoran</p></div>
                <div class="icon"><i class="fas fa-receipt"></i></div>
                <a href="#riwayat" data-panel="riwayat" class="small-box-footer">
                  Lihat riwayat <i class="fas fa-arrow-circle-right"></i>
                </a>
              </div>
            </div>
            <div class="col-lg-4 col-12">
              <div class="small-box bg-warning">
                <div class="inner"><h3 id="statTop">-</h3><p>Jenis Paling Sering Disetor</p></div>
                <div class="icon"><i class="fas fa-recycle"></i></div>
                <a href="#harga" data-panel="harga" class="small-box-footer">
                  Lihat daftar harga <i class="fas fa-arrow-circle-right"></i>
                </a>
              </div>
            </div>
          </div>

          <div class="card card-success card-outline">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-bolt mr-1"></i> Aksi Cepat</h3></div>
            <div class="card-body">
              <div class="row text-center">
                <div class="col-6 col-md-3 mb-3 mb-md-0">
                  <a href="#riwayat" data-panel="riwayat" class="btn btn-outline-success btn-block py-3">
                    <i class="fas fa-receipt d-block mb-1 fa-lg"></i> Riwayat Setoran
                  </a>
                </div>
                <div class="col-6 col-md-3 mb-3 mb-md-0">
                  <a href="#tarik" data-panel="tarik" class="btn btn-outline-primary btn-block py-3">
                    <i class="fas fa-money-bill-wave d-block mb-1 fa-lg"></i> Tarik Saldo
                  </a>
                </div>
                <div class="col-6 col-md-3">
                  <a href="#harga" data-panel="harga" class="btn btn-outline-warning btn-block py-3">
                    <i class="fas fa-tags d-block mb-1 fa-lg"></i> Harga Sampah
                  </a>
                </div>
                <div class="col-6 col-md-3">
                  <a href="#peta" data-panel="peta" class="btn btn-outline-info btn-block py-3">
                    <i class="fas fa-map-marked-alt d-block mb-1 fa-lg"></i> Lokasi Pengepul
                  </a>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- ====================== PANEL: RIWAYAT ======================= -->
        <div class="content-panel" id="riwayat" data-title="Riwayat Setoran" data-sub="Seluruh sampah yang pernah Anda setorkan." hidden>
          <div class="card card-info card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-receipt mr-1"></i> Riwayat Penjualan Sampah</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" id="btnCSV" title="Unduh CSV"><i class="fas fa-file-csv"></i></button>
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>

            <div class="card-body">
              <div class="form-row align-items-center mb-3">
                <div class="col-md-5 mb-2 mb-md-0">
                  <div class="input-group input-group-sm">
                    <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
                    <input id="q" type="text" class="form-control" placeholder="Cari jenis sampah / pengepul…" spellcheck="false">
                    <div class="input-group-append">
                      <button id="clearQ" class="btn btn-outline-secondary" type="button" title="Bersihkan">&times;</button>
                    </div>
                  </div>
                </div>
                <div class="col-md-4 mb-2 mb-md-0">
                  <select id="jenisFilter" class="form-control form-control-sm"></select>
                </div>
                <div class="col-md-3">
                  <button id="btnReset" class="btn btn-sm btn-default btn-block">
                    <i class="fas fa-undo mr-1"></i> Reset
                  </button>
                </div>
              </div>

              <div class="table-responsive">
                <table id="tbl" class="table table-hover table-sm table-striped text-nowrap mb-0" aria-label="Tabel Riwayat">
                  <thead class="thead-light">
                    <tr>
                      <th>ID Transaksi</th>
                      <th>Jenis Sampah</th>
                      <th class="text-right">Jumlah (kg)</th>
                      <th class="text-right">Harga/kg</th>
                      <th class="text-right">Nilai</th>
                      <th>Dicatat Oleh</th>
                      <th>Tanggal</th>
                    </tr>
                  </thead>
                  <tbody id="tbody">
                    <tr><td colspan="7" class="empty">Memuat…</td></tr>
                  </tbody>
                </table>
              </div>
            </div>

            <div class="card-footer d-flex justify-content-between align-items-center flex-wrap py-2">
              <span id="trxCount" class="text-muted small">0 setoran</span>
              <span id="trxRingkas" class="small"></span>
            </div>
          </div>
        </div>

        <!-- ======================= PANEL: TARIK SALDO ================== -->
        <div class="content-panel" id="tarik" data-title="Tarik Saldo" data-sub="Saldo dapat dicairkan 30 hari sejak setoran pertama Anda." hidden>
          <div class="row">
            <div class="col-lg-5">
              <div class="card card-success card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-money-bill-wave mr-1"></i> Ajukan Penarikan</h3>
                  <div class="card-tools">
                    <span id="wdLock" class="lock-pill">Memuat…</span>
                  </div>
                </div>
                <form id="wdForm" autocomplete="off">
                  <div class="card-body">
                    <!-- Ringkasan ditaruh di atas formulir: warga perlu tahu apakah
                         pengajuannya akan diterima SEBELUM mengisi nominal. -->
                    <dl class="wd-ringkas mb-3">
                      <div><dt>Saldo tersedia</dt><dd id="wdSaldo">Memuat…</dd></div>
                      <div><dt>Status deposito</dt><dd id="wdStatus">Memuat…</dd></div>
                    </dl>
                    <div class="form-group mb-2">
                      <label for="wd_jumlah">Jumlah tarik (Rp)</label>
                      <div class="input-group">
                        <input id="wd_jumlah" type="number" min="1" step="1" inputmode="numeric" class="form-control" placeholder="mis. 50000" aria-describedby="wdErr wdHint" required>
                        <div class="input-group-append">
                          <button type="button" class="btn btn-outline-success" id="wdAll" title="Isi dengan seluruh saldo">Tarik semua</button>
                        </div>
                      </div>
                      <div id="wdErr" class="invalid-feedback d-block" role="alert" hidden></div>
                    </div>
                    <div class="callout callout-info py-2 mb-0">
                      <small id="wdHint">Saldo tabungan sampah baru bisa dicairkan 30 hari sejak setoran pertama Anda.</small>
                    </div>
                  </div>
                  <div class="card-footer">
                    <button type="submit" class="btn btn-success btn-block" id="wdSubmit">
                      <i class="fas fa-paper-plane mr-1"></i> Ajukan Penarikan
                    </button>
                  </div>
                </form>
              </div>
            </div>

            <div class="col-lg-7">
              <div class="card card-outline card-secondary">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-history mr-1"></i> Riwayat Pengajuan</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <div class="table-responsive">
                    <table id="wdTable" class="table table-hover table-sm table-striped text-nowrap mb-0" aria-label="Riwayat Penarikan">
                      <thead class="thead-light">
                        <tr>
                          <th>ID</th><th>Jumlah</th><th>Status</th>
                          <th>Diajukan</th><th>Diproses</th><th>Catatan</th>
                        </tr>
                      </thead>
                      <tbody id="wdTbody">
                        <tr><td colspan="6" class="empty">Memuat…</td></tr>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Mutasi saldo: setoran (masuk) dan penarikan disetujui (keluar)
               beserta saldo berjalan, seperti buku tabungan. -->
          <div class="card card-outline card-info">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-exchange-alt mr-1"></i> Mutasi Saldo</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="table-responsive">
                <table id="mutTable" class="table table-hover table-sm table-striped text-nowrap mb-0" aria-label="Mutasi Saldo">
                  <thead class="thead-light">
                    <!-- Di layar sempit (< 576 px) kolom Tanggal, Masuk, dan Keluar
                         disembunyikan: tanggal pindah ke bawah keterangan dan masuk/keluar
                         digabung menjadi satu kolom bertanda +/−, sehingga kolom Saldo
                         tetap terlihat tanpa menggeser tabel. -->
                    <tr>
                      <th class="d-none d-sm-table-cell">Tanggal</th><th>Keterangan</th>
                      <th class="text-right d-none d-sm-table-cell">Masuk</th><th class="text-right d-none d-sm-table-cell">Keluar</th>
                      <th class="text-right d-sm-none">Mutasi</th><th class="text-right">Saldo</th>
                    </tr>
                  </thead>
                  <tbody id="mutTbody">
                    <tr><td colspan="6" class="empty">Memuat…</td></tr>
                  </tbody>
                </table>
              </div>
              <p class="small text-muted mt-2 mb-0">
                Masuk = nilai setoran (berat × harga saat ditimbang). Keluar = penarikan yang disetujui pengepul.
              </p>
            </div>
            <div class="card-footer py-2">
              <span id="mutInfo" class="small"></span>
            </div>
          </div>
        </div>

        <!-- ======================= PANEL: HARGA SAMPAH ================= -->
        <div class="content-panel" id="harga" data-title="Harga Sampah" data-sub="Harga per kilogram yang berlaku saat ini." hidden>
          <div class="card card-warning card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-tags mr-1"></i> Daftar Jenis &amp; Harga Sampah</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="callout callout-info py-2">
                <small>
                  Harga di bawah adalah harga yang <strong>berlaku saat ini</strong> dan ditetapkan
                  pengelola bank sampah. Setoran yang sudah terjadi tetap dihitung memakai harga
                  pada saat setoran itu dicatat, sehingga tidak ikut berubah bila harga diperbarui.
                </small>
              </div>
              <div class="table-responsive">
                <table id="hargaTable" class="table table-hover table-sm table-striped mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th>Kategori</th>
                      <th>Jenis Sampah</th>
                      <th class="text-right">Harga / kg</th>
                    </tr>
                  </thead>
                  <tbody id="hargaTbody">
                    <tr><td colspan="3" class="empty">Memuat…</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- ========================== PANEL: PETA ====================== -->
        <div class="content-panel" id="peta" data-title="Lokasi Pengepul" data-sub="Titik pengepul, TPS, dan bank sampah di sekitar Anda." hidden>
          <div class="card card-primary card-outline">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-map-marked-alt mr-1"></i> Peta Lokasi</h3></div>
            <div class="card-body p-0">
              <div id="map" class="map" role="application" aria-label="Peta lokasi pengepul"></div>
            </div>
            <div class="card-footer text-muted">
              <small>Klik penanda pada peta untuk melihat alamat, nomor telepon, dan tautan ke Google Maps.</small>
            </div>
          </div>
        </div>

      </div>
    </section>
  </div>

  <!-- ============================= FOOTER =========================== -->
  <footer class="main-footer text-sm">
    <div class="float-right d-none d-sm-inline">@banksampahkarangsewu</div>
    <strong>&copy; <?= date('Y'); ?> Bank Sampah Karangsewu.</strong> Desa Karangsewu.
  </footer>
</div>
<!-- ./wrapper -->

<!-- Modal Ganti Password — struktur dan id dipertahankan persis seperti
     sebelumnya karena user.js membukanya dengan classList.add('open'),
     bukan lewat modal Bootstrap. -->
<div class="modal" id="modalPass" aria-hidden="true" role="dialog" aria-label="Ganti Password">
  <div class="modal__content">
    <h3 class="mb-3">Ganti Password</h3>
    <form id="passForm" autocomplete="off">
      <label>Password lama
        <span class="pw-wrap">
          <input type="password" id="old_password" name="old_password" autocomplete="current-password" required>
          <button type="button" class="pw-toggle" aria-label="Tampilkan/Sembunyikan">👁</button>
        </span>
      </label>

      <label>Password baru (min 6)
        <span class="pw-wrap">
          <input type="password" id="new_password" name="new_password" minlength="6" autocomplete="new-password" required>
          <button type="button" class="pw-toggle" aria-label="Tampilkan/Sembunyikan">👁</button>
        </span>
      </label>

      <div class="pw-meter" aria-hidden="true">
        <div class="pw-meter__bar" id="pwBar"></div>
        <div class="pw-meter__text" id="pwText">Kekuatan: -</div>
      </div>

      <label>Konfirmasi password baru
        <span class="pw-wrap">
          <!-- sengaja TANPA name agar tidak dikirim ke server -->
          <input type="password" id="confirm_password" minlength="6" autocomplete="new-password" required>
          <button type="button" class="pw-toggle" aria-label="Tampilkan/Sembunyikan">👁</button>
        </span>
      </label>

      <div class="pw-hint">Tips: pakai kombinasi huruf besar/kecil, angka, dan simbol.</div>

      <div class="actions mt-3">
        <button type="submit" class="btn btn-success" id="btnSavePw">Simpan</button>
        <button type="button" class="btn btn-default" id="closePass">Batal</button>
      </div>
    </form>
  </div>
  <div class="modal__backdrop" id="backdrop"></div>
</div>

<!-- Notifikasi bawaan user.js. Class-nya diberi nama "ks-toast", bukan
     "toast", karena Bootstrap punya komponen .toast sendiri yang gayanya
     akan bentrok. user.js hanya mencari elemen ini lewat id, jadi nama
     class-nya bebas. -->
<div id="toast" class="ks-toast" aria-live="polite"></div>

<!-- Urutan JS AdminLTE: jQuery -> Bootstrap -> AdminLTE -> plugin -> aplikasi -->
<script src="assets/jquery/jquery.min.js"></script>
<script src="assets/bootstrap/bootstrap.bundle.min.js"></script>
<script src="assets/adminlte/js/adminlte.min.js"></script>
<script src="assets/leaflet/leaflet.js"></script>

<script>
/* Perpindahan panel sidebar — satu panel tampil dalam satu waktu, sama
   seperti dashboard Super Admin dan Admin.

   Skrip ini sengaja diletakkan di halaman, BUKAN di user.js, supaya
   logika data di user.js tidak perlu ikut diubah. */
(function () {
  var PANELS = ['ikhtisar', 'riwayat', 'tarik', 'harga', 'peta'];

  function showPanel(name) {
    if (PANELS.indexOf(name) === -1) name = 'ikhtisar';

    PANELS.forEach(function (p) {
      var el = document.getElementById(p);
      if (el) el.hidden = (p !== name);
    });

    document.querySelectorAll('.nav-sidebar .nav-link').forEach(function (a) {
      a.classList.toggle('active', a.getAttribute('data-panel') === name);
    });

    var aktif = document.getElementById(name);
    if (aktif) {
      document.getElementById('pageTitle').textContent = aktif.dataset.title || 'Dashboard';
      document.getElementById('pageSub').textContent   = aktif.dataset.sub   || '';
      document.getElementById('pageCrumb').textContent = aktif.dataset.title || 'Dashboard';
    }

    /* Leaflet menghitung ukuran peta saat dibuat. Kalau wadahnya tadi
       tersembunyi, ukurannya 0 dan peta tampil terpotong. Leaflet sudah
       memantau event "resize" bawaan browser, jadi memicunya di sini
       membuat peta mengukur ulang dirinya — tanpa perlu menyentuh
       variabel peta di dalam user.js. */
    if (name === 'peta') {
      setTimeout(function () { window.dispatchEvent(new Event('resize')); }, 60);
    }

    /* Di layar HP, AdminLTE menampilkan sidebar sebagai lapisan yang menutupi
       konten (body.sidebar-open). Tanpa baris ini, menekan menu akan mengganti
       panel di BALIK sidebar yang masih terbuka. */
    document.body.classList.remove('sidebar-open');

    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target.closest('[data-panel]');
    if (!t) return;
    ev.preventDefault();
    var name = t.getAttribute('data-panel');
    history.replaceState(null, '', '#' + name);
    showPanel(name);
  });

  window.addEventListener('hashchange', function () {
    showPanel((location.hash || '#ikhtisar').slice(1));
  });

  showPanel((location.hash || '#ikhtisar').slice(1));
})();
</script>

<script src="user.js?v=14" defer></script>
<script src="tema.js?v=1"></script>
</body>
</html>
