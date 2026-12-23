<?php
/* =======================================================================
   ADMIN DASHBOARD — Bank Sampah Karangsewu
   - Satu file UI + API ringan (JSON)
   - Endpoint dipilih via ?action=...
======================================================================= */

session_start();
require 'koneksi.php';
require_once 'berat.php';

/* ===== Guard: hanya admin ===== */
if (!isset($_SESSION['id_user']) || ($_SESSION['role'] ?? '') !== 'admin') {
  if (isset($_GET['action'])) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(["error" => "Unauthorized"]);
  } else {
    header('Location: login.php');
  }
  exit();
}

/* ===== Helper response JSON (steril) ===== */
function respond($data, $code=200){
  while (ob_get_level()) { ob_end_clean(); }  // buang buffer agar tidak ada Notice/whitespace nyasar
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit();
}

/* Saat mode API, jangan tampilkan error ke output */
if (isset($_GET['action'])) {
  ini_set('display_errors', '0');
  error_reporting(0);
}

/* =======================================================================
   API endpoints
======================================================================= */
if (isset($_GET['action'])) {
  $a = $_GET['action'];

  switch ($a) {
    /* ---------- TRANSAKSI ---------- */
    case 'create': {
      $nama     = trim($_POST['nama'] ?? '');
      $id_jenis = (int) ($_POST['id_jenis'] ?? 0);
      // Berat boleh desimal, maksimal dua angka di belakang koma (2,5 kg).
      $berat    = berat_ke_perseratus($_POST['jumlah'] ?? '');
      if ($nama === '' || $id_jenis <= 0 || $berat === null) respond(["error"=>"Data transaksi tidak lengkap atau berat tidak valid. Berat harus lebih dari 0 dan paling banyak dua angka di belakang koma, misalnya 2,5."],400);
      $jumlah   = perseratus_ke_teks($berat);

      // Cari nasabah berdasarkan nama.
      // role='user' WAJIB ada di sini: tanpa itu, mengetik nama seorang
      // admin atau super admin akan membuat setoran tercatat atas nama
      // akun petugas, lengkap dengan saldonya. Setoran hanya boleh masuk
      // ke rekening warga.
      $q = $conn->prepare("SELECT id_user, no_hp, nama, alamat, status_verifikasi FROM account WHERE nama=? AND role='user' LIMIT 1");
      $q->bind_param("s", $nama);
      $q->execute(); $res = $q->get_result();
      if ($res->num_rows === 0) respond(["error"=>"Nasabah dengan nama tersebut tidak ditemukan. Pastikan namanya persis seperti pada Daftar User."],404);
      $u = $res->fetch_assoc();
      $id_user   = (int)$u['id_user'];
      $no_hp     = $u['no_hp'];
      $user_nama = $u['nama'];

      /* Aturan verifikasi: akun hasil pendaftaran mandiri belum dicocokkan
         dengan orang aslinya, jadi setorannya belum boleh dicatat. Petugas
         diarahkan memverifikasi dulu — di situlah duplikat "mirip" (satu
         orang, beberapa ejaan nama) tersaring dan alamatnya dilengkapi.
         Kode "perlu_verifikasi" dipakai admin.js untuk langsung membuka
         formulir verifikasi, bukan sekadar menampilkan pesan. */
      if (($u['status_verifikasi'] ?? 'belum') !== 'terverifikasi') {
        respond([
          "error"  => "Nasabah \"{$user_nama}\" belum diverifikasi. Cocokkan identitasnya dan lengkapi alamat sebelum mencatat setoran.",
          "kode"   => "perlu_verifikasi",
          "id_user"=> $id_user,
          "nama"   => $user_nama,
          "no_hp"  => $no_hp,
          "alamat" => (string)($u['alamat'] ?? ''),
        ], 409);
      }

      // harga jenis
      $qh = $conn->prepare("SELECT harga FROM jenis_sampah WHERE id_jenis=? LIMIT 1");
      $qh->bind_param("i", $id_jenis);
      $qh->execute(); $resH = $qh->get_result();
      if ($resH->num_rows === 0) respond(["error"=>"Jenis sampah tidak valid"],400);
      $harga   = (int)$resH->fetch_assoc()['harga'];
      $nominal = nilai_setoran($berat, $harga);

      // Pengepul yang sedang login dicatat sebagai pelaksana transaksi,
      // supaya kinerja tiap pengepul bisa dipantau Super Admin.
      $id_admin = (int)($_SESSION['id_user'] ?? 0);
      if ($id_admin <= 0) $id_admin = null;

      $conn->begin_transaction();
      try {
        // harga_satuan "mengunci" harga saat ini ke baris transaksi.
        // Kalau nanti harga jenis sampah diubah, nilai setoran ini
        // tidak ikut berubah — dan saldo nasabah tetap akurat.
        $insT = $conn->prepare("INSERT INTO `transaction` (id_user, id_admin, no_hp, id_jenis, jumlah_setoran, harga_satuan, tanggal) VALUES (?, ?, ?, ?, ?, ?, NOW())");
        $insT->bind_param("iisisi", $id_user, $id_admin, $no_hp, $id_jenis, $jumlah, $harga);
        $insT->execute();

        $cekS = $conn->prepare("SELECT id_saldo, saldo FROM saldo WHERE id_user=?");
        $cekS->bind_param("i", $id_user);
        $cekS->execute(); $resS = $cekS->get_result();

        if ($resS->num_rows > 0) {
          $rowS = $resS->fetch_assoc();
          $newSaldo = (int)$rowS['saldo'] + $nominal;
          $updS = $conn->prepare("UPDATE saldo SET saldo=? WHERE id_saldo=?");
          $updS->bind_param("ii", $newSaldo, $rowS['id_saldo']);
          $updS->execute();
        } else {
          $insS = $conn->prepare("INSERT INTO saldo (id_user, nama, saldo) VALUES (?, ?, ?)");
          $insS->bind_param("isi", $id_user, $user_nama, $nominal);
          $insS->execute();
        }

        $conn->commit();
        respond(["success"=>true]);
      } catch (Throwable $e) {
        $conn->rollback();
        respond(["error"=>"Gagal menyimpan transaksi: ".$e->getMessage()],500);
      }
    } break;

    case 'read': {
      // Nominal dihitung dari harga_satuan yang tersimpan di baris transaksi,
      // BUKAN dari j.harga (harga terbaru). Dengan begitu riwayat transaksi
      // tidak berubah-ubah setiap kali daftar harga diperbarui.
      /* Dulu query ini dikunci "WHERE t.tanggal >= DATE_SUB(NOW(), INTERVAL
         2 MONTH)", sehingga setoran yang lebih lama dari dua bulan tidak
         pernah bisa dilihat admin sama sekali — padahal admin seharusnya
         memperoleh SELURUH riwayat transaksi.

         Sekarang standarnya seluruh riwayat, dan pembatasan waktu menjadi
         penyaring yang dipilih sendiri oleh admin. */
      $periode = trim($_GET['periode'] ?? 'semua');
      $cari    = trim($_GET['q'] ?? '');
      $idJenis = (int)($_GET['id_jenis'] ?? 0);
      $dari    = trim($_GET['dari'] ?? '');
      $sampai  = trim($_GET['sampai'] ?? '');

      $where = "1=1"; $types = ''; $args = [];

      // Angka hari diambil dari daftar tetap di bawah ini, bukan dari input
      // pengguna, jadi aman disisipkan langsung ke SQL.
      $peta_hari = ['7' => 7, '30' => 30, '90' => 90];
      if ($periode === 'hari') {
        $where .= " AND DATE(t.tanggal) = CURDATE()";
      } elseif (isset($peta_hari[$periode])) {
        $n = (int)$peta_hari[$periode];
        $where .= " AND t.tanggal >= DATE_SUB(NOW(), INTERVAL {$n} DAY)";
      }

      if ($dari !== '')   { $where .= " AND t.tanggal >= ?"; $types .= 's'; $args[] = $dari.' 00:00:00'; }
      if ($sampai !== '') { $where .= " AND t.tanggal <= ?"; $types .= 's'; $args[] = $sampai.' 23:59:59'; }
      if ($idJenis > 0)   { $where .= " AND t.id_jenis = ?"; $types .= 'i'; $args[] = $idJenis; }
      if ($cari !== '') {
        $where .= " AND (a.nama LIKE ? OR j.jenis LIKE ?)";
        $types .= 'ss'; $like = "%{$cari}%"; $args[] = $like; $args[] = $like;
      }

      // t.id_jenis ikut dikirim supaya form edit tidak perlu menebak jenis
      // dengan mencocokkan teks namanya — cara lama yang rapuh, apalagi
      // sekarang nama jenis bisa diperbaiki/diperpanjang.
      $sql = "SELECT
                t.id_trans, a.nama, t.id_jenis, j.jenis AS jenis_sampah,
                t.harga_satuan AS harga, t.jumlah_setoran,
                ROUND(t.jumlah_setoran * t.harga_satuan) AS nominal, t.tanggal,
                COALESCE(ad.nama, '-') AS dicatat_oleh
              FROM `transaction` t
              JOIN account a ON t.id_user = a.id_user
              JOIN jenis_sampah j ON t.id_jenis = j.id_jenis
              LEFT JOIN account ad ON ad.id_user = t.id_admin
              WHERE $where
              ORDER BY t.tanggal DESC, t.id_trans DESC";

      if ($types === '') {
        $res  = $conn->query($sql);
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
      } else {
        $st = $conn->prepare($sql);
        $st->bind_param($types, ...$args);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
      }
      respond($rows);
    } break;

    case 'stats': {
      /* Angka ringkas untuk kartu di atas dashboard admin.
         "Setoran saya" memakai kolom id_admin, sehingga tiap pengepul bisa
         melihat kontribusinya sendiri, bukan hanya angka gabungan. */
      $id_admin = (int)($_SESSION['id_user'] ?? 0);

      $hariIni = $conn->query("
        SELECT COUNT(*) n, COALESCE(SUM(jumlah_setoran),0) kg,
               COALESCE(SUM(ROUND(jumlah_setoran*harga_satuan)),0) rp
        FROM `transaction` WHERE DATE(tanggal) = CURDATE()")->fetch_assoc();

      $semua = $conn->query("
        SELECT COUNT(*) n, COALESCE(SUM(jumlah_setoran),0) kg,
               COALESCE(SUM(ROUND(jumlah_setoran*harga_satuan)),0) rp
        FROM `transaction`")->fetch_assoc();

      $st = $conn->prepare("
        SELECT COUNT(*) n, COALESCE(SUM(jumlah_setoran),0) kg,
               COALESCE(SUM(ROUND(jumlah_setoran*harga_satuan)),0) rp
        FROM `transaction` WHERE id_admin = ?");
      $st->bind_param("i", $id_admin); $st->execute();
      $saya = $st->get_result()->fetch_assoc();

      $nasabah = $conn->query("SELECT COUNT(*) c FROM account WHERE role='user'")->fetch_assoc();

      // Nasabah hasil pendaftaran mandiri yang masih menunggu dicocokkan.
      $belum = $conn->query("SELECT COUNT(*) c FROM account WHERE role='user' AND status_verifikasi='belum'")->fetch_assoc();

      // Tabel penarikan bisa belum ada pada instalasi lama, jadi hasilnya
      // diperiksa dulu supaya dashboard tidak ikut gagal.
      $pending = 0;
      if ($r = $conn->query("SELECT COUNT(*) c FROM penarikan WHERE status='pending'")) {
        $pending = (int)$r->fetch_assoc()['c'];
      }

      respond([
        'hari_ini'   => ['n'=>(int)$hariIni['n'], 'kg'=>round((float)$hariIni['kg'], 2), 'rp'=>(int)$hariIni['rp']],
        'semua'      => ['n'=>(int)$semua['n'],   'kg'=>round((float)$semua['kg'], 2),   'rp'=>(int)$semua['rp']],
        'saya'       => ['n'=>(int)$saya['n'],    'kg'=>round((float)$saya['kg'], 2),    'rp'=>(int)$saya['rp']],
        'n_nasabah'  => (int)$nasabah['c'],
        'wd_pending' => $pending,
        'belum_verifikasi' => (int)$belum['c'],
      ]);
    } break;

    case 'update': {
      $id        = (int) ($_POST['id'] ?? 0);
      $id_jenis  = (int) ($_POST['id_jenis'] ?? 0);
      $berat     = berat_ke_perseratus($_POST['jumlah'] ?? '');
      if ($id<=0 || $id_jenis<=0 || $berat === null) respond(["error"=>"Data update tidak lengkap/valid. Berat harus lebih dari 0 dan paling banyak dua angka di belakang koma."],400);
      $jumlah    = perseratus_ke_teks($berat);

      $getOld = $conn->prepare("SELECT id_user, id_jenis, jumlah_setoran, harga_satuan FROM `transaction` WHERE id_trans=?");
      $getOld->bind_param("i", $id); $getOld->execute();
      $oldRes = $getOld->get_result();
      if ($oldRes->num_rows === 0) respond(["error"=>"Transaksi tidak ditemukan"],404);
      $old = $oldRes->fetch_assoc();
      $id_user       = (int)$old['id_user'];
      $id_jenis_lama = (int)$old['id_jenis'];
      $berat_lama    = berat_db_ke_perseratus($old['jumlah_setoran']);
      $harga_lama    = (int)$old['harga_satuan'];

      // Nominal lama HARUS memakai harga yang dulu terkunci di baris ini,
      // karena angka itulah yang dahulu ditambahkan ke saldo nasabah.
      // Memakai harga terbaru membuat saldo melenceng setiap kali daftar
      // harga berubah.
      $nominal_lama = nilai_setoran($berat_lama, $harga_lama);

      // Harga untuk nilai barunya:
      // - jenis tidak diganti  -> pertahankan harga terkunci (mengoreksi
      //   berat timbangan bukan alasan untuk menghargai ulang setoran)
      // - jenis diganti        -> pakai harga berlaku milik jenis yang baru
      if ($id_jenis === $id_jenis_lama) {
        $hB = $harga_lama;
      } else {
        $hBrow = $conn->query("SELECT harga FROM jenis_sampah WHERE id_jenis=".$id_jenis);
        $hB = $hBrow && $hBrow->num_rows ? (int)$hBrow->fetch_assoc()['harga'] : 0;
      }
      if ($hB <= 0) respond(["error"=>"Jenis sampah baru tidak valid"],400);
      $nominal_baru = nilai_setoran($berat, $hB);
      $delta = $nominal_baru - $nominal_lama;

      $conn->begin_transaction();
      try {
        $updT = $conn->prepare("UPDATE `transaction` SET id_jenis=?, jumlah_setoran=?, harga_satuan=? WHERE id_trans=?");
        $updT->bind_param("isii", $id_jenis, $jumlah, $hB, $id);
        $updT->execute();

        $cekS = $conn->prepare("SELECT id_saldo, saldo FROM saldo WHERE id_user=?");
        $cekS->bind_param("i", $id_user);
        $cekS->execute();
        $resS = $cekS->get_result();
        if ($resS->num_rows > 0) {
          $rowS = $resS->fetch_assoc();
          $newSaldo = max(0, (int)$rowS['saldo'] + $delta);
          $updS = $conn->prepare("UPDATE saldo SET saldo=? WHERE id_saldo=?");
          $updS->bind_param("ii", $newSaldo, $rowS['id_saldo']);
          $updS->execute();
        }

        $conn->commit();
        respond(["success"=>true]);
      } catch (Throwable $e) {
        $conn->rollback();
        respond(["error"=>"Gagal update transaksi: ".$e->getMessage()],500);
      }
    } break;

    case 'delete': {
      $id = (int) ($_POST['id'] ?? 0);
      if ($id <= 0) respond(["error"=>"ID tidak valid."],400);

      $conn->begin_transaction();
      try {
        $getOld = $conn->prepare("SELECT id_user, id_jenis, jumlah_setoran, harga_satuan FROM `transaction` WHERE id_trans=?");
        $getOld->bind_param("i",$id); $getOld->execute();
        $oldRes = $getOld->get_result();
        if ($oldRes->num_rows === 0) throw new Exception("Transaksi tidak ditemukan.");
        $old = $oldRes->fetch_assoc();
        $id_user = (int)$old['id_user'];
        $id_jenis= (int)$old['id_jenis'];
        $berat_lama = berat_db_ke_perseratus($old['jumlah_setoran']);

        // Sama seperti pada update: kurangi saldo memakai harga yang dulu
        // terkunci, bukan harga terbaru. Ini yang mencegah saldo warga
        // terpotong lebih besar daripada yang pernah masuk.
        $harga = (int)$old['harga_satuan'];
        $nominal_lama = nilai_setoran($berat_lama, $harga);

        $del = $conn->prepare("DELETE FROM `transaction` WHERE id_trans=?");
        $del->bind_param("i",$id); $del->execute();

        if ($nominal_lama > 0) {
          $cekS = $conn->prepare("SELECT id_saldo, saldo FROM saldo WHERE id_user=?");
          $cekS->bind_param("i",$id_user); $cekS->execute();
          $resS = $cekS->get_result();
          if ($resS->num_rows > 0) {
            $rowS = $resS->fetch_assoc();
            $newSaldo = max(0, (int)$rowS['saldo'] - $nominal_lama);
            $updS = $conn->prepare("UPDATE saldo SET saldo=? WHERE id_saldo=?");
            $updS->bind_param("ii",$newSaldo,$rowS['id_saldo']);
            $updS->execute();
          }
        }
        $conn->commit();
        respond(["success"=>true]);
      } catch (Throwable $e) {
        $conn->rollback();
        respond(["error"=>"Gagal menghapus transaksi: ".$e->getMessage()],500);
      }
    } break;

    /* ---------- PENARIKAN SALDO (konsep Deposito) ---------- */
    case 'listWithdrawals': {
      $status = trim($_GET['status'] ?? '');
      $validStatus = in_array($status, ['pending','disetujui','ditolak'], true);

      $sql = "SELECT p.id_tarik, p.id_user, a.nama, a.no_hp, p.jumlah, p.status, p.catatan,
                     p.tanggal_pengajuan, p.tanggal_proses, ap.nama AS diproses_oleh
              FROM penarikan p
              JOIN account a ON a.id_user = p.id_user
              LEFT JOIN account ap ON ap.id_user = p.id_admin";
      if ($validStatus) $sql .= " WHERE p.status = ?";
      $sql .= " ORDER BY (p.status='pending') DESC, p.tanggal_pengajuan DESC";

      if ($validStatus) {
        $st = $conn->prepare($sql);
        $st->bind_param("s", $status);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
      } else {
        $rows = $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
      }
      respond($rows);
    } break;

    case 'processWithdrawal': {
      $id       = (int) ($_POST['id_tarik'] ?? 0);
      $decision = trim($_POST['decision'] ?? '');
      $catatan  = trim($_POST['catatan'] ?? '');
      $id_admin = (int) ($_SESSION['id_user'] ?? 0);

      if ($id<=0 || !in_array($decision, ['approve','reject'], true)) respond(["error"=>"Data tidak valid."],400);
      // Penolakan tanpa alasan membuat nasabah tidak tahu apa yang harus
      // diperbaiki. admin.js sudah mewajibkannya; server memeriksa ulang.
      if ($decision === 'reject' && $catatan === '') respond(["error"=>"Alasan penolakan wajib diisi agar nasabah mengetahui sebabnya."],400);
      if (mb_strlen($catatan) > 255) $catatan = mb_substr($catatan, 0, 255);   // batas kolom catatan

      $conn->begin_transaction();
      try {
        $get = $conn->prepare("SELECT id_user, jumlah, status FROM penarikan WHERE id_tarik=? FOR UPDATE");
        $get->bind_param("i", $id);
        $get->execute();
        $res = $get->get_result();
        if ($res->num_rows === 0) throw new Exception("Pengajuan tidak ditemukan.");
        $row = $res->fetch_assoc();
        if ($row['status'] !== 'pending') throw new Exception("Pengajuan sudah diproses sebelumnya.");

        $id_user = (int)$row['id_user'];
        $jumlah  = (int)$row['jumlah'];

        if ($decision === 'approve') {
          $cekS = $conn->prepare("SELECT id_saldo, saldo FROM saldo WHERE id_user=? FOR UPDATE");
          $cekS->bind_param("i", $id_user);
          $cekS->execute();
          $resS = $cekS->get_result();
          if ($resS->num_rows === 0) throw new Exception("Saldo user tidak ditemukan.");
          $rowS = $resS->fetch_assoc();
          if ($jumlah > (int)$rowS['saldo']) throw new Exception("Saldo tidak mencukupi untuk penarikan ini.");

          $newSaldo = (int)$rowS['saldo'] - $jumlah;
          $updS = $conn->prepare("UPDATE saldo SET saldo=? WHERE id_saldo=?");
          $updS->bind_param("ii", $newSaldo, $rowS['id_saldo']);
          $updS->execute();

          $newStatus = 'disetujui';
        } else {
          $newStatus = 'ditolak';
        }

        $upd = $conn->prepare("UPDATE penarikan SET status=?, catatan=?, id_admin=?, tanggal_proses=NOW() WHERE id_tarik=?");
        $upd->bind_param("ssii", $newStatus, $catatan, $id_admin, $id);
        $upd->execute();

        $conn->commit();
        respond(["success"=>true]);
      } catch (Throwable $e) {
        $conn->rollback();
        respond(["error"=>"Gagal memproses penarikan: ".$e->getMessage()],500);
      }
    } break;

    /* ---------- USER ---------- */
    case 'createUser': {
      $nama   = trim($_POST['nama'] ?? '');
      $no_hp  = trim($_POST['no_hp'] ?? '');
      $alamat = trim($_POST['alamat'] ?? '');
      if ($nama==='' || $no_hp==='') respond(["error"=>"Data user tidak lengkap."],400);

      $cek = $conn->prepare("SELECT id_user FROM account WHERE no_hp=? LIMIT 1");
      $cek->bind_param("s",$no_hp); $cek->execute();
      if ($cek->get_result()->num_rows > 0) respond(["error"=>"No HP sudah terdaftar."],409);

      // Kolom `nama` pada tabel account bersifat UNIQUE. Tanpa pemeriksaan
      // ini, nama kembar menghasilkan error database mentah. Aturan unik
      // itu sendiri tidak boleh dilonggarkan: pencatatan setoran mencari
      // nasabah berdasarkan nama, jadi nama kembar berisiko membuat
      // setoran masuk ke rekening orang lain.
      $cekNama = $conn->prepare("SELECT id_user FROM account WHERE nama=? LIMIT 1");
      $cekNama->bind_param("s",$nama); $cekNama->execute();
      if ($cekNama->get_result()->num_rows > 0) respond(["error"=>"Nama sudah dipakai akun lain. Gunakan nama yang berbeda, misalnya tambahkan nama padukuhan."],409);

      $password = password_hash("user123", PASSWORD_DEFAULT);

      /* Nasabah yang didaftarkan lewat dashboard langsung berstatus
         terverifikasi: petugas sudah bertatap muka dengan orangnya saat
         mengisi formulir ini. Inilah bedanya dengan pendaftaran mandiri
         di register.php, yang masuk berstatus 'belum'. */
      $id_admin = (int)($_SESSION['id_user'] ?? 0);
      if ($id_admin <= 0) $id_admin = null;

      $ins = $conn->prepare(
        "INSERT INTO account (nama, no_hp, alamat, password, role, status_verifikasi, id_verifikator, tanggal_verifikasi)
         VALUES (?, ?, ?, ?, 'user', 'terverifikasi', ?, NOW())"
      );
      $ins->bind_param("ssssi", $nama, $no_hp, $alamat, $password, $id_admin);
      if ($ins->execute()) respond(["success"=>true]);
      respond(["error"=>"Gagal menambah user: ".$ins->error],500);
    } break;

    case 'readUser': {
      // status_verifikasi ikut dikirim agar tabel nasabah bisa menandai
      // siapa yang masih menunggu dicocokkan petugas.
      $sql = "SELECT a.id_user, a.nama, a.no_hp, a.alamat, a.role,
                     a.status_verifikasi,
                     COALESCE(v.nama,'-') AS diverifikasi_oleh,
                     a.tanggal_verifikasi
              FROM account a
              LEFT JOIN account v ON v.id_user = a.id_verifikator
              WHERE a.role='user'
              ORDER BY (a.status_verifikasi='belum') DESC, a.id_user ASC";
      $res = $conn->query($sql);
      respond($res ? $res->fetch_all(MYSQLI_ASSOC) : []);
    } break;

    case 'verifyUser': {
      /* Verifikasi nasabah: petugas mencocokkan orang yang datang dengan
         akun yang sudah terdaftar, melengkapi alamatnya, lalu menandainya
         sah. Sejak titik ini setorannya boleh dicatat. */
      $id     = (int)($_POST['id_user'] ?? 0);
      $alamat = trim($_POST['alamat'] ?? '');
      if ($id <= 0) respond(["error"=>"ID nasabah tidak valid."],400);
      if ($alamat === '') respond(["error"=>"Alamat atau padukuhan wajib diisi saat verifikasi."],400);

      $cek = $conn->prepare("SELECT nama, role, status_verifikasi FROM account WHERE id_user=? LIMIT 1");
      $cek->bind_param("i",$id); $cek->execute();
      $row = $cek->get_result()->fetch_assoc();
      if (!$row) respond(["error"=>"Nasabah tidak ditemukan."],404);
      if ($row['role'] !== 'user') respond(["error"=>"Hanya akun nasabah yang diverifikasi di sini."],400);
      if ($row['status_verifikasi'] === 'terverifikasi') respond(["error"=>"Nasabah ini sudah terverifikasi."],409);

      $id_admin = (int)($_SESSION['id_user'] ?? 0);
      if ($id_admin <= 0) $id_admin = null;

      $upd = $conn->prepare(
        "UPDATE account
            SET alamat=?, status_verifikasi='terverifikasi',
                id_verifikator=?, tanggal_verifikasi=NOW()
          WHERE id_user=?"
      );
      $upd->bind_param("sii", $alamat, $id_admin, $id);
      if ($upd->execute()) respond(["success"=>true, "nama"=>$row['nama']]);
      respond(["error"=>"Gagal memverifikasi: ".$upd->error],500);
    } break;

    /* ---------- KATEGORI ---------- */
    case 'readKategori': {
      $res = $conn->query("SELECT id_kategori, kategori FROM kategori ORDER BY id_kategori ASC");
      if ($res === false) respond(["error"=>"Query failed: ".$conn->error],500);
      respond($res->fetch_all(MYSQLI_ASSOC));
    } break;

    /* ---------- JENIS SAMPAH ---------- */
    case 'readSampah': {
      $res = $conn->query("SELECT id_jenis, jenis, harga, id_kategori FROM jenis_sampah ORDER BY id_jenis ASC");
      if ($res === false) respond(["error"=>"Query failed: ".$conn->error],500);
      respond($res->fetch_all(MYSQLI_ASSOC));
    } break;

    case 'createJenis': {
      $id_kategori = (int) ($_POST['id_kategori'] ?? 0);
      $nama_jenis  = trim($_POST['nama_jenis'] ?? '');
      $harga       = (int) ($_POST['harga'] ?? 0);
      if ($id_kategori<=0 || $nama_jenis==='' || $harga<=0) respond(["error"=>"Data jenis sampah tidak lengkap/valid."],400);

      $cekKat = $conn->prepare("SELECT id_kategori FROM kategori WHERE id_kategori=? LIMIT 1");
      $cekKat->bind_param("i",$id_kategori); $cekKat->execute();
      if ($cekKat->get_result()->num_rows===0) respond(["error"=>"Kategori tidak valid."],400);

      $ins = $conn->prepare("INSERT INTO jenis_sampah (id_kategori, jenis, harga) VALUES (?, ?, ?)");
      $ins->bind_param("isi",$id_kategori,$nama_jenis,$harga);
      if ($ins->execute()) {
        // Jenis baru dicatat sebagai perubahan dari harga 0, supaya kalurahan
        // dapat menelusuri kapan dan oleh siapa jenis itu mulai diterima.
        catat_riwayat_harga($conn, $conn->insert_id, 0, $harga, $_SESSION['id_user'] ?? null);
        respond(["success"=>true]);
      }
      respond(["error"=>"Gagal menambah jenis sampah: ".$ins->error],500);
    } break;

    case 'updateJenis': {
      $id_jenis    = (int)($_POST['id_jenis'] ?? 0);
      $nama_jenis  = trim($_POST['nama_jenis'] ?? '');
      $harga       = (int)($_POST['harga'] ?? 0);
      $id_kategori = isset($_POST['id_kategori']) ? (int)$_POST['id_kategori'] : 0;

      if ($id_jenis<=0 || $nama_jenis==='' || $harga<=0) respond(["error"=>"Data update jenis tidak lengkap/valid."],400);

      // Simpan harga lama SEBELUM di-update, untuk bahan riwayat harga.
      $hOld = $conn->prepare("SELECT harga FROM jenis_sampah WHERE id_jenis=? LIMIT 1");
      $hOld->bind_param("i",$id_jenis); $hOld->execute();
      $rOld = $hOld->get_result()->fetch_assoc();
      if (!$rOld) respond(["error"=>"Jenis sampah tidak ditemukan."],404);
      $harga_lama = (int)$rOld['harga'];

      if ($id_kategori>0) {
        $cekK = $conn->prepare("SELECT 1 FROM kategori WHERE id_kategori=? LIMIT 1");
        $cekK->bind_param("i",$id_kategori); $cekK->execute();
        if ($cekK->get_result()->num_rows===0) respond(["error"=>"Kategori tidak valid"],400);
        $upd = $conn->prepare("UPDATE jenis_sampah SET jenis=?, harga=?, id_kategori=? WHERE id_jenis=?");
        $upd->bind_param("siii",$nama_jenis,$harga,$id_kategori,$id_jenis);
      } else {
        $upd = $conn->prepare("UPDATE jenis_sampah SET jenis=?, harga=? WHERE id_jenis=?");
        $upd->bind_param("sii",$nama_jenis,$harga,$id_jenis);
      }
      if ($upd->execute()) {
        catat_riwayat_harga($conn, $id_jenis, $harga_lama, $harga, $_SESSION['id_user'] ?? null);
        respond(["success"=>true]);
      }
      respond(["error"=>"Gagal update jenis: ".$upd->error],500);
    } break;

    case 'deleteJenis': {
      $id_jenis = (int)($_POST['id_jenis'] ?? 0);
      if ($id_jenis<=0) respond(["error"=>"ID jenis tidak valid."],400);

      $cek = $conn->prepare("SELECT COUNT(*) c FROM `transaction` WHERE id_jenis=?");
      $cek->bind_param("i",$id_jenis); $cek->execute();
      if ((int)$cek->get_result()->fetch_assoc()['c'] > 0)
        respond(["error"=>"Tidak bisa menghapus: jenis sudah dipakai pada transaksi."],400);

      $del = $conn->prepare("DELETE FROM jenis_sampah WHERE id_jenis=?");
      $del->bind_param("i",$id_jenis);
      if ($del->execute()) respond(["success"=>true]);
      respond(["error"=>"Gagal menghapus jenis: ".$del->error],500);
    } break;

    /* ---------- GANTI PASSWORD ADMIN ---------- */
    case 'changePassword': {
      $old = $_POST['old_password'] ?? '';
      $new = $_POST['new_password'] ?? '';

      if (strlen(trim($new)) < 6) respond(["success"=>false,"error"=>"Minimal 6 karakter."],400);
      if ($old === $new) respond(["success"=>false,"error"=>"Password baru tidak boleh sama dengan password lama."],400);

      $id_admin = (int)($_SESSION['id_user'] ?? 0);
      if ($id_admin <= 0) respond(["error"=>"Unauthorized"],403);

      $st = $conn->prepare("SELECT password FROM account WHERE id_user=? LIMIT 1");
      $st->bind_param("i",$id_admin);
      $st->execute(); $st->bind_result($pwd_db);
      if(!$st->fetch()){ $st->close(); respond(["success"=>false,"error"=>"User tidak ditemukan."],404); }
      $st->close();

      $valid = false;
      if (strpos($pwd_db,'$2y$')===0) {
        $valid = password_verify($old,$pwd_db);
      } else {
        $valid = hash_equals($pwd_db, $old);
      }
      if (!$valid) respond(["success"=>false,"error"=>"Password lama salah."],400);

      $hash = password_hash($new, PASSWORD_DEFAULT);
      $up = $conn->prepare("UPDATE account SET password=? WHERE id_user=?");
      $up->bind_param("si",$hash,$id_admin);
      $ok = $up->execute(); $up->close();

      respond(["success"=>$ok]);
    } break;

    default:
      respond(["error"=>"Invalid action"],400);
  }
  exit();
}

/* =======================================================================
   Render Halaman (no ?action)
======================================================================= */
// admin.css lama tidak lagi dipakai; gayanya diganti AdminLTE 3 plus
// admin_lte.css (lihat file tersebut untuk lapisan kompatibilitasnya).
$css  = 'admin_lte.css?v=' . (file_exists('admin_lte.css') ? filemtime('admin_lte.css') : time());
$js1  = 'admin.js?v='    . (file_exists('admin.js')    ? filemtime('admin.js')    : time());
$js2  = 'admin.ui.js?v=' . (file_exists('admin.ui.js') ? filemtime('admin.ui.js') : time());
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Dashboard Admin - Bank Sampah Karangsewu</title>
  <meta name="theme-color" content="#2e7d32">

  <!-- Urutan CSS AdminLTE: Font Awesome -> AdminLTE -> CSS kustom -->
  <link rel="stylesheet" href="assets/fonts/fonts.css"><!-- huruf Inter, sama dengan beranda -->
  <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
  <link rel="stylesheet" href="assets/adminlte/css/adminlte.min.css">
  <link rel="stylesheet" href="<?= $css ?>">
  <!-- Mode gelap diterapkan SEBELUM halaman digambar agar tidak berkedip putih -->
  <script>(function(){try{var t=localStorage.getItem('tema');if(t!=='terang'&&(t==='gelap'||matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('tema-gelap','dark-mode');}}catch(e){}})();</script>
  <link rel="stylesheet" href="tema.css?v=4"/>
  <link rel="stylesheet" href="mobile.css?v=5"/>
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
      </li>      <li class="nav-item">
        <span class="navbar-text d-none d-md-inline mr-2">
          <span class="badge badge-success">Role: Admin</span>
        </span>
      </li>
      <li class="nav-item dropdown">
        <a class="nav-link" data-toggle="dropdown" href="#">
          <i class="far fa-user-circle mr-1"></i>
          <?= htmlspecialchars($_SESSION['nama'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?>
        </a>
        <div class="dropdown-menu dropdown-menu-right">
          <span class="dropdown-item dropdown-header">Admin / Pengepul</span>
          <div class="dropdown-divider"></div>
          <!-- id="openPw" dipakai admin.js untuk membuka modal ganti password -->
          <button type="button" class="dropdown-item" id="openPw">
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
        <div class="image"><i class="fas fa-user-tie text-white"></i></div>
        <div class="info">
          <span class="d-block text-white"><?= htmlspecialchars($_SESSION['nama'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?></span>
          <small class="text-muted">Admin / Pengepul</small>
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
            <a href="#setoran" class="nav-link" data-panel="setoran">
              <i class="nav-icon fas fa-plus-circle"></i><p>Catat Setoran</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#histori" class="nav-link" data-panel="histori">
              <i class="nav-icon fas fa-history"></i><p>Riwayat Transaksi</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#sampah" class="nav-link" data-panel="sampah">
              <i class="nav-icon fas fa-recycle"></i><p>Jenis Sampah</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#users" class="nav-link" data-panel="users">
              <i class="nav-icon fas fa-users"></i><p>Nasabah</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#penarikan" class="nav-link" data-panel="penarikan">
              <i class="nav-icon fas fa-money-bill-wave"></i>
              <p>Penarikan <span class="badge badge-warning right" id="navBadgeWd">0</span></p>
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
            <small class="text-muted" id="pageSub">Ringkasan kegiatan bank sampah.</small>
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

        <!-- ======================= PANEL: IKHTISAR ====================== -->
        <div class="content-panel" id="ikhtisar" data-title="Ikhtisar" data-sub="Ringkasan kegiatan bank sampah.">
          <div class="row">
            <div class="col-lg-3 col-6">
              <div class="small-box bg-success">
                <div class="inner">
                  <h3 id="stHariIniN">0</h3>
                  <p>Setoran hari ini</p>
                </div>
                <div class="icon"><i class="fas fa-receipt"></i></div>
                <span class="small-box-footer" id="stHariIniSub">0 kg · Rp 0</span>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-info">
                <div class="inner">
                  <h3 id="stTotalKg">0 kg</h3>
                  <p>Total sampah terkumpul</p>
                </div>
                <div class="icon"><i class="fas fa-recycle"></i></div>
                <span class="small-box-footer" id="stTotalSub">0 transaksi · Rp 0</span>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-primary">
                <div class="inner">
                  <h3 id="stSayaN">0</h3>
                  <p>Dicatat oleh saya</p>
                </div>
                <div class="icon"><i class="fas fa-user-check"></i></div>
                <span class="small-box-footer" id="stSayaSub">0 kg · Rp 0</span>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-warning">
                <div class="inner">
                  <h3 id="stNasabah">0</h3>
                  <p>Nasabah terdaftar</p>
                </div>
                <div class="icon"><i class="fas fa-users"></i></div>
                <!-- Dua tautan: #stWdPending dipantau skrip panel di bawah
                     halaman untuk mengisi lencana Penarikan di sidebar, jadi
                     elemennya tidak boleh dihilangkan. -->
                <a href="#users" data-panel="users" class="small-box-footer">
                  <span id="stBelumVerif">0</span> menunggu verifikasi <i class="fas fa-arrow-circle-right"></i>
                </a>
                <a href="#penarikan" data-panel="penarikan" class="small-box-footer">
                  <span id="stWdPending">0</span> penarikan menunggu <i class="fas fa-arrow-circle-right"></i>
                </a>
              </div>
            </div>
          </div>

          <div class="row">
            <div class="col-lg-7">
              <div class="card card-success card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-bolt mr-1"></i> Aksi Cepat</h3></div>
                <div class="card-body">
                  <div class="row text-center">
                    <div class="col-6 col-md-3 mb-2">
                      <a href="#setoran" data-panel="setoran" class="btn btn-outline-success btn-block py-3">
                        <i class="fas fa-plus-circle d-block mb-1 fa-lg"></i> Catat Setoran
                      </a>
                    </div>
                    <div class="col-6 col-md-3 mb-2">
                      <a href="#histori" data-panel="histori" class="btn btn-outline-primary btn-block py-3">
                        <i class="fas fa-history d-block mb-1 fa-lg"></i> Riwayat
                      </a>
                    </div>
                    <div class="col-6 col-md-3 mb-2">
                      <a href="#users" data-panel="users" class="btn btn-outline-info btn-block py-3">
                        <i class="fas fa-user-plus d-block mb-1 fa-lg"></i> Nasabah
                      </a>
                    </div>
                    <div class="col-6 col-md-3 mb-2">
                      <a href="#penarikan" data-panel="penarikan" class="btn btn-outline-warning btn-block py-3">
                        <i class="fas fa-money-bill-wave d-block mb-1 fa-lg"></i> Penarikan
                      </a>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div class="col-lg-5">
              <div class="card card-primary card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-info-circle mr-1"></i> Catatan</h3></div>
                <div class="card-body">
                  <div class="callout callout-info py-2">
                    <small>
                      Nilai setoran dikunci pada harga saat dicatat. Perubahan daftar harga
                      di kemudian hari tidak mengubah transaksi yang sudah terjadi.
                    </small>
                  </div>
                  <div class="callout callout-warning py-2 mb-0">
                    <small>
                      Setiap perubahan harga tercatat beserta nama pengubahnya, dan dapat
                      dilihat kelurahan melalui dashboard Super Admin.
                    </small>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- ======================== PANEL: SETORAN ====================== -->
        <div class="content-panel" id="setoran" data-title="Catat Setoran" data-sub="Timbang sampah warga lalu catat di sini." hidden>
          <div class="row">
            <div class="col-lg-6">
              <div class="card card-success card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-weight-hanging mr-1"></i> Form Transaksi</h3></div>
                <form id="transaksiForm" autocomplete="off">
                  <div class="card-body">
                    <div class="form-group">
                      <label for="nama">Nama penyetor</label>
                      <!-- Saran nama diisi admin.js dari daftar nasabah. Mengetik nama
                           "persis" rawan salah ketik, apalagi bila ada nama yang mirip. -->
                      <input type="text" id="nama" class="form-control" list="nasabahList"
                             placeholder="Ketik nama, lalu pilih dari saran" aria-describedby="namaStatus" required>
                      <datalist id="nasabahList"></datalist>
                      <!-- Status nasabah langsung terlihat begitu nama dipilih, sehingga
                           nasabah yang belum terverifikasi dapat dilengkapi sebelum menimbang. -->
                      <div id="namaStatus" class="mt-2" aria-live="polite" hidden></div>
                      <small class="form-text text-muted">
                        Hanya akun nasabah yang bisa menerima setoran.
                      </small>
                    </div>

                    <div class="form-group">
                      <label for="jenis">Jenis sampah</label>
                      <select id="jenis" class="form-control" required></select>
                    </div>

                    <div class="form-group">
                      <label for="jumlah">Berat (kg)</label>
                      <input type="number" id="jumlah" class="form-control" min="0.01" step="0.01" inputmode="decimal" placeholder="contoh: 2,5" required>
                      <small class="form-text text-muted">Boleh pecahan sampai dua angka di belakang koma, misalnya 2,5 atau 0,75.</small>
                    </div>

                    <!-- Kalkulasi langsung, diisi admin.js -->
                    <div id="calcBox" class="calc" aria-live="polite">
                      <div>Harga/kg: <strong id="hargaPerKg">Rp 0</strong></div>
                      <div>Total: <strong id="totalNominal">Rp 0</strong></div>
                    </div>
                  </div>
                  <div class="card-footer">
                    <button type="submit" class="btn btn-success"><i class="fas fa-save mr-1"></i> Tambah</button>
                    <button type="reset" class="btn btn-default">Reset</button>
                  </div>
                </form>
              </div>
            </div>

            <div class="col-lg-6">
              <div class="card card-info card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-lightbulb mr-1"></i> Cara Mencatat</h3></div>
                <div class="card-body">
                  <ol class="pl-3 mb-0">
                    <li class="mb-2">Timbang sampah warga dan pisahkan menurut jenisnya.</li>
                    <li class="mb-2">Ketik nama penyetor, lalu pilih dari saran yang muncul. Bila nasabah belum terverifikasi, tekan <strong>Verifikasi</strong> dan lengkapi alamatnya.</li>
                    <li class="mb-2">Pilih jenis sampah — harga per kilogram muncul otomatis.</li>
                    <li class="mb-2">Masukkan berat, lalu periksa total yang tertera.</li>
                    <li>Tekan <strong>Tambah</strong>. Saldo tabungan warga langsung bertambah.</li>
                  </ol>
                </div>
                <div class="card-footer text-muted">
                  <small>Nama Anda tercatat pada setiap transaksi yang Anda simpan.</small>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- ======================== PANEL: RIWAYAT ====================== -->
        <div class="content-panel" id="histori" data-title="Riwayat Transaksi" data-sub="Seluruh setoran yang pernah dicatat." hidden>
          <div class="card card-primary card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-filter mr-1"></i> Penyaring</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="form-row">
                <div class="col-md-3 mb-2">
                  <label class="small mb-1" for="trxPeriode">Periode</label>
                  <select id="trxPeriode" class="form-control form-control-sm">
                    <option value="semua">Semua waktu</option>
                    <option value="hari">Hari ini</option>
                    <option value="7">7 hari terakhir</option>
                    <option value="30">30 hari terakhir</option>
                    <option value="90">90 hari terakhir</option>
                    <option value="custom">Pilih tanggal…</option>
                  </select>
                </div>
                <div class="col-md-3 mb-2">
                  <label class="small mb-1" for="trxJenisFilter">Jenis sampah</label>
                  <select id="trxJenisFilter" class="form-control form-control-sm">
                    <option value="">Semua jenis</option>
                  </select>
                </div>
                <div class="col-md-4 mb-2">
                  <label class="small mb-1" for="trxSearch">Cari</label>
                  <div class="input-group input-group-sm">
                    <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
                    <input id="trxSearch" type="text" class="form-control" placeholder="Nama nasabah / jenis…" autocomplete="off">
                    <div class="input-group-append">
                      <button id="trxClearSearch" class="btn btn-default clear" type="button" title="Bersihkan">&times;</button>
                    </div>
                  </div>
                </div>
                <div class="col-md-2 mb-2 d-flex align-items-end">
                  <button id="trxReload" class="btn btn-sm btn-primary btn-block">
                    <i class="fas fa-sync-alt mr-1"></i> Muat Ulang
                  </button>
                </div>
              </div>

              <!-- Tampil hanya saat periode "Pilih tanggal…" dipilih -->
              <div class="form-row align-items-end" id="trxDateRange" hidden>
                <div class="col-md-3 mb-2">
                  <label class="small mb-1" for="trxDari">Dari tanggal</label>
                  <input type="date" id="trxDari" class="form-control form-control-sm">
                </div>
                <div class="col-md-3 mb-2">
                  <label class="small mb-1" for="trxSampai">Sampai tanggal</label>
                  <input type="date" id="trxSampai" class="form-control form-control-sm">
                </div>
                <div class="col-md-2 mb-2">
                  <button id="trxApplyDate" class="btn btn-sm btn-primary btn-block">Terapkan</button>
                </div>
              </div>
            </div>
          </div>

          <div class="card card-outline card-secondary">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-list mr-1"></i> Daftar Transaksi</h3></div>
            <div class="card-body">
              <div class="table-responsive">
                <table id="riwayat" class="table table-hover table-sm table-striped text-nowrap mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th>ID</th>
                      <th>Nama</th>
                      <th>Jenis Sampah</th>
                      <th class="num">Jumlah (kg)</th>
                      <th class="num">Harga/kg</th>
                      <th class="num">Nominal</th>
                      <th class="hide-mobile">Dicatat oleh</th>
                      <th>Tanggal</th>
                      <th class="hide-mobile">Aksi</th>
                    </tr>
                  </thead>
                  <tbody><!-- diisi admin.js --></tbody>
                </table>
              </div>
            </div>
            <div class="card-footer d-flex justify-content-between flex-wrap py-2">
              <div id="trxCount" class="text-muted small">0 transaksi</div>
              <div id="trxSum" class="text-muted small"></div>
            </div>
          </div>
        </div>

        <!-- ===================== PANEL: JENIS SAMPAH ==================== -->
        <div class="content-panel" id="sampah" data-title="Jenis Sampah" data-sub="Daftar jenis sampah yang diterima beserta harganya." hidden>
          <div class="row">
            <div class="col-lg-7">
              <div class="card card-warning card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-recycle mr-1"></i> Daftar Jenis Sampah</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <div class="table-responsive">
                    <table id="sampahTable" class="table table-hover table-sm table-striped mb-0">
                      <thead class="thead-light">
                        <tr>
                          <th style="width:60px">ID</th>
                          <th>Nama Jenis</th>
                          <th>Harga/kg</th>
                          <th style="width:130px">Aksi</th>
                        </tr>
                      </thead>
                      <tbody><!-- diisi admin.js --></tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>

            <div class="col-lg-5">
              <div class="card card-success card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-plus mr-1"></i> Tambah Jenis Sampah</h3></div>
                <form id="sampahForm" autocomplete="off">
                  <div class="card-body">
                    <div class="form-group">
                      <label for="sampah_kategori">Kategori</label>
                      <select id="sampah_kategori" class="form-control" required></select>
                    </div>
                    <div class="form-group">
                      <label for="sampah_nama">Nama Jenis</label>
                      <input type="text" id="sampah_nama" class="form-control" maxlength="100"
                             placeholder="contoh: HDPE (Jerigen, Botol Sampo)" required>
                    </div>
                    <div class="form-group mb-0">
                      <label for="sampah_harga">Harga per kg</label>
                      <input type="number" id="sampah_harga" class="form-control" min="100" step="50"
                             placeholder="contoh: 3000" required>
                    </div>
                  </div>
                  <div class="card-footer">
                    <button type="submit" class="btn btn-success"><i class="fas fa-plus mr-1"></i> Tambah Jenis</button>
                    <p class="text-muted mb-0 mt-2" style="font-size:12px">
                      Perubahan harga tercatat otomatis beserta nama pengubahnya, dan bisa
                      dilihat kelurahan melalui dashboard Super Admin. Transaksi yang sudah
                      terjadi tidak ikut berubah nilainya.
                    </p>
                  </div>
                </form>
              </div>
            </div>
          </div>
        </div>

        <!-- ======================== PANEL: NASABAH ====================== -->
        <div class="content-panel" id="users" data-title="Nasabah" data-sub="Daftar warga penabung sampah." hidden>
          <div class="row">
            <div class="col-lg-8">
              <div class="card card-info card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-users mr-1"></i> Daftar Nasabah</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <div class="form-row align-items-center mb-3">
                    <div class="col-md-7 mb-2 mb-md-0">
                      <div class="input-group input-group-sm">
                        <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
                        <input id="userSearch" type="text" class="form-control"
                               placeholder="Cari id / nama / no hp / alamat…" autocomplete="off">
                        <div class="input-group-append">
                          <button id="clearSearch" class="btn btn-default clear" type="button" title="Bersihkan">&times;</button>
                        </div>
                      </div>
                    </div>
                    <div class="col-md-5">
                      <div class="custom-control custom-switch">
                        <input type="checkbox" class="custom-control-input" id="onlyUsers" checked>
                        <label class="custom-control-label" for="onlyUsers">Hanya role: user</label>
                      </div>
                    </div>
                  </div>

                  <!-- Urutan kolom tidak boleh diubah: admin.ui.js membaca
                       kolom ke-5 (Role) untuk menyaring tabel ini. -->
                  <div class="table-responsive">
                    <!-- Kolom Status dan Aksi sengaja ditaruh SESUDAH Role.
                         admin.ui.js menyaring tabel ini lewat indeks kolom
                         ke-5 (Role); menyisipkan kolom sebelum itu akan
                         mematikan penyaringnya. -->
                    <table id="userTable" class="table table-hover table-sm table-striped mb-0">
                      <thead class="thead-light">
                        <tr>
                          <th style="width:60px">ID</th>
                          <th>Nama</th>
                          <th>No HP</th>
                          <th>Alamat</th>
                          <th>Role</th>
                          <th>Status</th>
                          <th style="width:110px">Aksi</th>
                        </tr>
                      </thead>
                      <tbody><!-- diisi admin.js --></tbody>
                    </table>
                  </div>
                </div>
                <div class="card-footer py-2">
                  <div id="userCount" class="text-muted small">0 user</div>
                </div>
              </div>
            </div>

            <div class="col-lg-4">
              <div class="card card-success card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-user-plus mr-1"></i> Tambah Nasabah</h3></div>
                <form id="userForm" autocomplete="off">
                  <div class="card-body">
                    <div class="form-group">
                      <label for="user_nama">Nama</label>
                      <input type="text" id="user_nama" class="form-control" placeholder="Nama lengkap" required>
                      <small class="form-text text-muted">
                        Nama harus unik. Bila ada yang sama, tambahkan nama padukuhan.
                      </small>
                    </div>
                    <div class="form-group">
                      <label for="user_hp">No HP</label>
                      <input type="text" id="user_hp" class="form-control" placeholder="08xxxx" inputmode="numeric" required>
                    </div>
                    <div class="form-group">
                      <label for="user_alamat">Alamat</label>
                      <input type="text" id="user_alamat" class="form-control" placeholder="(opsional)">
                    </div>
                    <div class="callout callout-info py-2 mb-0">
                      <small>Password awal nasabah: <code>user123</code></small>
                    </div>
                  </div>
                  <div class="card-footer">
                    <button type="submit" class="btn btn-success"><i class="fas fa-plus mr-1"></i> Tambah User</button>
                  </div>
                </form>
              </div>
            </div>
          </div>
        </div>

        <!-- ======================= PANEL: PENARIKAN ===================== -->
        <div class="content-panel" id="penarikan" data-title="Penarikan Saldo" data-sub="Setujui atau tolak pengajuan pencairan tabungan warga." hidden>
          <div class="card card-warning card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-money-bill-wave mr-1"></i> Pengajuan Penarikan</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="form-row align-items-center mb-3">
                <div class="col-md-3 mb-2 mb-md-0">
                  <select id="wdStatusFilter" class="form-control form-control-sm">
                    <option value="pending">Menunggu</option>
                    <option value="">Semua</option>
                    <option value="disetujui">Disetujui</option>
                    <option value="ditolak">Ditolak</option>
                  </select>
                </div>
                <div class="col-md-2">
                  <button id="reloadWd" class="btn btn-sm btn-primary btn-block">
                    <i class="fas fa-sync-alt mr-1"></i> Muat Ulang
                  </button>
                </div>
              </div>

              <div class="table-responsive">
                <table id="wdTable" class="table table-hover table-sm table-striped text-nowrap mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th>ID</th>
                      <th>Nama</th>
                      <th>No HP</th>
                      <th>Jumlah</th>
                      <th>Status</th>
                      <th>Diajukan</th>
                      <th class="hide-mobile">Diproses oleh</th>
                      <th class="hide-mobile">Catatan</th>
                      <th>Aksi</th>
                    </tr>
                  </thead>
                  <tbody><!-- diisi admin.js --></tbody>
                </table>
              </div>
            </div>
            <div class="card-footer text-muted py-2">
              <small>Menyetujui penarikan langsung memotong saldo tabungan warga.</small>
            </div>
          </div>
        </div>

      </div>
    </section>
  </div>

  <!-- ============================= FOOTER =========================== -->
  <footer class="main-footer text-sm">
    <div class="float-right d-none d-sm-inline">
      📍 Desa Karangsewu &nbsp;|&nbsp; 🌐 @banksampahkarangsewu
    </div>
    <strong>&copy; <?= date('Y'); ?> Bank Sampah Karangsewu.</strong> Dashboard Admin.
  </footer>
</div>
<!-- ./wrapper -->


<!-- =====================================================================
     MODAL — markup dan seluruh id dipertahankan persis seperti semula,
     karena admin.js membuka/menutupnya dengan menambah class "open".
     Yang berubah hanya gaya isinya (mengikuti form Bootstrap).
     ===================================================================== -->

<!-- Modal Ganti Password (Admin) -->
<div class="modal" id="pwModal" aria-hidden="true" role="dialog" aria-label="Ganti Password">
  <div class="modal__content">
    <h5 class="mb-3"><i class="fas fa-key mr-1"></i> Ganti Password</h5>
    <form id="pwForm" autocomplete="off">
      <div class="form-group">
        <label for="old_password">Password lama</label>
        <span class="pw-wrap">
          <input type="password" id="old_password" name="old_password" class="form-control"
                 autocomplete="current-password" required>
          <button type="button" class="pw-toggle" aria-label="Tampilkan/Sembunyikan">👁</button>
        </span>
      </div>

      <div class="form-group mb-1">
        <label for="new_password">Password baru (min 6)</label>
        <span class="pw-wrap">
          <input type="password" id="new_password" name="new_password" class="form-control"
                 minlength="6" autocomplete="new-password" required>
          <button type="button" class="pw-toggle" aria-label="Tampilkan/Sembunyikan">👁</button>
        </span>
      </div>

      <div class="pw-meter" aria-hidden="true">
        <div class="pw-meter__bar" id="pwBar"></div>
        <div class="pw-meter__text" id="pwText">Kekuatan: -</div>
      </div>

      <div class="form-group mt-3">
        <label for="confirm_password">Konfirmasi password baru</label>
        <span class="pw-wrap">
          <input type="password" id="confirm_password" class="form-control"
                 minlength="6" autocomplete="new-password" required>
          <button type="button" class="pw-toggle" aria-label="Tampilkan/Sembunyikan">👁</button>
        </span>
      </div>

      <div class="pw-hint">
        Tips: gunakan huruf besar/kecil, angka, dan simbol untuk kata sandi yang kuat.
      </div>

      <div class="actions mt-3">
        <button type="submit" class="btn btn-success" id="pwSave">Simpan</button>
        <button type="button" class="btn btn-default" id="pwCancel">Batal</button>
      </div>
    </form>
  </div>
  <div class="modal__backdrop" id="pwBackdrop"></div>
</div>

<!-- Modal Edit Transaksi -->
<div class="modal" id="trxModal" aria-hidden="true" role="dialog" aria-label="Edit Transaksi">
  <div class="modal__content">
    <h5 class="mb-3">
      <i class="fas fa-edit mr-1"></i> Edit Transaksi
      <span id="trxEditId" class="text-muted"></span>
    </h5>
    <form id="trxEditForm" autocomplete="off">
      <input type="hidden" id="trx_id">

      <p class="text-muted mb-3">Nasabah: <strong id="trxEditNama">-</strong></p>

      <div class="form-group">
        <label for="trx_jenis">Jenis sampah</label>
        <select id="trx_jenis" class="form-control" required></select>
      </div>

      <div class="form-group">
        <label for="trx_jumlah">Berat (kg)</label>
        <input type="number" id="trx_jumlah" class="form-control" min="0.01" step="0.01" inputmode="decimal" required>
      </div>

      <div class="calc" aria-live="polite">
        <div>Nilai lama: <strong id="trxNilaiLama">Rp 0</strong></div>
        <div>Nilai baru: <strong id="trxNilaiBaru">Rp 0</strong></div>
        <div>Perubahan saldo: <strong id="trxSelisih">Rp 0</strong></div>
      </div>

      <div class="pw-hint">
        Mengubah transaksi otomatis menyesuaikan saldo nasabah sebesar selisihnya.
        Bila jenis sampah tidak diganti, harga yang dipakai tetap harga saat setoran dicatat.
      </div>

      <div class="actions mt-3">
        <button type="submit" class="btn btn-success" id="trxSave">Simpan</button>
        <button type="button" class="btn btn-default" id="trxCancel">Batal</button>
      </div>
    </form>
  </div>
  <div class="modal__backdrop" id="trxBackdrop"></div>
</div>

<!-- Modal Edit Jenis Sampah -->
<div class="modal" id="jenisModal" aria-hidden="true" role="dialog" aria-label="Edit Jenis Sampah">
  <div class="modal__content">
    <h5 class="mb-3">
      <i class="fas fa-recycle mr-1"></i> Edit Jenis Sampah
      <span id="jenisEditId" class="text-muted"></span>
    </h5>
    <form id="jenisEditForm" autocomplete="off">
      <input type="hidden" id="jenis_id">

      <div class="form-group">
        <label for="jenis_nama">Nama jenis</label>
        <input type="text" id="jenis_nama" class="form-control" maxlength="100" required>
      </div>

      <div class="form-group">
        <label for="jenis_kategori">Kategori</label>
        <select id="jenis_kategori" class="form-control" required></select>
      </div>

      <div class="form-group">
        <label for="jenis_harga">Harga per kg</label>
        <input type="number" id="jenis_harga" class="form-control" min="100" step="50" required>
      </div>

      <div class="pw-hint">
        Perubahan harga dicatat otomatis beserta nama pengubahnya.
        Transaksi yang sudah terjadi tetap memakai harga lamanya, jadi
        saldo nasabah tidak ikut berubah.
      </div>

      <div class="actions mt-3">
        <button type="submit" class="btn btn-success">Simpan</button>
        <button type="button" class="btn btn-default" id="jenisCancel">Batal</button>
      </div>
    </form>
  </div>
  <div class="modal__backdrop" id="jenisBackdrop"></div>
</div>

<!-- Modal Verifikasi Nasabah
     Dibuka dari tombol "Verifikasi" di tabel nasabah, dan juga otomatis
     ketika pengepul mencoba mencatat setoran milik nasabah yang belum
     terverifikasi. Di sinilah petugas mencocokkan orang yang datang dengan
     akun yang terdaftar, sekaligus melengkapi alamatnya. -->
<div class="modal" id="verifModal" aria-hidden="true" role="dialog" aria-label="Verifikasi Nasabah">
  <div class="modal__content">
    <h2 style="margin:0 0 8px">Verifikasi Nasabah <span id="verifId" class="muted"></span></h2>
    <form id="verifForm" autocomplete="off">
      <input type="hidden" id="verif_id">

      <div class="muted" style="margin-bottom:12px; line-height:1.6">
        Nama: <strong id="verifNama">-</strong><br>
        No HP: <strong id="verifHp">-</strong>
      </div>

      <div class="pw-hint" style="margin-bottom:12px">
        Pastikan orang yang datang memang pemilik akun ini. Bila ternyata warga
        yang sama sudah punya akun lain dengan ejaan nama berbeda,
        <strong>jangan diverifikasi</strong> — pakai akun lamanya agar saldonya
        tidak terpecah menjadi dua.
      </div>

      <label>Alamat / Padukuhan
        <input type="text" id="verif_alamat" maxlength="100" placeholder="contoh: Dalen RT 25" required>
      </label>

      <div class="actions" style="margin-top:12px">
        <button type="submit" class="btn" id="verifSave">Verifikasi &amp; Simpan</button>
        <button type="button" class="btn ghost" id="verifCancel">Batal</button>
      </div>
    </form>
  </div>
  <div class="modal__backdrop" id="verifBackdrop"></div>
</div>


<!-- Urutan JS AdminLTE: jQuery -> Bootstrap -> AdminLTE -> skrip aplikasi -->
<script src="assets/jquery/jquery.min.js"></script>
<script src="assets/bootstrap/bootstrap.bundle.min.js"></script>
<script src="assets/adminlte/js/adminlte.min.js"></script>

<script>
/* Perpindahan panel sidebar — satu panel tampil dalam satu waktu,
   sama seperti dashboard Super Admin.

   Skrip ini sengaja diletakkan di halaman, BUKAN di admin.js, supaya
   admin.js dan admin.ui.js tidak perlu diubah sama sekali: seluruh
   logika data dan perhitungan tetap persis seperti sebelumnya. */
(function () {
  var PANELS = ['ikhtisar', 'setoran', 'histori', 'sampah', 'users', 'penarikan'];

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

    /* Di layar HP, AdminLTE menampilkan sidebar sebagai lapisan yang menutupi
       konten (body.sidebar-open). Tanpa baris ini, menekan menu akan mengganti
       panel di BALIK sidebar yang masih terbuka — pengguna mengira tidak
       terjadi apa-apa dan menekannya berulang kali. */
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

  /* Lencana "penarikan menunggu" di sidebar mengikuti angka yang sudah
     diisi admin.js pada kartu ikhtisar, jadi tidak ada permintaan
     tambahan ke server. */
  var sumber = document.getElementById('stWdPending');
  var lencana = document.getElementById('navBadgeWd');
  if (sumber && lencana && window.MutationObserver) {
    new MutationObserver(function () {
      lencana.textContent = sumber.textContent;
    }).observe(sumber, { childList: true, characterData: true, subtree: true });
  }
})();
</script>

<script src="<?= $js1 ?>"></script>
<script src="<?= $js2 ?>"></script>
<script src="tema.js?v=1"></script>
</body>
</html>
