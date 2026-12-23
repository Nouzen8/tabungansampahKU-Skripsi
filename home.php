<?php 
require 'koneksi.php';

/* ===== API publik: titik peta (ambil dari location_points active=1) ===== */
if (isset($_GET['action']) && $_GET['action'] === 'getPoints') {
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  $rows = [];
  if ($rs = $conn->query("SELECT name, type, phone, address, lat, lng FROM location_points WHERE active=1 ORDER BY id DESC")) {
    while ($r = $rs->fetch_assoc()) {
      $rows[] = [
        'name'    => (string)($r['name'] ?? ''),
        'type'    => (string)($r['type'] ?? ''),
        'phone'   => (string)($r['phone'] ?? ''),
        'address' => (string)($r['address'] ?? ''),
        'lat'     => (float)($r['lat'] ?? 0),
        'lng'     => (float)($r['lng'] ?? 0),
      ];
    }
  }
  echo json_encode($rows, JSON_UNESCAPED_UNICODE);
  exit;
}

/* ===== API publik: daftar jenis & harga sampah =====
   Harga sengaja dibuka untuk umum. Pertanyaan pertama warga sebelum ikut
   bank sampah selalu "berapa harga per kilonya?", dan sebelumnya jawaban
   itu hanya bisa dilihat setelah login. Endpoint ini hanya membaca daftar
   harga — tidak menyentuh data pribadi siapa pun. */
if (isset($_GET['action']) && $_GET['action'] === 'hargaSampah') {
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  $rows = [];
  $sql = "SELECT j.jenis, j.harga, COALESCE(k.kategori,'Lainnya') AS kategori
          FROM jenis_sampah j
          LEFT JOIN kategori k ON k.id_kategori = j.id_kategori
          ORDER BY k.kategori ASC, j.harga DESC, j.jenis ASC";
  if ($rs = $conn->query($sql)) {
    while ($r = $rs->fetch_assoc()) {
      $rows[] = [
        'jenis'    => (string)$r['jenis'],
        'harga'    => (int)$r['harga'],
        'kategori' => (string)$r['kategori'],
      ];
    }
  }
  echo json_encode($rows, JSON_UNESCAPED_UNICODE);
  exit;
}

/* ===== HITUNG TOTAL STATISTIK (untuk hero) ===== */

// total kg sampah terkelola
$totalKg = 0;
if ($res = $conn->query("SELECT SUM(jumlah_setoran) AS total FROM `transaction`")) {
  $row = $res->fetch_assoc();
  $totalKg = (int)round((float)($row['total'] ?? 0)); // berat bisa desimal; beranda menampilkan kg bulat
}

/* total nilai rupiah yang tersalurkan ke warga.
   Memakai harga_satuan — harga pada saat setoran dicatat — sehingga
   angkanya tidak ikut berubah ketika daftar harga diperbarui. */
$totalRupiah = 0;
if ($res = $conn->query("SELECT SUM(ROUND(jumlah_setoran * harga_satuan)) AS total FROM `transaction`")) {
  $row = $res->fetch_assoc();
  $totalRupiah = (int)($row['total'] ?? 0);
}

// total transaksi
$totalTransaksi = 0;
if ($res = $conn->query("SELECT COUNT(*) AS total FROM `transaction`")) {
  $row = $res->fetch_assoc();
  $totalTransaksi = (int)($row['total'] ?? 0);
}

/* Jumlah warga yang pernah menyetor. Label lamanya "Nasabah Aktif" kurang
   tepat: hitungan ini mencakup siapa pun yang pernah menyetor, tanpa batas
   waktu. Karena itu labelnya diubah menjadi "Warga Bergabung". */
$totalWarga = 0;
if ($res = $conn->query("SELECT COUNT(DISTINCT id_user) AS total FROM `transaction`")) {
  $row = $res->fetch_assoc();
  $totalWarga = (int)($row['total'] ?? 0);
}

/* Jumlah jenis sampah yang diterima. Dipakai pada kalimat pembuka supaya
   bunyinya konkret ("menerima 24 jenis sampah") dan ikut berubah sendiri
   kalau daftar jenisnya ditambah — bukan angka yang ditulis mati. */
$totalJenis = 0;
if ($res = $conn->query("SELECT COUNT(*) AS total FROM jenis_sampah")) {
  $row = $res->fetch_assoc();
  $totalJenis = (int)($row['total'] ?? 0);
}

