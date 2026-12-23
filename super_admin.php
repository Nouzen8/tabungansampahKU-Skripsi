<?php
/* ===== Session cookie: path "/" agar session berlaku di seluruh situs ===== */
if (PHP_VERSION_ID >= 70300) {
  session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => false, // set true jika sudah HTTPS
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
} else {
  session_set_cookie_params(0, '/');
}
session_start();

require 'koneksi.php';

/* ===== Helper umum ===== */
function is_api() { return isset($_GET['action']); }
function j($data, $code=200){
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
}
function deny($msg='Hanya super admin yang boleh mengakses halaman ini.', $code=403){
  if (is_api()) return j(['error'=>$msg], $code);
  http_response_code($code);
  ?>
  <!DOCTYPE html>
  <html lang="id">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Akses ditolak</title>
    <style>
      body{font-family:Inter,system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;display:grid;place-items:center;min-height:100svh;background:#f6fbf6;color:#142218;margin:0}
      .box{background:#fff;border:1px solid #e4efe6;border-radius:12px;padding:20px;max-width:520px;box-shadow:0 14px 38px rgba(16,24,20,.14);text-align:center}
      .box h1{margin:.2rem 0 0;font-size:1.2rem}
      a.btn{display:inline-block;margin-top:12px;padding:10px 12px;border-radius:10px;text-decoration:none;color:#fff;background:linear-gradient(135deg,#2e7d32,#1b5e20)}
    </style>
  </head>
  <body>
    <div class="box">
      <h1>🚫 Akses ditolak</h1>
      <p><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></p>
      <a class="btn" href="login.php?next=super_admin.php">Masuk sebagai Super Admin</a>
    </div>
  </body>
  </html>
  <?php
  exit;
}

/* ===== Guard: hanya super_admin ===== */
if (!isset($_SESSION['id_user']) || (($_SESSION['role'] ?? '') !== 'super_admin')) {
  deny();
}

/* ===== Router API ===== */
$action = $_GET['action'] ?? '';

/* ----- Statistik & distribusi role ----- */
if ($action === 'countAdmins') {
  $row = $conn->query("SELECT COUNT(*) c FROM account WHERE role='admin'")->fetch_assoc();
  j(['count'=>(int)($row['c'] ?? 0)]);
}
if ($action === 'countActivePoints') {
  $row = $conn->query("SELECT COUNT(*) c FROM location_points WHERE active=1")->fetch_assoc();
  j(['count'=>(int)($row['c'] ?? 0)]);
}
if ($action === 'roleCounts') {
  $out=['admin'=>0,'user'=>0,'super_admin'=>0];
  if ($res=$conn->query("SELECT role, COUNT(*) c FROM account GROUP BY role")) {
    while($r=$res->fetch_assoc()) $out[$r['role']] = (int)$r['c'];
  }
  j($out);
}

/* ----- Penarikan Saldo (pemantauan, read-only — proses ada di admin.php) ----- */
if ($action === 'withdrawalStats') {
  $out = ['pending'=>0, 'disetujui'=>0, 'ditolak'=>0, 'total_disetujui'=>0];
  if ($res = $conn->query("SELECT status, COUNT(*) c, COALESCE(SUM(jumlah),0) s FROM penarikan GROUP BY status")) {
    while ($r = $res->fetch_assoc()) {
      $out[$r['status']] = (int)$r['c'];
      if ($r['status'] === 'disetujui') $out['total_disetujui'] = (int)$r['s'];
    }
  }
  j($out);
}
if ($action === 'listAllWithdrawals') {
  $status = trim($_GET['status'] ?? '');
  $validStatus = in_array($status, ['pending','disetujui','ditolak'], true);

  $sql = "SELECT p.id_tarik, a.nama, a.no_hp, p.jumlah, p.status, p.catatan,
                 p.tanggal_pengajuan, p.tanggal_proses, ap.nama AS diproses_oleh
          FROM penarikan p
          JOIN account a ON a.id_user = p.id_user
          LEFT JOIN account ap ON ap.id_user = p.id_admin";
  if ($validStatus) $sql .= " WHERE p.status = ?";
  $sql .= " ORDER BY (p.status='pending') DESC, p.tanggal_pengajuan DESC LIMIT 200";

  if ($validStatus) {
    $st = $conn->prepare($sql);
    $st->bind_param("s", $status);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
  } else {
    $rows = $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
  }
  j($rows);
}

/* ----- Util list akun by role, dengan status aktif_90d (ada transaksi < 90 hari) ----- */
function list_accounts($conn, $role) {
  $q   = trim($_GET['q'] ?? '');
  $pg  = max(1, (int)($_GET['page'] ?? 1));
  $pp  = min(100, max(5, (int)($_GET['per_page'] ?? 10)));
  $off = ($pg-1)*$pp;
  $only_inactive = (int)($_GET['only_inactive'] ?? 0);

  $where = "a.role=?";
  $types = "s";
  $args  = [$role];

  if ($q !== '') {
    $where .= " AND (a.nama LIKE ? OR a.no_hp LIKE ? OR a.alamat LIKE ?)";
    $like = "%{$q}%";
    $types .= "sss";
    array_push($args, $like, $like, $like);
  }

  /* Arti "aktif" berbeda menurut peran, dan dulu ini salah:
     kedua peran sama-sama diukur lewat transaction.id_user, padahal
     id_user adalah NASABAH. Akibatnya kolom "Aktif ≤90h" pada tabel Admin
     selalu berbunyi "Tidak" — admin tidak pernah muncul sebagai id_user.

     Setelah migrasi menambahkan transaction.id_admin, ukurannya jadi benar:
       - user  : aktif bila PUNYA setoran        -> t.id_user
       - admin : aktif bila MENCATAT setoran     -> t.id_admin
     Nilainya berasal dari $role yang dikunci di pemanggil ('admin'/'user'),
     bukan dari input pengguna, jadi aman disisipkan ke SQL. */
  $kolom_aktivitas = ($role === 'admin') ? 't.id_admin' : 't.id_user';

  $sql = "
    SELECT SQL_CALC_FOUND_ROWS
      a.id_user, a.nama, a.no_hp, a.alamat, a.role, a.status_verifikasi,
      MAX(t.tanggal) AS last_tx,
      CASE
        WHEN MAX(t.tanggal) IS NOT NULL
             AND MAX(t.tanggal) >= DATE_SUB(NOW(), INTERVAL 90 DAY) THEN 1
        ELSE 0
      END AS active_90d
    FROM account a
    LEFT JOIN `transaction` t ON {$kolom_aktivitas} = a.id_user
    WHERE $where
    GROUP BY a.id_user
  ";

  if ($only_inactive) $sql .= " HAVING active_90d = 0";
  $sql .= " ORDER BY a.id_user DESC LIMIT ?,?";

  $types .= "ii";
  array_push($args, $off, $pp);

  $stmt = $conn->prepare($sql);
  $stmt->bind_param($types, ...$args);
  $stmt->execute();
  $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

  $tot = 0;
  if ($fr=$conn->query("SELECT FOUND_ROWS() t")) {
    $tmp = $fr->fetch_assoc(); $tot = (int)($tmp['t'] ?? 0);
  }
  j(['rows'=>$rows, 'total'=>$tot, 'page'=>$pg, 'per_page'=>$pp]);
}

/* ----- List Admins / Users ----- */
if ($action === 'listAdmins') list_accounts($conn, 'admin');
if ($action === 'listUsers')  list_accounts($conn, 'user');

/* ----- Tambah / reset admin (sama seperti sebelumnya) ----- */
if ($action === 'createAdmin' && $_SERVER['REQUEST_METHOD']==='POST') {
  $nama   = trim($_POST['nama'] ?? '');
  $no_hp  = trim($_POST['no_hp'] ?? '');
  $alamat = trim($_POST['alamat'] ?? '');
  if ($nama===''||$no_hp==='') j(['success'=>false,'error'=>'Nama & No HP wajib diisi']);

  $cek=$conn->prepare("SELECT id_user FROM account WHERE no_hp=? LIMIT 1");
  $cek->bind_param("s",$no_hp); $cek->execute();
  if ($cek->get_result()->num_rows>0) j(['success'=>false,'error'=>'No HP sudah terdaftar']);

  // Kolom `nama` pada tabel account bersifat UNIQUE, dan itu memang disengaja:
  // admin.php mencari nasabah berdasarkan NAMA saat mencatat setoran
  // ("SELECT id_user ... WHERE nama=?"). Kalau nama boleh kembar, setoran
  // bisa masuk ke rekening orang yang salah. Jadi duplikat ditolak di sini
  // dengan pesan yang jelas, bukan dibiarkan jadi error database mentah.
  $cekNama=$conn->prepare("SELECT id_user FROM account WHERE nama=? LIMIT 1");
  $cekNama->bind_param("s",$nama); $cekNama->execute();
  if ($cekNama->get_result()->num_rows>0) j(['success'=>false,'error'=>'Nama sudah dipakai akun lain. Gunakan nama yang berbeda.']);

  $password = password_hash("Karangsewu777", PASSWORD_DEFAULT);

  /* Kolom status_verifikasi berdefault 'belum' (gagal ke sisi aman). Akun
     petugas dibuat langsung terverifikasi karena diangkat oleh kelurahan —
     status itu hanya mengatur hak menyetor milik nasabah, tetapi dibiarkan
     'belum' pada akun admin akan membingungkan saat data dibaca. */
  $sa = (int)($_SESSION['id_user'] ?? 0);
  if ($sa <= 0) $sa = null;
  $ins=$conn->prepare(
    "INSERT INTO account (nama,no_hp,alamat,password,role,status_verifikasi,id_verifikator,tanggal_verifikasi)
     VALUES (?,?,?,?,'admin','terverifikasi',?,NOW())"
  );
  $ins->bind_param("ssssi",$nama,$no_hp,$alamat,$password,$sa);
  j(['success'=>$ins->execute(), 'error'=>$ins->error]);
}

/* ----- Ubah data admin -----
   Melengkapi kewenangan Super Admin: mengakses, mengubah, menambah, dan
   menghapus data admin. Password TIDAK disentuh di sini — untuk itu sudah
   ada resetAdminPassword, supaya ubah data tidak berisiko mengunci akun. */
if ($action === 'updateAdmin' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id     = (int)($_POST['id_user'] ?? 0);
  $nama   = trim($_POST['nama'] ?? '');
  $no_hp  = trim($_POST['no_hp'] ?? '');
  $alamat = trim($_POST['alamat'] ?? '');

  if ($id<=0) j(['success'=>false,'error'=>'ID tidak valid']);
  if ($nama===''||$no_hp==='') j(['success'=>false,'error'=>'Nama & No HP wajib diisi']);

  // Hanya akun ber-role admin yang boleh diubah lewat endpoint ini.
  // Akun super admin (termasuk diri sendiri) otomatis tertolak di sini.
  $r = $conn->query("SELECT role FROM account WHERE id_user={$id}")->fetch_assoc();
  if (!$r) j(['success'=>false,'error'=>'Admin tidak ditemukan']);
  if (($r['role'] ?? '')!=='admin') j(['success'=>false,'error'=>'Hanya akun admin yang bisa diubah di sini.']);

  // Cek bentrok dengan akun LAIN (baris dirinya sendiri dikecualikan).
  $cek=$conn->prepare("SELECT id_user FROM account WHERE no_hp=? AND id_user<>? LIMIT 1");
  $cek->bind_param("si",$no_hp,$id); $cek->execute();
  if ($cek->get_result()->num_rows>0) j(['success'=>false,'error'=>'No HP sudah dipakai akun lain']);

  $cekNama=$conn->prepare("SELECT id_user FROM account WHERE nama=? AND id_user<>? LIMIT 1");
  $cekNama->bind_param("si",$nama,$id); $cekNama->execute();
  if ($cekNama->get_result()->num_rows>0) j(['success'=>false,'error'=>'Nama sudah dipakai akun lain']);

  $upd=$conn->prepare("UPDATE account SET nama=?, no_hp=?, alamat=? WHERE id_user=?");
  $upd->bind_param("sssi",$nama,$no_hp,$alamat,$id);
  j(['success'=>$upd->execute(), 'error'=>$upd->error]);
}
if ($action === 'resetAdminPassword' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id_user'] ?? 0);
  if ($id<=0) j(['success'=>false,'error'=>'ID tidak valid']);
  if ($id == (int)($_SESSION['id_user'])) j(['success'=>false,'error'=>'Tidak bisa reset password diri sendiri.']);
  $r=$conn->query("SELECT role FROM account WHERE id_user={$id}")->fetch_assoc();
  if (($r['role'] ?? '')!=='admin') j(['success'=>false,'error'=>'Hanya untuk admin']);
  $pwd=password_hash("Karangsewu777", PASSWORD_DEFAULT);
  $u=$conn->prepare("UPDATE account SET password=? WHERE id_user=?");
  $u->bind_param("si",$pwd,$id);
  j(['success'=>$u->execute(), 'error'=>$u->error]);
}

/* ----- Hapus Admin (hanya jika non-aktif 90 hari & bukan diri sendiri) ----- */
if ($action === 'deleteAdmin' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id_user'] ?? 0);
  if ($id<=0) j(['success'=>false,'error'=>'ID tidak valid']);
  if ($id == (int)($_SESSION['id_user'])) j(['success'=>false,'error'=>'Tidak bisa menghapus diri sendiri.']);


  $r=$conn->query("SELECT role FROM account WHERE id_user={$id}")->fetch_assoc();
  if (($r['role'] ?? '')!=='admin') j(['success'=>false,'error'=>'Target bukan admin']);

  // Aktivitas ADMIN = setoran yang ia CATAT (id_admin), bukan setoran
  // atas namanya (id_user). Sebelum migrasi query ini memakai id_user
  // sehingga hasilnya selalu kosong — aturan "tidak boleh hapus admin
  // aktif" tidak pernah benar-benar menghalangi apa pun.
  $row = $conn->query("SELECT MAX(tanggal) m FROM `transaction` WHERE id_admin={$id}")->fetch_assoc();
  $last = $row['m'] ?? null;
  if ($last && (strtotime($last) >= strtotime('-90 days'))) {
    j(['success'=>false,'error'=>'Tidak bisa hapus: admin ini masih mencatat transaksi dalam 90 hari terakhir.']);
  }

  $conn->begin_transaction();
  try {
    $conn->query("DELETE FROM saldo WHERE id_user={$id}");
    $del=$conn->prepare("DELETE FROM account WHERE id_user=?");
    $del->bind_param("i",$id);
    $ok=$del->execute();
    $conn->commit();
    j(['success'=>$ok, 'error'=>$del->error]);
  } catch(Throwable $e){
    $conn->rollback();
    j(['success'=>false,'error'=>$e->getMessage()],500);
  }
}

/* ----- Hapus User (hanya jika non-aktif 90 hari) ----- */
if ($action === 'deleteUser' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id_user'] ?? 0);
  if ($id<=0) j(['success'=>false,'error'=>'ID tidak valid']);
  $r=$conn->query("SELECT role FROM account WHERE id_user={$id}")->fetch_assoc();
  if (($r['role'] ?? '')!=='user') j(['success'=>false,'error'=>'Target bukan user']);

  $row = $conn->query("SELECT MAX(tanggal) m FROM `transaction` WHERE id_user={$id}")->fetch_assoc();
  $last = $row['m'] ?? null;
  if ($last && (strtotime($last) >= strtotime('-90 days'))) {
    j(['success'=>false,'error'=>'Tidak bisa hapus: akun masih aktif (≤90 hari).']);
  }

  $conn->begin_transaction();
  try {
    $conn->query("DELETE FROM saldo WHERE id_user={$id}");
    $del=$conn->prepare("DELETE FROM account WHERE id_user=?");
    $del->bind_param("i",$id);
    $ok=$del->execute();
    $conn->commit();
    j(['success'=>$ok, 'error'=>$del->error]);
  } catch(Throwable $e){
    $conn->rollback();
    j(['success'=>false,'error'=>$e->getMessage()],500);
  }
}

/* ----- Map Points (tetap) ----- */
if ($action === 'getPoints') {
  $only=(int)($_GET['only_active'] ?? 0);
  $type=trim($_GET['type'] ?? '');
  $q   =trim($_GET['q'] ?? '');
  $sql="SELECT * FROM location_points WHERE 1=1";
  $P=[]; $T='';
  if ($only){ $sql.=" AND active=1"; }
  if ($type!=='' && in_array($type,['Pengepul','TPS','Bank Sampah','Lainnya'])){ $sql.=" AND type=?"; $P[]=$type; $T.='s'; }
  if ($q!==''){ $like="%{$q}%"; $sql.=" AND (name LIKE ? OR phone LIKE ? OR address LIKE ?)"; array_push($P,$like,$like,$like); $T.='sss'; }
  $sql.=" ORDER BY id DESC";
  if ($P){ $st=$conn->prepare($sql); $st->bind_param($T,...$P); $st->execute(); $rows=$st->get_result()->fetch_all(MYSQLI_ASSOC); }
  else { $rows=$conn->query($sql)->fetch_all(MYSQLI_ASSOC); }
  j($rows);
}
if ($action === 'createPoint' && $_SERVER['REQUEST_METHOD']==='POST') {
  $name=trim($_POST['name']??''); $type=trim($_POST['type']??'Pengepul');
  $phone=trim($_POST['phone']??''); $addr=trim($_POST['address']??'');
  $lat=(float)($_POST['lat']??0); $lng=(float)($_POST['lng']??0);
  $active=(int)($_POST['active']??1);
  if ($name===''||!$lat||!$lng) j(['error'=>'Nama, lat, lng wajib diisi.']);
  $st=$conn->prepare("INSERT INTO location_points (name,type,phone,address,lat,lng,active) VALUES (?,?,?,?,?,?,?)");
  $st->bind_param("ssssddi",$name,$type,$phone,$addr,$lat,$lng,$active);
  j(['success'=>$st->execute(), 'error'=>$st->error]);
}
if ($action === 'updatePoint' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id']??0);
  $name=trim($_POST['name']??''); $type=trim($_POST['type']??'Pengepul');
  $phone=trim($_POST['phone']??''); $addr=trim($_POST['address']??'');
  $lat=(float)($_POST['lat']??0); $lng=(float)($_POST['lng']??0);
  $active=(int)($_POST['active']??1);
  if ($id<=0||$name===''||!$lat||!$lng) j(['error'=>'Data tidak valid.']);
  $st=$conn->prepare("UPDATE location_points SET name=?,type=?,phone=?,address=?,lat=?,lng=?,active=? WHERE id=?");
  $st->bind_param("ssssddii",$name,$type,$phone,$addr,$lat,$lng,$active,$id);
  j(['success'=>$st->execute(), 'error'=>$st->error]);
}
if ($action === 'deletePoint' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id']??0);
  if ($id<=0) j(['error'=>'ID tidak valid']);
  $st=$conn->prepare("DELETE FROM location_points WHERE id=?");
  $st->bind_param("i",$id);
  j(['success'=>$st->execute(), 'error'=>$st->error]);
}

/* ----- Jenis Sampah (tetap) ----- */
if ($action === 'readKategori') {
  // jumlah_jenis dipakai panel Kategori untuk memberi tahu bahwa sebuah
  // kategori masih terpakai (dan karena itu tidak boleh dihapus).
  $res = $conn->query("
    SELECT k.id_kategori, k.kategori, COUNT(j.id_jenis) AS jumlah_jenis
    FROM kategori k
    LEFT JOIN jenis_sampah j ON j.id_kategori = k.id_kategori
    GROUP BY k.id_kategori
    ORDER BY k.kategori ASC
  ");
  j($res ? $res->fetch_all(MYSQLI_ASSOC) : []);
}
if ($action === 'readSampah') {
  $rows = [];
  $rs = $conn->query("
    SELECT js.id_jenis, js.jenis, js.id_kategori, k.kategori, js.harga
    FROM jenis_sampah js
    LEFT JOIN kategori k ON js.id_kategori = k.id_kategori
    ORDER BY js.id_jenis ASC
  ");
  while($r=$rs->fetch_assoc()) $rows[]=$r;
  j($rows);
}
if ($action === 'createSampah' && $_SERVER['REQUEST_METHOD']==='POST') {
  $jenis=trim($_POST['jenis']??''); $harga=(int)($_POST['harga']??0); $id_kategori=(int)($_POST['id_kategori']??0);
  if ($jenis===''||$harga<=0||$id_kategori<=0) j(['success'=>false,'error'=>'Jenis, harga, kategori wajib diisi']);
  $st=$conn->prepare("INSERT INTO jenis_sampah (jenis,harga,id_kategori) VALUES (?,?,?)");
  $st->bind_param("sii",$jenis,$harga,$id_kategori);
  $ok=$st->execute();
  // Sama dengan admin.php: jenis baru tercatat sebagai perubahan dari harga 0.
  if ($ok) catat_riwayat_harga($conn, $conn->insert_id, 0, $harga, $_SESSION['id_user'] ?? null);
  j(['success'=>$ok, 'error'=>$st->error]);
}
if ($action === 'updateSampah' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id_jenis']??0); $jenis=trim($_POST['jenis']??''); $harga=(int)($_POST['harga']??0); $id_kategori=(int)($_POST['id_kategori']??0);
  if ($id<=0||$jenis===''||$harga<=0||$id_kategori<=0) j(['success'=>false,'error'=>'Data tidak valid']);

  // Ambil harga lama dulu, untuk dicatat ke riwayat_harga bila berubah.
  $hOld=$conn->prepare("SELECT harga FROM jenis_sampah WHERE id_jenis=? LIMIT 1");
  $hOld->bind_param("i",$id); $hOld->execute();
  $rOld=$hOld->get_result()->fetch_assoc();
  if (!$rOld) j(['success'=>false,'error'=>'Jenis sampah tidak ditemukan']);
  $harga_lama=(int)$rOld['harga'];

  $st=$conn->prepare("UPDATE jenis_sampah SET jenis=?, harga=?, id_kategori=? WHERE id_jenis=?");
  $st->bind_param("siii",$jenis,$harga,$id_kategori,$id);
  $ok=$st->execute();
  if ($ok) catat_riwayat_harga($conn, $id, $harga_lama, $harga, $_SESSION['id_user'] ?? null);
  j(['success'=>$ok, 'error'=>$st->error]);
}
if ($action === 'deleteSampah' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id_jenis']??0); if ($id<=0) j(['success'=>false,'error'=>'ID tidak valid']);

  /* PENTING — kenapa pengecekan ini wajib ada:
     Foreign key `jenis` pada tabel transaction memakai ON DELETE CASCADE.
     Artinya, menghapus satu jenis sampah akan IKUT MENGHAPUS seluruh
     transaksi yang memakai jenis itu, diam-diam, tanpa peringatan —
     sementara saldo nasabah TIDAK ikut dikoreksi. Riwayat setoran warga
     hilang dan saldo jadi tidak bisa dipertanggungjawabkan.
     admin.php sudah punya penjagaan ini (case 'deleteJenis'); di sini
     sebelumnya belum ada. */
  $cek=$conn->prepare("SELECT COUNT(*) c FROM `transaction` WHERE id_jenis=?");
  $cek->bind_param("i",$id); $cek->execute();
  $pakai=(int)$cek->get_result()->fetch_assoc()['c'];
  if ($pakai>0) j(['success'=>false,'error'=>"Tidak bisa dihapus: jenis ini dipakai pada {$pakai} transaksi. Riwayat setoran warga akan ikut terhapus."]);

  $st=$conn->prepare("DELETE FROM jenis_sampah WHERE id_jenis=?");
  $st->bind_param("i",$id);
  j(['success'=>$st->execute(), 'error'=>$st->error]);
}

/* ----- CRUD Kategori Sampah ----- */
if ($action === 'createKategori' && $_SERVER['REQUEST_METHOD']==='POST') {
  $nm=trim($_POST['kategori']??'');
  if ($nm==='') j(['success'=>false,'error'=>'Nama kategori wajib diisi']);
  if (mb_strlen($nm)>50) j(['success'=>false,'error'=>'Nama kategori maksimal 50 karakter']);
  $cek=$conn->prepare("SELECT id_kategori FROM kategori WHERE kategori=? LIMIT 1");
  $cek->bind_param("s",$nm); $cek->execute();
  if ($cek->get_result()->num_rows>0) j(['success'=>false,'error'=>'Kategori sudah ada']);
  $st=$conn->prepare("INSERT INTO kategori (kategori) VALUES (?)");
  $st->bind_param("s",$nm);
  j(['success'=>$st->execute(), 'error'=>$st->error]);
}
if ($action === 'updateKategori' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id_kategori']??0); $nm=trim($_POST['kategori']??'');
  if ($id<=0||$nm==='') j(['success'=>false,'error'=>'Data tidak valid']);
  if (mb_strlen($nm)>50) j(['success'=>false,'error'=>'Nama kategori maksimal 50 karakter']);
  $cek=$conn->prepare("SELECT id_kategori FROM kategori WHERE kategori=? AND id_kategori<>? LIMIT 1");
  $cek->bind_param("si",$nm,$id); $cek->execute();
  if ($cek->get_result()->num_rows>0) j(['success'=>false,'error'=>'Nama kategori sudah dipakai']);
  $st=$conn->prepare("UPDATE kategori SET kategori=? WHERE id_kategori=?");
  $st->bind_param("si",$nm,$id);
  j(['success'=>$st->execute(), 'error'=>$st->error]);
}
if ($action === 'deleteKategori' && $_SERVER['REQUEST_METHOD']==='POST') {
  $id=(int)($_POST['id_kategori']??0);
  if ($id<=0) j(['success'=>false,'error'=>'ID tidak valid']);

  /* Bahayanya berlapis: kategori -> jenis_sampah -> transaction, dan KEDUA
     foreign key-nya ON DELETE CASCADE. Menghapus satu kategori bisa
     menghapus banyak jenis sampah sekaligus seluruh transaksinya. */
  $cek=$conn->prepare("SELECT COUNT(*) c FROM jenis_sampah WHERE id_kategori=?");
  $cek->bind_param("i",$id); $cek->execute();
  $pakai=(int)$cek->get_result()->fetch_assoc()['c'];
  if ($pakai>0) j(['success'=>false,'error'=>"Tidak bisa dihapus: masih ada {$pakai} jenis sampah pada kategori ini. Pindahkan atau hapus jenisnya dulu."]);

  $st=$conn->prepare("DELETE FROM kategori WHERE id_kategori=?");
  $st->bind_param("i",$id);
  j(['success'=>$st->execute(), 'error'=>$st->error]);
}

/* =====================================================================
   MONITORING TRANSAKSI & LAPORAN
   =====================================================================
   Super Admin memantau SELURUH transaksi lintas pengepul.

   Semua nilai rupiah di bawah memakai t.harga_satuan — harga yang
   terkunci saat setoran dicatat — bukan harga jenis sampah saat ini.
   Itu sebabnya angka laporan tidak berubah lagi ketika daftar harga
   diperbarui.
   ===================================================================== */

/**
 * Menyusun potongan WHERE untuk filter transaksi.
 * Dipakai bersama oleh monitoring dan semua laporan, supaya angka yang
 * tampil di layar dan angka di berkas CSV selalu berasal dari filter
 * yang persis sama.
 */
function filter_transaksi(&$where, &$types, &$args){
  $dari    = trim($_GET['dari'] ?? '');
  $sampai  = trim($_GET['sampai'] ?? '');
  $idAdmin = (int)($_GET['id_admin'] ?? 0);
  $idJenis = (int)($_GET['id_jenis'] ?? 0);
  $q       = trim($_GET['q'] ?? '');

  if ($dari !== '')   { $where .= " AND t.tanggal >= ?"; $types .= 's'; $args[] = $dari.' 00:00:00'; }
  if ($sampai !== '') { $where .= " AND t.tanggal <= ?"; $types .= 's'; $args[] = $sampai.' 23:59:59'; }
  if ($idAdmin > 0)   { $where .= " AND t.id_admin = ?"; $types .= 'i'; $args[] = $idAdmin; }
  if ($idJenis > 0)   { $where .= " AND t.id_jenis = ?"; $types .= 'i'; $args[] = $idJenis; }
  if ($q !== '')      {
    $where .= " AND (a.nama LIKE ? OR a.no_hp LIKE ?)";
    $types .= 'ss'; $like = "%{$q}%"; $args[] = $like; $args[] = $like;
  }
}

/** Menjalankan query ber-filter, mengembalikan seluruh barisnya. */
function ambil_baris($conn, $sql, $types, $args){
  if ($types === '') {
    $res = $conn->query($sql);
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
  }
  $st = $conn->prepare($sql);
  if (!$st) return [];
  $st->bind_param($types, ...$args);
  $st->execute();
  return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

/** Mengirim data sebagai berkas CSV lalu menghentikan skrip. */
function kirim_csv($nama_file, $header, $rows){
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename='.$nama_file);
  $out = fopen('php://output','w');
  fputs($out, "\xEF\xBB\xBF"); // penanda UTF-8 agar Excel tidak merusak huruf
  fputcsv($out, $header);
  foreach ($rows as $r) fputcsv($out, array_values($r));
  fclose($out);
  exit;
}

/* --- Sumber data bersama: dipakai versi layar (JSON) & versi CSV --- */

const SQL_TRANSAKSI_DASAR = "
  FROM `transaction` t
  JOIN account a        ON a.id_user     = t.id_user
  LEFT JOIN account ad  ON ad.id_user    = t.id_admin
  LEFT JOIN jenis_sampah j ON j.id_jenis = t.id_jenis
  LEFT JOIN kategori k  ON k.id_kategori = j.id_kategori
  WHERE ";

function q_transaksi($conn, $off = null, $pp = null){
  $where='1=1'; $types=''; $args=[];
  filter_transaksi($where,$types,$args);
  $sql = "SELECT t.id_trans, t.tanggal,
                 a.nama AS nasabah, a.no_hp,
                 COALESCE(ad.nama,'(tidak tercatat)') AS pengepul,
                 COALESCE(j.jenis,'-')    AS jenis,
                 COALESCE(k.kategori,'-') AS kategori,
                 t.jumlah_setoran, t.harga_satuan,
                 ROUND(t.jumlah_setoran * t.harga_satuan) AS nominal
          ".SQL_TRANSAKSI_DASAR." $where
          ORDER BY t.tanggal DESC, t.id_trans DESC";
  if ($off !== null){ $sql .= " LIMIT ?,?"; $types .= 'ii'; $args[]=$off; $args[]=$pp; }
  return ambil_baris($conn,$sql,$types,$args);
}

/** Ringkasan mengikuti filter yang sama: jumlah transaksi, kg, rupiah. */
function q_transaksi_ringkas($conn){
  $where='1=1'; $types=''; $args=[];
  filter_transaksi($where,$types,$args);
  $sql = "SELECT COUNT(*) AS n,
                 COALESCE(SUM(t.jumlah_setoran),0) AS kg,
                 COALESCE(SUM(ROUND(t.jumlah_setoran*t.harga_satuan)),0) AS rp,
                 COUNT(DISTINCT t.id_user) AS nasabah
          ".SQL_TRANSAKSI_DASAR." $where";
  $rows = ambil_baris($conn,$sql,$types,$args);
  return $rows[0] ?? ['n'=>0,'kg'=>0,'rp'=>0,'nasabah'=>0];
}

function q_laporan_bulanan($conn){
  $where='1=1'; $types=''; $args=[];
  filter_transaksi($where,$types,$args);
  $sql = "SELECT DATE_FORMAT(t.tanggal,'%Y-%m') AS bulan,
                 COUNT(*) AS n_transaksi,
                 COALESCE(SUM(t.jumlah_setoran),0) AS total_kg,
                 COALESCE(SUM(ROUND(t.jumlah_setoran*t.harga_satuan)),0) AS total_rp,
                 COUNT(DISTINCT t.id_user) AS n_nasabah
          ".SQL_TRANSAKSI_DASAR." $where
          GROUP BY bulan ORDER BY bulan DESC";
  return ambil_baris($conn,$sql,$types,$args);
}

function q_laporan_jenis($conn){
  $where='1=1'; $types=''; $args=[];
  filter_transaksi($where,$types,$args);
  $sql = "SELECT COALESCE(j.jenis,'-') AS jenis,
                 COALESCE(k.kategori,'-') AS kategori,
                 COUNT(*) AS n_transaksi,
                 COALESCE(SUM(t.jumlah_setoran),0) AS total_kg,
                 COALESCE(SUM(ROUND(t.jumlah_setoran*t.harga_satuan)),0) AS total_rp
          ".SQL_TRANSAKSI_DASAR." $where
          GROUP BY j.id_jenis ORDER BY total_kg DESC";
  return ambil_baris($conn,$sql,$types,$args);
}

function q_laporan_pengepul($conn){
  $where='1=1'; $types=''; $args=[];
  filter_transaksi($where,$types,$args);
  $sql = "SELECT COALESCE(ad.nama,'(tidak tercatat)') AS pengepul,
                 COALESCE(ad.no_hp,'-') AS no_hp,
                 COUNT(*) AS n_transaksi,
                 COUNT(DISTINCT t.id_user) AS n_nasabah,
                 COALESCE(SUM(t.jumlah_setoran),0) AS total_kg,
                 COALESCE(SUM(ROUND(t.jumlah_setoran*t.harga_satuan)),0) AS total_rp,
                 MAX(t.tanggal) AS transaksi_terakhir
          ".SQL_TRANSAKSI_DASAR." $where
          GROUP BY t.id_admin ORDER BY total_kg DESC";
  return ambil_baris($conn,$sql,$types,$args);
}

/* Laporan tabungan adalah POTRET saat ini (saldo berjalan), jadi tidak
   mengikuti filter tanggal — saldo tidak punya rentang waktu. */
function q_laporan_tabungan($conn){
  $sql = "SELECT a.id_user, a.nama, a.no_hp,
                 COALESCE(s.saldo,0) AS saldo,
                 COUNT(t.id_trans) AS n_transaksi,
                 COALESCE(SUM(t.jumlah_setoran),0) AS total_kg,
                 COALESCE(SUM(ROUND(t.jumlah_setoran*t.harga_satuan)),0) AS total_setoran,
                 COALESCE((SELECT SUM(p.jumlah) FROM penarikan p
                           WHERE p.id_user=a.id_user AND p.status='disetujui'),0) AS total_ditarik
          FROM account a
          LEFT JOIN saldo s ON s.id_user = a.id_user
          LEFT JOIN `transaction` t ON t.id_user = a.id_user
          WHERE a.role='user'
          GROUP BY a.id_user
          ORDER BY saldo DESC";
  return ambil_baris($conn,$sql,'',[]);
}

function q_riwayat_harga($conn){
  $sql = "SELECT rh.id_riwayat, COALESCE(j.jenis,'(jenis dihapus)') AS jenis,
                 rh.harga_lama, rh.harga_baru,
                 (rh.harga_baru - rh.harga_lama) AS selisih,
                 COALESCE(ad.nama,'-') AS diubah_oleh, rh.tanggal,
                 CASE WHEN rh.harga_lama = 0 THEN 'Jenis baru' ELSE 'Perubahan harga' END AS keterangan
          FROM riwayat_harga rh
          LEFT JOIN jenis_sampah j ON j.id_jenis = rh.id_jenis
          LEFT JOIN account ad ON ad.id_user = rh.id_admin
          ORDER BY rh.tanggal DESC, rh.id_riwayat DESC
          LIMIT 300";
  return ambil_baris($conn,$sql,'',[]);
}

/* --- Endpoint: daftar pengepul untuk isian filter --- */
if ($action === 'adminOptions') {
  $rs = $conn->query("SELECT id_user, nama FROM account WHERE role='admin' ORDER BY nama ASC");
  j($rs ? $rs->fetch_all(MYSQLI_ASSOC) : []);
}

/* --- Endpoint: monitoring transaksi (berhalaman) --- */
if ($action === 'listTransactions') {
  $pg  = max(1, (int)($_GET['page'] ?? 1));
  $pp  = min(200, max(5, (int)($_GET['per_page'] ?? 20)));
  $ringkas = q_transaksi_ringkas($conn);
  $rows = q_transaksi($conn, ($pg-1)*$pp, $pp);
  j([
    'rows'     => $rows,
    'total'    => (int)$ringkas['n'],
    'page'     => $pg,
    'per_page' => $pp,
    'ringkas'  => $ringkas,
  ]);
}

/* --- Endpoint: laporan (versi layar) --- */
if ($action === 'laporanBulanan')  j(q_laporan_bulanan($conn));
if ($action === 'laporanJenis')    j(q_laporan_jenis($conn));
if ($action === 'laporanPengepul') j(q_laporan_pengepul($conn));
if ($action === 'laporanTabungan') j(q_laporan_tabungan($conn));
if ($action === 'listRiwayatHarga')j(q_riwayat_harga($conn));

/* --- Endpoint: ringkasan angka besar untuk kartu Ikhtisar & Laporan --- */
if ($action === 'laporanRingkas') {
  $r = q_transaksi_ringkas($conn);
  $saldo   = $conn->query("SELECT COALESCE(SUM(saldo),0) s FROM saldo")->fetch_assoc();
  $ditarik = $conn->query("SELECT COALESCE(SUM(jumlah),0) s FROM penarikan WHERE status='disetujui'")->fetch_assoc();
  j([
    'n_transaksi'   => (int)$r['n'],
    'total_kg'      => round((float)$r['kg'], 2), // berat bisa desimal sejak migrasi 07
    'total_rp'      => (int)$r['rp'],
    'n_nasabah'     => (int)$r['nasabah'],
    'saldo_tersimpan'=> (int)($saldo['s'] ?? 0),
    'total_ditarik' => (int)($ditarik['s'] ?? 0),
  ]);
}

/* --- Endpoint: ekspor CSV laporan (memakai filter yang sedang aktif) --- */
if ($action === 'exportTransaksi') {
  kirim_csv('laporan_transaksi.csv',
    ['ID','Tanggal','Nasabah','No HP','Pengepul','Jenis','Kategori','Berat (kg)','Harga/kg','Nominal'],
    q_transaksi($conn));
}
if ($action === 'exportLaporanBulanan') {
  kirim_csv('laporan_bulanan.csv',
    ['Bulan','Jumlah Transaksi','Total Berat (kg)','Total Nilai (Rp)','Jumlah Nasabah'],
    q_laporan_bulanan($conn));
}
if ($action === 'exportLaporanJenis') {
  kirim_csv('laporan_jenis_sampah.csv',
    ['Jenis','Kategori','Jumlah Transaksi','Total Berat (kg)','Total Nilai (Rp)'],
    q_laporan_jenis($conn));
}
if ($action === 'exportLaporanPengepul') {
  kirim_csv('laporan_kinerja_pengepul.csv',
    ['Pengepul','No HP','Jumlah Transaksi','Nasabah Dilayani','Total Berat (kg)','Total Nilai (Rp)','Transaksi Terakhir'],
    q_laporan_pengepul($conn));
}
if ($action === 'exportLaporanTabungan') {
  kirim_csv('laporan_tabungan.csv',
    ['ID','Nama','No HP','Saldo (Rp)','Jumlah Transaksi','Total Berat (kg)','Total Setoran (Rp)','Total Ditarik (Rp)'],
    q_laporan_tabungan($conn));
}
if ($action === 'exportRiwayatHarga') {
  kirim_csv('riwayat_harga.csv',
    ['ID','Jenis','Harga Lama','Harga Baru','Selisih','Diubah Oleh','Tanggal','Keterangan'],
    q_riwayat_harga($conn));
}

/* ----- Ekspor CSV (opsional, sama) ----- */
if ($action === 'exportAdmins') {
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename=admins.csv');
  $out=fopen('php://output','w');
  fputcsv($out,['id_user','nama','no_hp','alamat','role','last_tx','active_90d']);
  $rs=$conn->query("
    SELECT a.id_user,a.nama,a.no_hp,a.alamat,a.role,MAX(t.tanggal) last_tx,
      CASE WHEN MAX(t.tanggal) IS NOT NULL AND MAX(t.tanggal)>=DATE_SUB(NOW(), INTERVAL 90 DAY) THEN 1 ELSE 0 END active_90d
    FROM account a LEFT JOIN `transaction` t ON t.id_admin=a.id_user
    WHERE a.role='admin' GROUP BY a.id_user ORDER BY a.id_user DESC
  ");
  while($r=$rs->fetch_assoc()) fputcsv($out,$r);
  fclose($out); exit;
}
if ($action === 'exportUsers') {
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename=users.csv');
  $out=fopen('php://output','w');
  fputcsv($out,['id_user','nama','no_hp','alamat','role','last_tx','active_90d']);
  $rs=$conn->query("
    SELECT a.id_user,a.nama,a.no_hp,a.alamat,a.role,MAX(t.tanggal) last_tx,
      CASE WHEN MAX(t.tanggal) IS NOT NULL AND MAX(t.tanggal)>=DATE_SUB(NOW(), INTERVAL 90 DAY) THEN 1 ELSE 0 END active_90d
    FROM account a LEFT JOIN `transaction` t ON t.id_user=a.id_user
    WHERE a.role='user' GROUP BY a.id_user ORDER BY a.id_user DESC
  ");
  while($r=$rs->fetch_assoc()) fputcsv($out,$r);
  fclose($out); exit;
}

if ($action === 'exportPoints') {
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename=titik_lokasi.csv');
  $out=fopen('php://output','w');
  fputcsv($out,['id','name','type','phone','address','lat','lng','active']);
  $rs=$conn->query("SELECT id,name,type,phone,address,lat,lng,active FROM location_points ORDER BY id DESC");
  while($r=$rs->fetch_assoc()) fputcsv($out,$r);
  fclose($out); exit;
}

/* ====== Jika bukan API: render halaman ====== */
$me = htmlspecialchars($_SESSION['nama'] ?? 'Super Admin', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1"/>
  <title>Dashboard Super Admin - Bank Sampah Karangsewu</title>
  <meta name="theme-color" content="#28a745"/>

  <!-- ===================================================================
       URUTAN CSS ADMINLTE (jangan ditukar):
       1) Font Awesome  -> menyediakan semua <i class="fas fa-*">
       2) AdminLTE      -> sudah memuat Bootstrap 4 di dalamnya
       3) Plugin lain   -> di sini: Leaflet untuk peta
       4) CSS kustom    -> paling akhir supaya bisa menimpa AdminLTE
       =================================================================== -->
  <link rel="stylesheet" href="assets/fonts/fonts.css"><!-- huruf Inter, sama dengan beranda -->
  <link rel="stylesheet" href="assets/fontawesome/css/all.min.css"/>
  <link rel="stylesheet" href="assets/adminlte/css/adminlte.min.css"/>
  <link rel="stylesheet" href="assets/leaflet/leaflet.css"/>
  <link rel="stylesheet" href="super_admin_lte.css?v=1"/>

  <!-- Mode gelap diterapkan SEBELUM halaman digambar agar tidak berkedip putih -->
  <script>(function(){try{var t=localStorage.getItem('tema');if(t!=='terang'&&(t==='gelap'||matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('tema-gelap','dark-mode');}}catch(e){}})();</script>
  <link rel="stylesheet" href="tema.css?v=4"/>
  <link rel="stylesheet" href="mobile.css?v=5"/>
  <link rel="stylesheet" href="desain.css?v=1"/>
</head>

<!--
  Class pada <body> = "saklar layout" AdminLTE. Yang dipakai di sini:
    hold-transition     : mematikan animasi saat halaman pertama dimuat
    sidebar-mini        : sidebar menyusut jadi ikon saat dilipat
    layout-fixed        : sidebar ikut diam saat konten digulir
    layout-navbar-fixed : navbar atas menempel di layar
  Tambahan yang bisa dicoba: dark-mode, text-sm, sidebar-collapse
-->
<body class="hold-transition sidebar-mini layout-fixed layout-navbar-fixed">
<div class="wrapper">

  <!-- ============================ NAVBAR ATAS ============================ -->
  <nav class="main-header navbar navbar-expand navbar-white navbar-light">
    <ul class="navbar-nav">
      <!-- data-widget="pushmenu" = tombol buka/tutup sidebar (butuh adminlte.min.js) -->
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
        <a class="nav-link" href="#" id="btnRefreshAll" title="Muat ulang semua data">
          <i class="fas fa-sync-alt"></i>
        </a>
      </li>
      <li class="nav-item dropdown">
        <a class="nav-link" data-toggle="dropdown" href="#">
          <i class="far fa-user-circle mr-1"></i> <?= $me; ?>
        </a>
        <div class="dropdown-menu dropdown-menu-right">
          <span class="dropdown-item dropdown-header">Super Admin</span>
          <div class="dropdown-divider"></div>
          <a href="ganti_password.php" class="dropdown-item"><i class="fas fa-key mr-2"></i> Ganti Password</a>
          <div class="dropdown-divider"></div>
          <a href="logout.php" class="dropdown-item text-danger"><i class="fas fa-sign-out-alt mr-2"></i> Keluar</a>
        </div>
      </li>
    </ul>
  </nav>

  <!-- ============================== SIDEBAR ============================== -->
  <!-- Ganti warna: sidebar-dark-success / -primary / -danger, atau sidebar-light-* -->
  <aside class="main-sidebar sidebar-dark-success elevation-4">
    <a href="#overview" class="brand-link" data-panel="overview">
      <i class="fas fa-leaf brand-image-icon"></i>
      <span class="brand-text font-weight-light">Karangsewu</span>
    </a>

    <div class="sidebar">
      <div class="user-panel mt-3 pb-3 mb-3 d-flex align-items-center">
        <div class="image"><i class="fas fa-user-shield text-white"></i></div>
        <div class="info">
          <span class="d-block text-white"><?= $me; ?></span>
          <small class="text-muted">Super Admin</small>
        </div>
      </div>

      <nav class="mt-2">
        <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu" data-accordion="false">
          <li class="nav-item">
            <a href="#overview" class="nav-link active" data-panel="overview">
              <i class="nav-icon fas fa-tachometer-alt"></i><p>Ikhtisar</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#admins" class="nav-link" data-panel="admins">
              <i class="nav-icon fas fa-user-shield"></i>
              <p>Admin <span class="badge badge-success right" id="navBadgeAdmins">0</span></p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#users" class="nav-link" data-panel="users">
              <i class="nav-icon fas fa-users"></i>
              <p>Users <span class="badge badge-info right" id="navBadgeUsers">0</span></p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#transaksi" class="nav-link" data-panel="transaksi">
              <i class="nav-icon fas fa-exchange-alt"></i><p>Transaksi</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#laporan" class="nav-link" data-panel="laporan">
              <i class="nav-icon fas fa-chart-bar"></i><p>Laporan</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#map" class="nav-link" data-panel="map">
              <i class="nav-icon fas fa-map-marked-alt"></i><p>Peta Titik</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#sampah" class="nav-link" data-panel="sampah">
              <i class="nav-icon fas fa-recycle"></i><p>Jenis Sampah</p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#penarikan" class="nav-link" data-panel="penarikan">
              <i class="nav-icon fas fa-money-bill-wave"></i>
              <p>Penarikan <span class="badge badge-warning right" id="navBadgeWd">0</span></p>
            </a>
          </li>
          <li class="nav-item">
            <a href="#export" class="nav-link" data-panel="export">
              <i class="nav-icon fas fa-file-export"></i><p>Ekspor Data</p>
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

  <!-- ========================== KONTEN UTAMA ============================= -->
  <div class="content-wrapper">

    <!-- Judul halaman + breadcrumb (diisi ulang oleh JS saat pindah menu) -->
    <div class="content-header">
      <div class="container-fluid">
        <div class="row mb-2">
          <div class="col-sm-6">
            <h1 class="m-0" id="pageTitle">Ikhtisar</h1>
            <small class="text-muted" id="pageSub">Statistik ringkas sistem.</small>
          </div>
          <div class="col-sm-6">
            <ol class="breadcrumb float-sm-right">
              <li class="breadcrumb-item"><a href="#overview" data-panel="overview">Dashboard</a></li>
              <li class="breadcrumb-item active" id="pageCrumb">Ikhtisar</li>
            </ol>
          </div>
        </div>
      </div>
    </div>

    <section class="content">
      <div class="container-fluid">

        <!-- ======================= PANEL: IKHTISAR ======================= -->
        <div class="content-panel" id="overview" data-title="Ikhtisar" data-sub="Statistik ringkas sistem.">
          <div class="row">
            <div class="col-lg-3 col-6">
              <div class="small-box bg-success">
                <div class="inner"><h3 id="totalAdmins">0</h3><p>Total Admin</p></div>
                <div class="icon"><i class="fas fa-user-shield"></i></div>
                <a href="#admins" data-panel="admins" class="small-box-footer">
                  Kelola admin <i class="fas fa-arrow-circle-right"></i>
                </a>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-info">
                <div class="inner"><h3 id="totalUsers">0</h3><p>Total User</p></div>
                <div class="icon"><i class="fas fa-users"></i></div>
                <a href="#users" data-panel="users" class="small-box-footer">
                  Kelola user <i class="fas fa-arrow-circle-right"></i>
                </a>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-primary">
                <div class="inner"><h3 id="totalPoints">0</h3><p>Titik Aktif</p></div>
                <div class="icon"><i class="fas fa-map-marker-alt"></i></div>
                <a href="#map" data-panel="map" class="small-box-footer">
                  Buka peta <i class="fas fa-arrow-circle-right"></i>
                </a>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-warning">
                <div class="inner"><h3 id="ovWdPending">0</h3><p>Penarikan Menunggu</p></div>
                <div class="icon"><i class="fas fa-hourglass-half"></i></div>
                <a href="#penarikan" data-panel="penarikan" class="small-box-footer">
                  Lihat pengajuan <i class="fas fa-arrow-circle-right"></i>
                </a>
              </div>
            </div>
          </div>

          <div class="row">
            <div class="col-lg-6">
              <div class="card card-success card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-chart-pie mr-1"></i> Distribusi Role</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <div class="progress-group">
                    Admin <span class="float-right"><b id="rc_admin">0</b></span>
                    <div class="progress progress-sm"><div class="progress-bar bg-success" id="bar_admin" style="width:0%"></div></div>
                  </div>
                  <div class="progress-group">
                    User <span class="float-right"><b id="rc_user">0</b></span>
                    <div class="progress progress-sm"><div class="progress-bar bg-info" id="bar_user" style="width:0%"></div></div>
                  </div>
                  <div class="progress-group mb-0">
                    Super Admin <span class="float-right"><b id="rc_sa">0</b></span>
                    <div class="progress progress-sm"><div class="progress-bar bg-danger" id="bar_sa" style="width:0%"></div></div>
                  </div>
                </div>
              </div>
            </div>

            <div class="col-lg-6">
              <div class="card card-primary card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-bolt mr-1"></i> Aksi Cepat</h3></div>
                <div class="card-body">
                  <div class="row text-center">
                    <div class="col-6 mb-3">
                      <a href="#admins" data-panel="admins" class="btn btn-outline-success btn-block py-3">
                        <i class="fas fa-user-plus d-block mb-1 fa-lg"></i> Tambah Admin
                      </a>
                    </div>
                    <div class="col-6 mb-3">
                      <a href="#map" data-panel="map" class="btn btn-outline-primary btn-block py-3">
                        <i class="fas fa-map-pin d-block mb-1 fa-lg"></i> Tambah Titik
                      </a>
                    </div>
                    <div class="col-6">
                      <a href="#sampah" data-panel="sampah" class="btn btn-outline-warning btn-block py-3">
                        <i class="fas fa-tags d-block mb-1 fa-lg"></i> Atur Harga
                      </a>
                    </div>
                    <div class="col-6">
                      <a href="#export" data-panel="export" class="btn btn-outline-secondary btn-block py-3">
                        <i class="fas fa-download d-block mb-1 fa-lg"></i> Ekspor CSV
                      </a>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- ======================== PANEL: ADMIN ========================= -->
        <div class="content-panel" id="admins" data-title="Direktori Admin" data-sub="Kelola akun admin/pengepul." hidden>
          <div class="row">
            <div class="col-lg-8">
              <div class="card card-success card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-users-cog mr-1"></i> Daftar Admin</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" id="exportAdmins" title="Ekspor CSV"><i class="fas fa-file-csv"></i></button>
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>

                <div class="card-body">
                  <div class="form-row align-items-center mb-3">
                    <div class="col-md-6 mb-2 mb-md-0">
                      <div class="input-group input-group-sm">
                        <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
                        <input id="adminSearch" type="text" class="form-control" placeholder="Cari nama / HP / alamat…"/>
                      </div>
                    </div>
                    <div class="col-md-3 mb-2 mb-md-0">
                      <select id="adminPerPage" class="form-control form-control-sm">
                        <option value="10">10 / halaman</option>
                        <option value="20">20 / halaman</option>
                        <option value="50">50 / halaman</option>
                      </select>
                    </div>
                    <div class="col-md-3">
                      <button id="reloadAdmins" class="btn btn-sm btn-primary btn-block">
                        <i class="fas fa-sync-alt mr-1"></i> Muat Ulang
                      </button>
                    </div>
                  </div>

                  <div class="table-responsive">
                    <table id="adminsTable" class="table table-hover table-sm table-striped text-nowrap mb-0">
                      <thead class="thead-light">
                        <tr>
                          <th style="width:60px">ID</th><th>Nama</th><th>No HP</th>
                          <th>Alamat</th><th>Aktif ≤90h</th><th style="width:170px">Aksi</th>
                        </tr>
                      </thead>
                      <tbody></tbody>
                    </table>
                  </div>
                </div>

                <div class="card-footer d-flex justify-content-between align-items-center py-2">
                  <button class="btn btn-sm btn-outline-secondary" id="prevPage"><i class="fas fa-chevron-left"></i></button>
                  <span id="pageInfo" class="text-muted small">Hal. 1</span>
                  <button class="btn btn-sm btn-outline-secondary" id="nextPage"><i class="fas fa-chevron-right"></i></button>
                </div>
              </div>
            </div>

            <div class="col-lg-4">
              <!-- Satu form untuk dua keperluan. Saat tombol Edit di tabel
                   ditekan, JS mengisi #ad_id dan formnya berubah jadi mode
                   ubah — judul, tombol, dan catatannya ikut menyesuaikan. -->
              <div class="card card-primary card-outline" id="adminFormCard">
                <div class="card-header">
                  <h3 class="card-title">
                    <i class="fas fa-user-plus mr-1" id="adminFormIcon"></i>
                    <span id="adminFormTitle">Tambah Admin Baru</span>
                  </h3>
                </div>
                <form id="addAdminForm" autocomplete="off">
                  <div class="card-body">
                    <input type="hidden" id="ad_id"/>
                    <div class="form-group">
                      <label for="ad_nama">Nama</label>
                      <input id="ad_nama" type="text" class="form-control" required/>
                    </div>
                    <div class="form-group">
                      <label for="adding_hp">No HP</label>
                      <input id="adding_hp" type="text" class="form-control" inputmode="numeric" required/>
                    </div>
                    <div class="form-group">
                      <label for="ad_alamat">Alamat</label>
                      <input id="ad_alamat" type="text" class="form-control"/>
                    </div>
                    <div class="callout callout-info py-2 mb-0" id="adminFormHint">
                      <small>Password default: <code>Karangsewu777</code></small>
                    </div>
                  </div>
                  <div class="card-footer">
                    <button type="submit" class="btn btn-success" id="adminFormSubmit">
                      <i class="fas fa-plus mr-1"></i> Tambah
                    </button>
                    <button type="button" class="btn btn-default" id="adminFormCancel">Batal</button>
                  </div>
                </form>
              </div>
            </div>
          </div>
        </div>

        <!-- ========================= PANEL: USER ========================= -->
        <div class="content-panel" id="users" data-title="Direktori User" data-sub="Hapus hanya bisa untuk akun non-aktif 90 hari." hidden>
          <div class="card card-info card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-users mr-1"></i> Daftar User</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" id="exportUsers" title="Ekspor CSV"><i class="fas fa-file-csv"></i></button>
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>

            <div class="card-body">
              <div class="form-row align-items-center mb-3">
                <div class="col-md-5 mb-2 mb-md-0">
                  <div class="input-group input-group-sm">
                    <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
                    <input id="userSearch" type="text" class="form-control" placeholder="Cari nama / HP / alamat…"/>
                  </div>
                </div>
                <div class="col-md-3 mb-2 mb-md-0">
                  <select id="userPerPage" class="form-control form-control-sm">
                    <option value="10">10 / halaman</option>
                    <option value="20">20 / halaman</option>
                    <option value="50">50 / halaman</option>
                  </select>
                </div>
                <div class="col-md-2 mb-2 mb-md-0">
                  <div class="custom-control custom-switch">
                    <input type="checkbox" class="custom-control-input" id="onlyInactive"/>
                    <label class="custom-control-label" for="onlyInactive">Non-aktif</label>
                  </div>
                </div>
                <div class="col-md-2">
                  <button id="reloadUsers" class="btn btn-sm btn-primary btn-block">
                    <i class="fas fa-sync-alt mr-1"></i> Muat Ulang
                  </button>
                </div>
              </div>

              <div class="table-responsive">
                <table id="usersTable" class="table table-hover table-sm table-striped text-nowrap mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th style="width:60px">ID</th><th>Nama</th><th>No HP</th>
                      <th>Alamat</th><th>Verifikasi</th><th>Aktif ≤90h</th><th style="width:100px">Aksi</th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
            </div>

            <div class="card-footer d-flex justify-content-between align-items-center py-2">
              <button class="btn btn-sm btn-outline-secondary" id="uPrev"><i class="fas fa-chevron-left"></i></button>
              <span id="uPageInfo" class="text-muted small">Hal. 1</span>
              <button class="btn btn-sm btn-outline-secondary" id="uNext"><i class="fas fa-chevron-right"></i></button>
            </div>
          </div>
        </div>

        <!-- ======================= PANEL: TRANSAKSI ====================== -->
        <div class="content-panel" id="transaksi" data-title="Monitoring Transaksi" data-sub="Seluruh setoran dari semua pengepul. Nilai rupiah memakai harga saat setoran dicatat." hidden>

          <div class="row">
            <div class="col-md-4">
              <div class="info-box">
                <span class="info-box-icon bg-info"><i class="fas fa-receipt"></i></span>
                <div class="info-box-content">
                  <span class="info-box-text">Jumlah Transaksi</span>
                  <span class="info-box-number" id="trxStatN">0</span>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="info-box">
                <span class="info-box-icon bg-success"><i class="fas fa-weight-hanging"></i></span>
                <div class="info-box-content">
                  <span class="info-box-text">Total Berat</span>
                  <span class="info-box-number" id="trxStatKg">0 kg</span>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="info-box">
                <span class="info-box-icon bg-primary"><i class="fas fa-coins"></i></span>
                <div class="info-box-content">
                  <span class="info-box-text">Total Nilai</span>
                  <span class="info-box-number" id="trxStatRp">Rp 0</span>
                </div>
              </div>
            </div>
          </div>

          <div class="card card-info card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-filter mr-1"></i> Penyaring</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" data-export-trx="exportTransaksi" title="Ekspor hasil saringan ke CSV">
                  <i class="fas fa-file-csv"></i>
                </button>
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="form-row">
                <div class="col-md-2 mb-2">
                  <label class="small mb-1" for="trxDari">Dari tanggal</label>
                  <input type="date" id="trxDari" class="form-control form-control-sm"/>
                </div>
                <div class="col-md-2 mb-2">
                  <label class="small mb-1" for="trxSampai">Sampai tanggal</label>
                  <input type="date" id="trxSampai" class="form-control form-control-sm"/>
                </div>
                <div class="col-md-2 mb-2">
                  <label class="small mb-1" for="trxAdmin">Pengepul</label>
                  <select id="trxAdmin" class="form-control form-control-sm"><option value="">Semua</option></select>
                </div>
                <div class="col-md-2 mb-2">
                  <label class="small mb-1" for="trxJenis">Jenis sampah</label>
                  <select id="trxJenis" class="form-control form-control-sm"><option value="">Semua</option></select>
                </div>
                <div class="col-md-2 mb-2">
                  <label class="small mb-1" for="trxQ">Cari nasabah</label>
                  <input type="text" id="trxQ" class="form-control form-control-sm" placeholder="nama / no HP"/>
                </div>
                <div class="col-md-2 mb-2">
                  <label class="small mb-1" for="trxPerPage">Baris</label>
                  <select id="trxPerPage" class="form-control form-control-sm">
                    <option value="20">20 / halaman</option>
                    <option value="50">50 / halaman</option>
                    <option value="100">100 / halaman</option>
                  </select>
                </div>
              </div>
              <button id="trxApply" class="btn btn-sm btn-primary"><i class="fas fa-search mr-1"></i> Terapkan</button>
              <button id="trxReset" class="btn btn-sm btn-default">Reset Saringan</button>
            </div>
          </div>

          <div class="card card-outline card-secondary">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-list mr-1"></i> Daftar Transaksi</h3></div>
            <div class="card-body">
              <div class="table-responsive">
                <table id="trxTable" class="table table-hover table-sm table-striped text-nowrap mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th>ID</th><th>Tanggal</th><th>Nasabah</th><th>No HP</th><th>Pengepul</th>
                      <th>Jenis</th><th>Kategori</th><th>Berat</th><th>Harga/kg</th><th>Nominal</th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
            </div>
            <div class="card-footer d-flex justify-content-between align-items-center py-2">
              <button class="btn btn-sm btn-outline-secondary" id="trxPrev"><i class="fas fa-chevron-left"></i></button>
              <span id="trxPageInfo" class="text-muted small">Hal. 1</span>
              <button class="btn btn-sm btn-outline-secondary" id="trxNext"><i class="fas fa-chevron-right"></i></button>
            </div>
          </div>
        </div>

        <!-- ======================== PANEL: LAPORAN ======================= -->
        <div class="content-panel" id="laporan" data-title="Laporan" data-sub="Rekap volume sampah, kinerja pengepul, dan tabungan warga." hidden>

          <div class="row">
            <div class="col-lg-3 col-6">
              <div class="small-box bg-info">
                <div class="inner"><h3 id="lapN">0</h3><p>Transaksi</p></div>
                <div class="icon"><i class="fas fa-receipt"></i></div>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-success">
                <div class="inner"><h3 id="lapKg">0</h3><p>Total Sampah (kg)</p></div>
                <div class="icon"><i class="fas fa-recycle"></i></div>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-primary">
                <div class="inner"><h3 id="lapRp" class="text-nowrap">Rp 0</h3><p>Nilai Sampah</p></div>
                <div class="icon"><i class="fas fa-coins"></i></div>
              </div>
            </div>
            <div class="col-lg-3 col-6">
              <div class="small-box bg-warning">
                <div class="inner"><h3 id="lapSaldo" class="text-nowrap">Rp 0</h3><p>Saldo Tersimpan</p></div>
                <div class="icon"><i class="fas fa-piggy-bank"></i></div>
              </div>
            </div>
          </div>

          <div class="card card-primary card-outline">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-calendar-alt mr-1"></i> Rentang Laporan</h3></div>
            <div class="card-body">
              <div class="form-row align-items-end">
                <div class="col-md-3 mb-2">
                  <label class="small mb-1" for="lapDari">Dari tanggal</label>
                  <input type="date" id="lapDari" class="form-control form-control-sm"/>
                </div>
                <div class="col-md-3 mb-2">
                  <label class="small mb-1" for="lapSampai">Sampai tanggal</label>
                  <input type="date" id="lapSampai" class="form-control form-control-sm"/>
                </div>
                <div class="col-md-6 mb-2">
                  <button id="lapApply" class="btn btn-sm btn-primary"><i class="fas fa-sync-alt mr-1"></i> Terapkan</button>
                  <button id="lapReset" class="btn btn-sm btn-default">Semua Waktu</button>
                </div>
              </div>
              <small class="text-muted">
                Rentang tanggal berlaku untuk laporan bulanan, jenis sampah, dan kinerja pengepul.
                Laporan tabungan selalu menampilkan saldo terkini karena saldo tidak punya rentang waktu.
              </small>
            </div>
          </div>

          <div class="row">
            <div class="col-lg-6">
              <div class="card card-success card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-calendar mr-1"></i> Laporan Bulanan</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-export-lap="exportLaporanBulanan" title="Ekspor CSV"><i class="fas fa-file-csv"></i></button>
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <div class="table-responsive">
                    <table id="lapBulananTable" class="table table-sm table-hover table-striped text-nowrap mb-0">
                      <thead class="thead-light">
                        <tr><th>Bulan</th><th>Transaksi</th><th>Berat</th><th>Nilai</th><th>Nasabah</th></tr>
                      </thead>
                      <tbody></tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>

            <div class="col-lg-6">
              <div class="card card-warning card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-recycle mr-1"></i> Volume per Jenis Sampah</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-export-lap="exportLaporanJenis" title="Ekspor CSV"><i class="fas fa-file-csv"></i></button>
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <div class="table-responsive">
                    <table id="lapJenisTable" class="table table-sm table-hover table-striped text-nowrap mb-0">
                      <thead class="thead-light">
                        <tr><th>Jenis</th><th>Kategori</th><th>Transaksi</th><th>Berat</th><th>Nilai</th></tr>
                      </thead>
                      <tbody></tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div class="card card-info card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-user-check mr-1"></i> Kinerja Pengepul</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" data-export-lap="exportLaporanPengepul" title="Ekspor CSV"><i class="fas fa-file-csv"></i></button>
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="table-responsive">
                <table id="lapPengepulTable" class="table table-sm table-hover table-striped text-nowrap mb-0">
                  <thead class="thead-light">
                    <tr><th>Pengepul</th><th>No HP</th><th>Transaksi</th><th>Nasabah Dilayani</th><th>Berat</th><th>Nilai</th><th>Terakhir Mencatat</th></tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
            </div>
          </div>

          <div class="card card-secondary card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-piggy-bank mr-1"></i> Laporan Tabungan Warga</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" data-export-lap="exportLaporanTabungan" title="Ekspor CSV"><i class="fas fa-file-csv"></i></button>
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="table-responsive">
                <table id="lapTabunganTable" class="table table-sm table-hover table-striped text-nowrap mb-0">
                  <thead class="thead-light">
                    <tr><th>ID</th><th>Nama</th><th>No HP</th><th>Saldo</th><th>Transaksi</th><th>Berat</th><th>Total Setoran</th><th>Sudah Ditarik</th></tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- ========================== PANEL: PETA ======================== -->
        <div class="content-panel" id="map" data-title="Kelola Peta Titik" data-sub="Klik peta untuk mengisi koordinat titik baru." hidden>
          <div class="row">
            <div class="col-lg-8">
              <div class="card card-primary card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-map-marked-alt mr-1"></i> Peta</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" id="fitAll" title="Fit ke semua marker"><i class="fas fa-expand"></i></button>
                    <button type="button" class="btn btn-tool" id="locateMe" title="Lokasi saya"><i class="fas fa-crosshairs"></i></button>
                  </div>
                </div>
                <div class="card-body p-0">
                  <div id="adminMap" role="application" aria-label="Peta titik lokasi"></div>
                </div>
                <div class="card-footer">
                  <div class="form-row align-items-center">
                    <div class="col-md-3 mb-2 mb-md-0">
                      <select id="fltType" class="form-control form-control-sm">
                        <option value="">Semua Jenis</option>
                        <option>Pengepul</option><option>TPS</option>
                        <option>Bank Sampah</option><option>Lainnya</option>
                      </select>
                    </div>
                    <div class="col-md-4 mb-2 mb-md-0">
                      <input id="fltQ" type="text" class="form-control form-control-sm" placeholder="Cari titik…"/>
                    </div>
                    <div class="col-md-3 mb-2 mb-md-0">
                      <div class="custom-control custom-switch">
                        <input type="checkbox" class="custom-control-input" id="fltActive" checked/>
                        <label class="custom-control-label" for="fltActive">Hanya aktif</label>
                      </div>
                    </div>
                    <div class="col-md-2">
                      <button id="applyFilter" class="btn btn-sm btn-primary btn-block">Terapkan</button>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div class="col-lg-4">
              <div class="card card-success card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-map-pin mr-1"></i> Form Titik</h3></div>
                <form id="pointForm" autocomplete="off">
                  <div class="card-body">
                    <input type="hidden" id="point_id"/>
                    <div class="form-group">
                      <label for="point_name">Nama Titik</label>
                      <input id="point_name" type="text" class="form-control form-control-sm" required/>
                    </div>
                    <div class="form-group">
                      <label for="point_type">Jenis</label>
                      <select id="point_type" class="form-control form-control-sm">
                        <option>Pengepul</option><option>TPS</option>
                        <option>Bank Sampah</option><option>Lainnya</option>
                      </select>
                    </div>
                    <div class="form-group">
                      <label for="point_phone">No HP</label>
                      <input id="point_phone" type="text" class="form-control form-control-sm"/>
                    </div>
                    <div class="form-group">
                      <label for="point_address">Alamat</label>
                      <input id="point_address" type="text" class="form-control form-control-sm"/>
                    </div>
                    <div class="form-row">
                      <div class="col-6 form-group">
                        <label for="point_lat">Lat</label>
                        <input id="point_lat" type="number" step="0.0000001" class="form-control form-control-sm" required/>
                      </div>
                      <div class="col-6 form-group">
                        <label for="point_lng">Lng</label>
                        <input id="point_lng" type="number" step="0.0000001" class="form-control form-control-sm" required/>
                      </div>
                    </div>
                    <div class="custom-control custom-switch">
                      <input type="checkbox" class="custom-control-input" id="point_active" checked/>
                      <label class="custom-control-label" for="point_active">Titik aktif</label>
                    </div>
                  </div>
                  <div class="card-footer">
                    <button type="button" id="savePoint" class="btn btn-success"><i class="fas fa-save mr-1"></i> Simpan</button>
                    <button type="button" id="resetPoint" class="btn btn-default">Reset</button>
                  </div>
                </form>
              </div>
            </div>
          </div>

          <div class="card card-outline card-secondary">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-list mr-1"></i> Daftar Titik</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" id="exportPoints" title="Ekspor CSV"><i class="fas fa-file-csv"></i></button>
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="table-responsive">
                <table id="pointsTable" class="table table-hover table-sm table-striped text-nowrap mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th style="width:60px">ID</th><th>Nama</th><th>Jenis</th>
                      <th>Lat</th><th>Lng</th><th>Aktif</th><th style="width:130px">Aksi</th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- ====================== PANEL: JENIS SAMPAH ==================== -->
        <div class="content-panel" id="sampah" data-title="Daftar Jenis Sampah" data-sub="Kelola jenis sampah dan harga per kilogram." hidden>
          <div class="row">
            <div class="col-lg-8">
              <div class="card card-warning card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-recycle mr-1"></i> Jenis Sampah</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <div class="table-responsive">
                    <table id="sampahTable" class="table table-hover table-sm table-striped text-nowrap mb-0">
                      <thead class="thead-light">
                        <tr>
                          <th style="width:60px">ID</th><th>Jenis</th><th>Kategori</th>
                          <th>Harga</th><th style="width:130px">Aksi</th>
                        </tr>
                      </thead>
                      <tbody></tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>

            <div class="col-lg-4">
              <div class="card card-success card-outline">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-tags mr-1"></i> Form Jenis Sampah</h3></div>
                <form id="sampahForm">
                  <div class="card-body">
                    <input type="hidden" id="sampah_id"/>
                    <div class="form-group">
                      <label for="sampah_jenis">Jenis</label>
                      <input id="sampah_jenis" type="text" class="form-control" required/>
                    </div>
                    <div class="form-group">
                      <label for="sampah_harga">Harga (Rp/kg)</label>
                      <input id="sampah_harga" type="number" class="form-control" required/>
                    </div>
                    <div class="form-group mb-0">
                      <label for="sampah_kategori">Kategori</label>
                      <select id="sampah_kategori" class="form-control" required></select>
                    </div>
                  </div>
                  <div class="card-footer">
                    <button type="submit" class="btn btn-success"><i class="fas fa-save mr-1"></i> Simpan</button>
                    <button type="reset" class="btn btn-default" id="sampahReset">Reset</button>
                  </div>
                </form>
              </div>
            </div>
          </div>

          <div class="row">
            <div class="col-lg-5">
              <div class="card card-info card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-layer-group mr-1"></i> Kategori Sampah</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <form id="katForm" class="form-row align-items-end mb-3" autocomplete="off">
                    <input type="hidden" id="kat_id"/>
                    <div class="col-7">
                      <label class="small mb-1" for="kat_nama">Nama kategori</label>
                      <input id="kat_nama" type="text" class="form-control form-control-sm" maxlength="50" required/>
                    </div>
                    <div class="col-5">
                      <button type="submit" class="btn btn-sm btn-success"><i class="fas fa-save mr-1"></i> Simpan</button>
                      <button type="button" class="btn btn-sm btn-default" id="katReset">Batal</button>
                    </div>
                  </form>
                  <div class="table-responsive">
                    <table id="katTable" class="table table-sm table-hover table-striped mb-0">
                      <thead class="thead-light">
                        <tr><th style="width:55px">ID</th><th>Kategori</th><th>Dipakai</th><th style="width:110px">Aksi</th></tr>
                      </thead>
                      <tbody></tbody>
                    </table>
                  </div>
                  <small class="text-muted d-block mt-2">
                    Kategori yang masih dipakai jenis sampah tidak bisa dihapus, karena
                    penghapusannya akan ikut menghapus jenis beserta transaksinya.
                  </small>
                </div>
              </div>
            </div>

            <div class="col-lg-7">
              <div class="card card-danger card-outline">
                <div class="card-header">
                  <h3 class="card-title"><i class="fas fa-history mr-1"></i> Riwayat Perubahan Harga</h3>
                  <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-export="exportRiwayatHarga" title="Ekspor CSV"><i class="fas fa-file-csv"></i></button>
                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                  </div>
                </div>
                <div class="card-body">
                  <div class="table-responsive">
                    <table id="rhTable" class="table table-sm table-hover table-striped text-nowrap mb-0">
                      <thead class="thead-light">
                        <tr><th>Jenis</th><th>Harga Lama</th><th>Harga Baru</th><th>Selisih</th><th>Diubah Oleh</th><th>Tanggal</th></tr>
                      </thead>
                      <tbody></tbody>
                    </table>
                  </div>
                  <small class="text-muted d-block mt-2">
                    Tercatat otomatis setiap kali harga diubah, baik dari dashboard ini
                    maupun dari dashboard admin/pengepul.
                  </small>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- ======================= PANEL: PENARIKAN ====================== -->
        <div class="content-panel" id="penarikan" data-title="Penarikan Saldo" data-sub="Pemantauan saja — persetujuan dilakukan oleh admin/pengepul." hidden>
          <div class="row">
            <div class="col-md-4">
              <div class="info-box">
                <span class="info-box-icon bg-warning"><i class="fas fa-hourglass-half"></i></span>
                <div class="info-box-content">
                  <span class="info-box-text">Menunggu</span>
                  <span class="info-box-number" id="wdStatPending">0</span>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="info-box">
                <span class="info-box-icon bg-success"><i class="fas fa-check"></i></span>
                <div class="info-box-content">
                  <span class="info-box-text">Disetujui</span>
                  <span class="info-box-number" id="wdStatApproved">0</span>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="info-box">
                <span class="info-box-icon bg-primary"><i class="fas fa-wallet"></i></span>
                <div class="info-box-content">
                  <span class="info-box-text">Total Tercairkan</span>
                  <span class="info-box-number" id="wdStatTotal">Rp 0</span>
                </div>
              </div>
            </div>
          </div>

          <div class="card card-warning card-outline">
            <div class="card-header">
              <h3 class="card-title"><i class="fas fa-money-bill-wave mr-1"></i> Riwayat Pengajuan</h3>
              <div class="card-tools">
                <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
              </div>
            </div>
            <div class="card-body">
              <div class="form-row align-items-center mb-3">
                <div class="col-md-3 mb-2 mb-md-0">
                  <select id="wdFilterStatus" class="form-control form-control-sm">
                    <option value="">Semua Status</option>
                    <option value="pending">Menunggu</option>
                    <option value="disetujui">Disetujui</option>
                    <option value="ditolak">Ditolak</option>
                  </select>
                </div>
                <div class="col-md-2">
                  <button id="reloadWithdrawals" class="btn btn-sm btn-primary btn-block">
                    <i class="fas fa-sync-alt mr-1"></i> Muat Ulang
                  </button>
                </div>
              </div>

              <div class="table-responsive">
                <table id="withdrawalsTable" class="table table-hover table-sm table-striped text-nowrap mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th style="width:60px">ID</th><th>Nama</th><th>No HP</th><th>Jumlah</th>
                      <th>Status</th><th>Diajukan</th><th>Diproses oleh</th><th>Catatan</th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- ========================= PANEL: EKSPOR ======================= -->
        <div class="content-panel" id="export" data-title="Ekspor Data" data-sub="Unduh data dalam format CSV (bisa dibuka di Excel)." hidden>
          <div class="row">
            <div class="col-md-4">
              <div class="card card-success card-outline">
                <div class="card-body text-center">
                  <i class="fas fa-user-shield fa-3x text-success mb-3"></i>
                  <h5>Data Admin</h5>
                  <p class="text-muted small mb-3">Termasuk status aktif 90 hari terakhir.</p>
                  <button class="btn btn-success btn-block" data-export="exportAdmins">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="card card-info card-outline">
                <div class="card-body text-center">
                  <i class="fas fa-users fa-3x text-info mb-3"></i>
                  <h5>Data User</h5>
                  <p class="text-muted small mb-3">Seluruh nasabah beserta transaksi terakhir.</p>
                  <button class="btn btn-info btn-block" data-export="exportUsers">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="card card-primary card-outline">
                <div class="card-body text-center">
                  <i class="fas fa-map-marker-alt fa-3x text-primary mb-3"></i>
                  <h5>Titik Lokasi</h5>
                  <p class="text-muted small mb-3">Koordinat pengepul, TPS, dan bank sampah.</p>
                  <button class="btn btn-primary btn-block" data-export="exportPoints">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
          </div>

          <h5 class="mt-2 mb-3 text-muted"><i class="fas fa-chart-bar mr-1"></i> Berkas Laporan</h5>
          <p class="text-muted small">
            Berkas di bawah berisi <strong>seluruh periode</strong>. Untuk mengunduh laporan
            sesuai rentang tanggal tertentu, gunakan tombol ekspor di dalam menu
            <a href="#laporan" data-panel="laporan">Laporan</a> atau <a href="#transaksi" data-panel="transaksi">Transaksi</a>.
          </p>
          <div class="row">
            <div class="col-md-4 mb-3">
              <div class="card card-outline card-secondary mb-0 h-100">
                <div class="card-body text-center">
                  <i class="fas fa-exchange-alt fa-2x text-secondary mb-2"></i>
                  <h6>Seluruh Transaksi</h6>
                  <p class="text-muted small mb-3">Rinci per setoran, lengkap dengan pengepul pencatatnya.</p>
                  <button class="btn btn-sm btn-outline-secondary btn-block" data-export="exportTransaksi">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-4 mb-3">
              <div class="card card-outline card-success mb-0 h-100">
                <div class="card-body text-center">
                  <i class="fas fa-calendar fa-2x text-success mb-2"></i>
                  <h6>Rekap Bulanan</h6>
                  <p class="text-muted small mb-3">Volume dan nilai sampah per bulan.</p>
                  <button class="btn btn-sm btn-outline-success btn-block" data-export="exportLaporanBulanan">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-4 mb-3">
              <div class="card card-outline card-warning mb-0 h-100">
                <div class="card-body text-center">
                  <i class="fas fa-recycle fa-2x text-warning mb-2"></i>
                  <h6>Volume per Jenis</h6>
                  <p class="text-muted small mb-3">Jenis sampah apa yang paling banyak terkumpul.</p>
                  <button class="btn btn-sm btn-outline-warning btn-block" data-export="exportLaporanJenis">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-4 mb-3">
              <div class="card card-outline card-info mb-0 h-100">
                <div class="card-body text-center">
                  <i class="fas fa-user-check fa-2x text-info mb-2"></i>
                  <h6>Kinerja Pengepul</h6>
                  <p class="text-muted small mb-3">Jumlah transaksi dan volume per pengepul.</p>
                  <button class="btn btn-sm btn-outline-info btn-block" data-export="exportLaporanPengepul">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-4 mb-3">
              <div class="card card-outline card-primary mb-0 h-100">
                <div class="card-body text-center">
                  <i class="fas fa-piggy-bank fa-2x text-primary mb-2"></i>
                  <h6>Tabungan Warga</h6>
                  <p class="text-muted small mb-3">Saldo, total setoran, dan yang sudah ditarik.</p>
                  <button class="btn btn-sm btn-outline-primary btn-block" data-export="exportLaporanTabungan">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-4 mb-3">
              <div class="card card-outline card-danger mb-0 h-100">
                <div class="card-body text-center">
                  <i class="fas fa-history fa-2x text-danger mb-2"></i>
                  <h6>Riwayat Harga</h6>
                  <p class="text-muted small mb-3">Jejak setiap perubahan harga per kilogram.</p>
                  <button class="btn btn-sm btn-outline-danger btn-block" data-export="exportRiwayatHarga">
                    <i class="fas fa-download mr-1"></i> Unduh CSV
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>

      </div>
    </section>
  </div>

  <!-- ============================== FOOTER =============================== -->
  <footer class="main-footer text-sm">
    <div class="float-right d-none d-sm-inline">
      <a href="https://github.com/Kapatika-chatra1/tabungansampahKU/activity">Informatika KKN UII Angkatan 71 2025</a>
    </div>
    <strong>&copy; <?= date('Y'); ?> Bank Sampah Karangsewu.</strong> Dashboard Super Admin.
  </footer>
</div>
<!-- ./wrapper -->

<!-- ===================================================================
     URUTAN JS ADMINLTE (wajib berurutan):
     1) jQuery  2) Bootstrap bundle  3) AdminLTE  4) plugin  5) skrip app
     =================================================================== -->
<script src="assets/jquery/jquery.min.js"></script>
<script src="assets/bootstrap/bootstrap.bundle.min.js"></script>
<script src="assets/adminlte/js/adminlte.min.js"></script>
<script src="assets/leaflet/leaflet.js"></script>
<script src="super_admin.js?v=11"></script>
<script src="tema.js?v=1"></script>
</body>
</html>