/* Nama kategori sampah, dipakai pada pita kata raksasa menjelang footer.
   Diambil dari database supaya ikut berubah bila kategorinya ditambah. */
$kategoriList = [];
if ($res = $conn->query("SELECT kategori FROM kategori ORDER BY id_kategori ASC")) {
  while ($r = $res->fetch_assoc()) $kategoriList[] = (string)$r['kategori'];
}

/* Jumlah titik pengepul aktif, dipakai pada kalimat pembuka juga. */
$totalTitik = 0;
if ($res = $conn->query("SELECT COUNT(*) AS total FROM location_points WHERE active=1")) {
  $row = $res->fetch_assoc();
  $totalTitik = (int)($row['total'] ?? 0);
}

/* ===== RINGKASAN DAFTAR HARGA =====
   Dipakai pada kartu ringkasan di atas tabel harga. Sengaja dihitung di
   sisi PHP, bukan di JavaScript, karena dua alasan: angkanya sudah
   tercetak sejak halaman pertama digambar sehingga tidak ada kotak
   kosong yang berkedip, dan isinya tetap terbaca oleh mesin pencari
   maupun pengunjung yang JavaScript-nya tidak jalan. */

// Jenis termahal sekaligus nilainya. LIMIT 1 dengan urutan ganda supaya
// hasilnya tetap sama bila ada dua jenis berharga sama.
$hargaTertinggi = 0;
$jenisTermahal  = '';
if ($res = $conn->query("SELECT jenis, harga FROM jenis_sampah ORDER BY harga DESC, jenis ASC LIMIT 1")) {
  if ($row = $res->fetch_assoc()) {
    $hargaTertinggi = (int)$row['harga'];
    $jenisTermahal  = (string)$row['jenis'];
  }
}

/* Batas bawah rentang harga. Jenis berharga 0 dikecualikan karena itu
   menandakan harga yang belum diisi, bukan sampah yang benar-benar
   dihargai nol rupiah. */
$hargaTerendah = 0;
if ($res = $conn->query("SELECT MIN(harga) AS m FROM jenis_sampah WHERE harga > 0")) {
  $row = $res->fetch_assoc();
  $hargaTerendah = (int)($row['m'] ?? 0);
}

/* Jumlah kategori yang benar-benar terpakai. Kategori tanpa satu pun
   jenis tidak ikut dihitung, supaya halaman ini tidak menjanjikan
   pilihan yang daftarnya ternyata kosong. */
$totalKategoriTerisi = 0;
if ($res = $conn->query("SELECT COUNT(DISTINCT id_kategori) AS total FROM jenis_sampah WHERE id_kategori IS NOT NULL")) {
  $row = $res->fetch_assoc();
  $totalKategoriTerisi = (int)($row['total'] ?? 0);
}

/* Tanggal perubahan harga terakhir, dibaca dari tabel riwayat_harga —
   tabel yang terisi sendiri setiap kali admin atau super admin mengubah
   harga. Selama belum ada perubahan, tabel itu masih kosong dan nilai
   ini dibiarkan kosong pula, sehingga kartunya tidak ditampilkan. Lebih
   baik tidak menyebut tanggal daripada menyebut tanggal yang dikarang. */
$hargaDiperbarui = '';
if ($res = $conn->query("SELECT MAX(tanggal) AS t FROM riwayat_harga")) {
  $row = $res->fetch_assoc();
  $stempel = $row['t'] ?? null;
  if ($stempel) {
    $waktu = strtotime((string)$stempel);
    if ($waktu) {
      $namaBulan = [1=>'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
      $hargaDiperbarui = date('j', $waktu) . ' ' . $namaBulan[(int)date('n', $waktu)] . ' ' . date('Y', $waktu);
    }
  }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>Bank Sampah Desa Karangsewu</title>
  <link rel="icon" href="../tabungansampahKU/img/logoKP.png" />

  <!-- Fonts -->
  <link rel="stylesheet" href="assets/fonts/fonts.css"><!-- font lokal, tidak perlu internet -->

  <!-- Ikon. Sebelumnya halaman ini memakai emoji sebagai ikon.
       Emoji tampil berbeda di tiap perangkat, warnanya tidak bisa diatur, dan
       ukurannya tidak sejajar dengan teks — itulah salah satu hal yang membuat
       halaman terasa seperti template jadi. Font Awesome sudah ada di assets/
       sejak situs dibuat bisa jalan offline, jadi tidak ada unduhan baru. -->
  <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">

  <!-- Leaflet CSS -->
  <link rel="stylesheet" href="assets/leaflet/leaflet.css"/>

  <!-- App CSS -->
  <link rel="stylesheet" href="home.css?v=16" />
  <!-- Mode gelap diterapkan SEBELUM halaman digambar agar tidak berkedip putih -->
  <script>(function(){try{var t=localStorage.getItem('tema');if(t!=='terang'&&(t==='gelap'||matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('tema-gelap','dark-mode');}}catch(e){}})();</script>
  <link rel="stylesheet" href="tema.css?v=4"/>
  <link rel="stylesheet" href="mobile.css?v=4"/>
  <link rel="stylesheet" href="desain.css?v=1"/></head>
<body>

  <!-- Back to top -->
  <button class="totop" id="toTop" aria-label="Kembali ke atas">↑</button>

  <!-- Header -->
  <header id="siteHeader" class="reveal">
    <div class="container header-inner">
      <a class="brand" href="#home" aria-label="Beranda">
        <span class="brand-logo"><i class="fas fa-recycle" aria-hidden="true"></i></span>
        <span class="brand-text"><strong>Bank Sampah</strong> Karangsewu</span>
      </a>

      <!-- Desktop Nav -->
      <nav class="nav-desktop" aria-label="Navigasi utama">
        <a href="#home">Home</a>
        <a href="#features">Fitur</a>
        <a href="#cara">Cara Kerja</a>
        <a href="#harga">Harga</a>
        <a href="#about">Tentang</a>
        <a href="#maps">Peta</a>
        <a href="#kontak">Kontak</a>
        <button type="button" class="tombol-tema" title="Ganti mode gelap"><i class="fas fa-moon" aria-hidden="true"></i></button>
        <a href="login.php" class="btn btn-ghost ripple">Masuk</a>
      </nav>

      <!-- Mobile Toggle -->
      <button class="nav-toggle" id="mobileMenuToggle" aria-label="Buka menu" aria-expanded="false" aria-controls="mobileMenu">
        <span></span><span></span><span></span>
      </button>
    </div>
  </header>

  <!-- Mobile Menu -->
  <div class="mobile-menu" id="mobileMenu" role="dialog" aria-modal="true" aria-label="Menu">
    <button class="mobile-close" id="mobileMenuClose" aria-label="Tutup menu">×</button>
    <ul class="mobile-links">
      <li><a href="#home">Home</a></li>
      <li><a href="#features">Fitur</a></li>
      <li><a href="#cara">Cara Kerja</a></li>
      <li><a href="#harga">Harga</a></li>
      <li><a href="#about">Tentang</a></li>
      <li><a href="#maps">Peta</a></li>
      <li><a href="#kontak">Kontak</a></li>
      <li class="split"></li>
      <li style="display:flex; justify-content:center; padding:4px 0">
        <button type="button" class="tombol-tema" title="Ganti mode gelap"><i class="fas fa-moon" aria-hidden="true"></i></button>
      </li>
      <li><a href="login.php" class="btn btn-ghost w-full ripple">Masuk</a></li>
      <li><a href="register.php" class="btn btn-primary w-full ripple">Daftar</a></li>
    </ul>
  </div>

  <!-- HERO
       Mengikuti pola referensi: foto selebar layar sebagai latar, teks
       bertumpu di kiri bawah, dan tombol lingkaran panah-bawah di kanan.
       Statistik dipindah keluar hero menjadi pita tersendiri di bawahnya,
       supaya hero hanya berisi satu pesan. -->
  <section class="hero" id="home">
    <!-- Slider menjadi LATAR hero. Letaknya harus di luar .hero-inner:
         .hero-inner adalah kotak terpusat ber-position:relative, sehingga
         slider yang diletakkan di dalamnya akan mengukur diri terhadap
         kotak itu — bukan terhadap hero — lalu menutupi teksnya.
         Id #slider dan #sliderDots dipertahankan karena home.js
         mengendalikannya lewat kedua id tersebut. -->
    <div class="hero-bg" aria-hidden="true">
      <div class="slider" id="slider">
        <div class="slide active"><img src="img/tambak.JPG" alt="Area tambak di Karangsewu"></div>
        <div class="slide"><img src="img/gambar3.JPG" alt="Lingkungan desa Karangsewu"></div>
        <div class="slide"><img src="img/pabrikgula.jpg" alt="Bangunan tua pintu hijau di Karangsewu"></div>
      </div>
      <div class="slider-overlay"></div>
    </div>

    <div class="container hero-inner">
      <div class="hero-text reveal">
        <p class="hero-eyebrow">Bank Sampah Kalurahan Karangsewu</p>
        <h1>Sampah rumah tangga,<br><span class="hijau">ditimbang jadi tabungan.</span></h1>
        <p class="hero-lead">
          Menerima <strong><?= $totalJenis ?> jenis sampah</strong> dari warga Karangsewu,
          Kulon Progo. Setiap setoran ditimbang di depan Anda, nilainya langsung masuk
          tabungan, dan dapat dicairkan setelah 30 hari.
        </p>

        <div class="hero-cta">
          <a href="register.php" class="btn btn-primary ripple">Daftar sebagai nasabah</a>
          <a href="#harga" class="btn btn-outline ripple">Lihat daftar harga</a>
        </div>
      </div>

      <div class="hero-sisi">
        <div class="dots" id="sliderDots" aria-label="Kontrol slider"></div>
        <a href="#angka" class="hero-scroll" aria-label="Gulir ke bawah">
          <i class="fas fa-arrow-down" aria-hidden="true"></i>
        </a>
      </div>
    </div>
  </section>

  <!-- PITA ANGKA
       Dipisah dari hero agar hero hanya menyampaikan satu pesan.
       Seluruh angka diambil langsung dari database. -->
  <section class="pita-angka" id="angka" aria-label="Angka ringkas">
    <div class="container stats">
      <div class="stat reveal" style="--d:.0s">
        <div class="num" data-count="<?= $totalKg ?>">0</div>
        <div class="label">Kg sampah terkelola</div>
      </div>
      <div class="stat reveal" style="--d:.08s">
        <div class="num" data-count="<?= $totalRupiah ?>" data-prefix="Rp ">0</div>
        <div class="label">Tersalurkan ke warga</div>
      </div>
      <div class="stat reveal" style="--d:.16s">
        <div class="num" data-count="<?= $totalTransaksi ?>">0</div>
        <div class="label">Setoran tercatat</div>
      </div>
      <div class="stat reveal" style="--d:.24s">
        <div class="num" data-count="<?= $totalWarga ?>">0</div>
        <div class="label">Warga bergabung</div>
      </div>
    </div>
  </section>

  <!-- APA YANG WARGA DAPAT
       Susunan tiga kartu berukuran sama persis adalah pola yang terlalu
       sering dipakai template jadi. Di sini kartu pertama dibuat melebar
       sebagai poin utama, dua lainnya menyertai di bawahnya. Naskahnya
       menyebut hal yang benar-benar bisa dibuka warga setelah punya akun,
       bukan janji umum. -->
  <section class="features" id="features" aria-label="Yang didapat nasabah">
    <div class="container">
      <div class="sec-head reveal"><p class="eyebrow">Untuk Nasabah</p></div>
      <h2 class="sec-title reveal">Yang Anda dapat <span class="hijau">sebagai nasabah</span></h2>
      <p class="sec-lead reveal">Bukan janji — ini yang bisa Anda buka sendiri setelah punya akun.</p>

      <div class="cards cards--utama">
        <article class="card card--lebar reveal">
          <div class="icon"><i class="fas fa-receipt" aria-hidden="true"></i></div>
          <h3>Nota setoran yang bisa Anda periksa sendiri</h3>
          <p>
            Setiap setoran tercatat lengkap: jenis sampah, berat, harga per kilogram
            saat ditimbang, nilai rupiahnya, dan nama pengepul yang mencatat.
            Jumlah seluruhnya harus sama dengan saldo Anda — kalau tidak cocok,
            Anda berhak menanyakannya.
          </p>
        </article>

        <article class="card reveal">
          <div class="icon"><i class="fas fa-tags" aria-hidden="true"></i></div>
          <h3>Harga dibuka untuk umum</h3>
          <p>
            Harga per kilogram bisa dilihat siapa saja, bahkan tanpa punya akun.
            Perubahannya tercatat beserta tanggal dan siapa yang mengubah.
          </p>
        </article>

        <article class="card reveal">
          <div class="icon"><i class="fas fa-location-dot" aria-hidden="true"></i></div>
          <h3><?= $totalTitik ?> titik pengepul</h3>
          <p>
            Peta menunjukkan pengepul, TPS, dan bank sampah yang masih aktif —
            lengkap dengan alamat dan nomor telepon yang bisa dihubungi.
          </p>
        </article>
      </div>
    </div>
  </section>

  <!-- CARA KERJA -->
  <section class="cara pita-gelap" id="cara" aria-label="Cara kerja">
    <div class="container">
      <div class="sec-head reveal"><p class="eyebrow">Cara Kerja</p></div>
      <h2 class="sec-title reveal">Empat langkah, dari sampah di rumah<br><span class="hijau">sampai menjadi tabungan.</span></h2>

      <ol class="steps">
        <li class="step reveal" style="--d:.0s">
          <span class="step-no">1</span>
          <h3>Daftar</h3>
          <p>Buat akun cukup dengan nama dan nomor HP. Tidak ada biaya pendaftaran.</p>
        </li>
        <li class="step reveal" style="--d:.08s">
          <span class="step-no">2</span>
          <h3>Pilah &amp; Setor</h3>
          <p>Pisahkan sampah sesuai jenisnya, lalu bawa ke pengepul terdekat untuk ditimbang bersama.</p>
        </li>
        <li class="step reveal" style="--d:.16s">
          <span class="step-no">3</span>
          <h3>Saldo Bertambah</h3>
          <p>Nilai setoran langsung masuk ke tabungan Anda dan bisa dipantau kapan saja lewat dashboard.</p>
        </li>
        <li class="step reveal" style="--d:.24s">
          <span class="step-no">4</span>
          <h3>Cairkan</h3>
          <p>Ajukan penarikan dari dashboard. Pengepul yang akan memproses dan mencairkannya.</p>
        </li>
      </ol>

      <div class="cara-note reveal">
        <strong>Perlu diketahui sebelum bergabung:</strong>
        saldo baru dapat dicairkan <strong>30 hari setelah setoran pertama</strong> Anda.
        Ketentuan ini membuat tabungan sampah berfungsi seperti simpanan berjangka,
        bukan sekadar jual beli harian.
      </div>

      <a href="register.php" class="link-arrow link-arrow--terang">
        Mulai dari langkah pertama
        <span class="circ"><i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
    </div>
  </section>

  <!-- HARGA SAMPAH -->
  <section class="harga" id="harga" aria-label="Harga sampah">
    <div class="container">
      <div class="sec-head reveal"><p class="eyebrow">Harga</p></div>
      <h2 class="sec-title reveal">Harga sampah <span class="hijau">hari ini</span></h2>
      <p class="sec-lead reveal">Berlaku di Bank Sampah Karangsewu, terbuka untuk siapa saja — tanpa perlu punya akun.</p>

      <!-- Kartu ringkasan. Memberi gambaran besar lebih dulu — berapa harga
           tertinggi, seberapa luas rentangnya — sebelum pengunjung menelusuri
           daftar panjangnya satu per satu. -->
      <div class="harga-ringkas reveal">
        <div class="hr-item">
          <p class="hr-label">Harga tertinggi</p>
          <p class="hr-nilai">Rp <?= number_format($hargaTertinggi, 0, ',', '.') ?></p>
          <p class="hr-ket"><?= htmlspecialchars($jenisTermahal) ?></p>
        </div>
        <div class="hr-item">
          <p class="hr-label">Jenis diterima</p>
          <p class="hr-nilai"><?= $totalJenis ?></p>
          <p class="hr-ket">dalam <?= $totalKategoriTerisi ?> kategori</p>
        </div>
        <div class="hr-item">
          <p class="hr-label">Rentang harga</p>
          <p class="hr-nilai hr-nilai--kecil">Rp <?= number_format($hargaTerendah, 0, ',', '.') ?> &ndash; <?= number_format($hargaTertinggi, 0, ',', '.') ?></p>
          <p class="hr-ket">per kilogram</p>
        </div>
        <?php if ($hargaDiperbarui !== ''): ?>
        <div class="hr-item">
          <p class="hr-label">Diperbarui</p>
          <p class="hr-nilai hr-nilai--kecil"><?= htmlspecialchars($hargaDiperbarui) ?></p>
          <p class="hr-ket">oleh pengelola</p>
        </div>
        <?php endif; ?>
      </div>

      <div class="harga-card reveal">
        <div class="harga-tools">
          <div class="harga-cari">
            <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
            <input id="hargaCari" type="search" placeholder="Cari jenis sampah…"
                   aria-label="Cari jenis sampah" spellcheck="false" autocomplete="off">
          </div>

          <div class="harga-opsi">
            <label class="hoi" for="hargaUrut">
              <span class="hoi-label">Urutkan</span>
              <select id="hargaUrut">
                <option value="kategori">Per kategori</option>
                <option value="termahal">Harga tertinggi</option>
                <option value="termurah">Harga terendah</option>
                <option value="nama">Nama A&ndash;Z</option>
              </select>
            </label>

            <!-- Simulasi setoran. Harga per kilogram adalah angka mentah,
                 sementara warga berpikir dalam "sekarung kresek" atau "lima
                 kilo kardus". Satu angka di sini langsung mengubah kolom
                 perkiraan pada SELURUH baris sekaligus, jadi pertanyaan
                 "saya dapat berapa?" terjawab tanpa menghitung sendiri. -->
            <!-- Sengaja type="text" dengan inputmode="decimal", bukan
                 type="number". Pada type="number" browser membuang isi
                 kolom begitu menerima koma — sementara papan ketik angka
                 di ponsel Indonesia mengirim koma, bukan titik. Jadi
                 warga yang mengetik "2,5" akan melihat kolom perkiraan
                 hilang tanpa penjelasan. Dengan type="text" komanya
                 sampai ke JavaScript dan diterjemahkan di sana.
                 inputmode="decimal" tetap memunculkan papan ketik angka. -->
            <label class="hoi" for="hargaKg">
              <span class="hoi-label">Simulasi setoran</span>
              <span class="hoi-kg">
                <input id="hargaKg" type="text" inputmode="decimal" value="5"
                       maxlength="6" autocomplete="off"
                       aria-label="Berat setoran dalam kilogram">
                <span aria-hidden="true">kg</span>
              </span>
            </label>
          </div>
        </div>

        <!-- Chip kategori dibangun oleh JavaScript dari data yang sama dengan
             tabelnya, sehingga angka pada chip tidak mungkin berselisih dengan
             isi daftarnya. -->
        <div class="harga-chips" id="hargaChips" role="group" aria-label="Saring menurut kategori"></div>

        <div class="harga-wrap">
          <table class="harga-table">
            <caption class="hanya-pembaca">
              Daftar harga sampah per kilogram beserta perkiraan nilai setoran.
            </caption>
            <thead>
              <tr>
                <th scope="col">Jenis Sampah</th>
                <th scope="col" class="kol-bar"><span class="hanya-pembaca">Perbandingan harga</span></th>
                <th scope="col" class="right">Harga / kg</th>
              </tr>
            </thead>
            <tbody id="hargaBody">
              <tr><td colspan="3" class="harga-empty">Memuat daftar harga…</td></tr>
            </tbody>
          </table>
        </div>

        <p class="harga-note">
          <span class="harga-hitung" id="hargaHitung"></span>
          Harga dapat berubah sewaktu-waktu mengikuti harga pasar, dan perkiraan
          di atas hanyalah hitungan kasar. Setoran yang sudah tercatat tetap
          dihitung memakai harga pada saat penimbangan, sehingga saldo Anda tidak
          ikut berubah.
        </p>
      </div>
    </div>
  </section>

  <!-- ABOUT -->
  <section class="about" id="about">
    <div class="container about-grid">
      <div class="about-media reveal">
        <div class="img big" style="background-image:url('img/tambak.JPG')"></div>
        <div class="img small" style="background-image:url('img/gambar3.jpg')"></div>
        <div class="img small" style="background-image:url('img/pabrikgula.jpg')"></div>
      </div>
      <div class="about-text reveal">
        <!-- Naskah sebelumnya tersusun dari istilah umum yang cocok ditempel
             ke desa mana pun. Diganti keterangan yang menjelaskan cara kerja
             sistem ini di lapangan.
             TODO isi dengan data sebenarnya: jumlah padukuhan yang ikut,
             hari dan jam penimbangan, serta tahun program dimulai. -->
        <div class="sec-head reveal"><p class="eyebrow">Tentang</p></div>
        <h2 class="sec-title">Bagaimana ini berjalan <span class="hijau">di Karangsewu</span></h2>
        <p>
          Karangsewu adalah kalurahan pesisir di Kulon Progo dengan permukiman yang
          tersebar di beberapa padukuhan. Sampah rumah tangga yang dulu dibakar atau
          dibuang ke saluran kini punya tujuan lain: ditimbang, dihargai, dan dicatat
          atas nama pemiliknya.
        </p>
        <ul>
          <li>
            <i class="fas fa-user-check" aria-hidden="true"></i>
            Setoran hanya dicatat setelah pengepul mencocokkan identitas penyetor
          </li>
          <li>
            <i class="fas fa-lock" aria-hidden="true"></i>
            Harga dikunci pada saat penimbangan, jadi nilai setoran lama tidak berubah
          </li>
          <li>
            <i class="fas fa-building-columns" aria-hidden="true"></i>
            Kalurahan memantau seluruh transaksi lintas pengepul
          </li>
        </ul>
        <a href="#maps" class="link-arrow">Lihat lokasi pengepul <span class="circ"><i class="fas fa-arrow-right" aria-hidden="true"></i></span></a>
      </div>
    </div>
  </section>

  <!-- MAPS -->
  <section class="maps" id="maps" aria-label="Lokasi Pengepul">
    <div class="container">
      <div class="sec-head reveal"><p class="eyebrow">Peta</p></div>
      <h2 class="sec-title reveal">Lokasi <span class="hijau">pengepul</span></h2>
      <p class="sec-lead reveal">Titik yang masih aktif, lengkap dengan alamat dan nomor telepon.</p>

      <div class="map-card reveal">
        <div id="map" class="map"></div>
        <div class="map-legend">
          <span class="dot"></span> Titik pengepul aktif
        </div>
      </div>
    </div>
  </section>

  <!-- PITA KATA
       Pola dari referensi: deretan kata berukuran besar dengan warna
       sangat samar, berfungsi sebagai jeda visual sebelum penutup.
       Isinya kategori sampah yang benar-benar diterima, diambil dari
       database. -->
  <section class="pita-kata" aria-hidden="true">
    <div class="container">
      <ul>
        <?php foreach ($kategoriList as $k): ?>
          <li><?= htmlspecialchars(strtoupper($k), ENT_QUOTES, 'UTF-8') ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>

  <!-- CTA -->
  <section class="cta reveal">
    <div class="container cta-inner">
      <h3>Sampah Anda punya harga. Mulai dicatat.</h3>
      <p>
        Pendaftaran gratis, cukup nama dan nomor HP. Setoran pertama dicocokkan
        pengepul langsung di meja timbang.
      </p>
      <div class="cta-actions">
        <a href="register.php" class="btn btn-primary ripple">Daftar sebagai nasabah</a>
      </div>
    </div>
  </section>

  <!-- Footer -->
  <footer id="kontak">
    <div class="container footer-grid">
      <div class="fcol">
        <div class="brand mini"><span><i class="fas fa-recycle" aria-hidden="true"></i></span> Bank Sampah Karangsewu</div>
        <p>Desa Karangsewu, Kulon Progo<br>Yogyakarta</p>
      </div>
      <div class="fcol">
        <h4>Menu</h4>
        <ul>
          <li><a href="#home">Home</a></li>
          <li><a href="#features">Fitur</a></li>
          <li><a href="#cara">Cara Kerja</a></li>
          <li><a href="#harga">Harga</a></li>
          <li><a href="#about">Tentang</a></li>
          <li><a href="#maps">Peta</a></li>
        </ul>
      </div>
      <div class="fcol">
        <h4>Kontak</h4>
        <!-- TODO ganti sebelum dipakai umum: email dan nomor di bawah ini
             masih contoh, bukan kontak asli pengelola bank sampah. -->
        <ul>
          <li><i class="fas fa-envelope" aria-hidden="true"></i> info@karangsewuku.id</li>
          <li><i class="fas fa-phone" aria-hidden="true"></i> 08xx-xxxx-xxxx</li>
          <li><i class="fas fa-globe" aria-hidden="true"></i> @banksampahkarangsewu</li>
        </ul>
      </div>
    </div>
    <div class="copy">&copy; <?= date('Y'); ?> Bank Sampah Karangsewu • All rights reserved</div>
  </footer>

  <!-- Leaflet + App JS -->
  <script src="assets/leaflet/leaflet.js"></script>
  <script src="home.js?v=10"></script>
<script src="tema.js?v=1"></script>
</body>
</html>
