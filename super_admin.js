// super_admin.js v8 — Super Admin Karangsewu (tampilan AdminLTE 3)
// File ini mengurus DATA + INTERAKSI. Layout/visual ditangani AdminLTE
// (lihat super_admin.php dan super_admin_lte.css).
(() => {
  const API = 'super_admin.php';

  /* ============================ Helpers ============================= */
  const $  = (s, el=document) => el.querySelector(s);
  const $$ = (s, el=document) => [...el.querySelectorAll(s)];
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

  const num = n => Number(n || 0).toLocaleString('id-ID');
  const rp  = n => 'Rp ' + num(n);
  const kg  = n => num(n) + ' kg';

  // Timestamp MySQL ("2026-08-03 22:05:20.000000") -> "03 Agu 2026 22.05"
  const tgl = s => {
    if (!s) return '-';
    const bersih = String(s).replace(' ', 'T').replace(/\.\d+$/, '');
    const d = new Date(bersih);
    if (isNaN(d.getTime())) return esc(s);
    return d.toLocaleDateString('id-ID', {day:'2-digit', month:'short', year:'numeric'})
         + ' ' + d.toLocaleTimeString('id-ID', {hour:'2-digit', minute:'2-digit'});
  };

  const jget  = async url => (await fetch(url, {credentials:'same-origin'})).json();
  const jpost = async (url, body) => (await fetch(url, {method:'POST', body, credentials:'same-origin'})).json();

  // Notifikasi memakai widget Toasts bawaan AdminLTE.
  function toast(msg, ok = true){
    if (window.jQuery && jQuery(document).Toasts){
      jQuery(document).Toasts('create', {
        class: ok ? 'bg-success' : 'bg-danger',
        title: ok ? 'Berhasil' : 'Gagal',
        body: msg, autohide: true, delay: 2800,
      });
    } else { alert(msg); }
  }

  const rowLoading = cols => `<tr><td colspan="${cols}" class="state-cell"><i class="fas fa-circle-notch fa-spin mr-2"></i>Memuat…</td></tr>`;
  const rowState   = (cols, msg) => `<tr><td colspan="${cols}" class="state-cell">${esc(msg)}</td></tr>`;

  const badgeYa = v => v
    ? '<span class="badge badge-success">Ya</span>'
    : '<span class="badge badge-secondary">Tidak</span>';

  /* ===================== Navigasi antar panel ======================= */
  const PANELS = ['overview','admins','users','transaksi','laporan','map','sampah','penarikan','export'];

  // Panel berat (transaksi & laporan) baru dimuat saat pertama dibuka,
  // supaya halaman tidak lambat ketika baru masuk dashboard.
  const sudahDimuat = { transaksi:false, laporan:false };

  function showPanel(name){
    if (!PANELS.includes(name)) name = 'overview';

    PANELS.forEach(p => {
      const el = document.getElementById(p);
      if (el) el.hidden = (p !== name);
    });

    $$('.nav-sidebar .nav-link').forEach(a => {
      a.classList.toggle('active', a.dataset.panel === name);
    });

    const active = document.getElementById(name);
    if (active){
      $('#pageTitle').textContent = active.dataset.title || 'Dashboard';
      $('#pageSub').textContent   = active.dataset.sub   || '';
      $('#pageCrumb').textContent = active.dataset.title || 'Dashboard';
    }

    // Leaflet menghitung ukuran saat dibuat. Kalau kontainernya tadi
    // tersembunyi, ukurannya 0 — jadi harus dihitung ulang di sini.
    if (name === 'map' && map) setTimeout(() => map.invalidateSize(), 60);

    if (name === 'transaksi' && !sudahDimuat.transaksi){
      sudahDimuat.transaksi = true;
      loadOpsiFilterTransaksi().then(loadTransaksi);
    }
    if (name === 'laporan' && !sudahDimuat.laporan){
      sudahDimuat.laporan = true;
      loadLaporan();
    }

    /* Di layar HP, AdminLTE menampilkan sidebar sebagai lapisan yang menutupi
       konten (body.sidebar-open). Tanpa baris ini, menekan menu akan mengganti
       panel di BALIK sidebar yang masih terbuka. */
    document.body.classList.remove('sidebar-open');

    window.scrollTo({top:0, behavior:'smooth'});
  }

  function bindNav(){
    document.addEventListener('click', ev => {
      const trigger = ev.target.closest('[data-panel]');
      if (!trigger) return;
      ev.preventDefault();
      const name = trigger.dataset.panel;
      history.replaceState(null, '', '#' + name);
      showPanel(name);
    });
    window.addEventListener('hashchange', () => showPanel((location.hash || '#overview').slice(1)));
    showPanel((location.hash || '#overview').slice(1));
  }

  /* ====================== Ikhtisar / statistik ====================== */
  async function loadStats(){
    try {
      const [a, p, r] = await Promise.all([
        jget(`${API}?action=countAdmins`),
        jget(`${API}?action=countActivePoints`),
        jget(`${API}?action=roleCounts`),
      ]);

      const admin = r.admin ?? 0, user = r.user ?? 0, sa = r.super_admin ?? 0;
      const total = Math.max(1, admin + user + sa);

      $('#totalAdmins').textContent = a.count ?? 0;
      $('#totalPoints').textContent = p.count ?? 0;
      $('#totalUsers').textContent  = user;

      $('#rc_admin').textContent = admin;
      $('#rc_user').textContent  = user;
      $('#rc_sa').textContent    = sa;

      $('#bar_admin').style.width = (admin / total * 100) + '%';
      $('#bar_user').style.width  = (user  / total * 100) + '%';
      $('#bar_sa').style.width    = (sa    / total * 100) + '%';

      $('#navBadgeAdmins').textContent = admin;
      $('#navBadgeUsers').textContent  = user;
    } catch(e){ console.error(e); toast('Gagal memuat statistik', false); }
  }

  /* ============================== Admin ============================= */
  const adminState = { page:1, perPage:10, q:'' };
  let barisAdmin = [];   // baris halaman aktif, dipakai tombol Edit

  // Satu form dipakai untuk dua mode: tambah (tanpa id) dan ubah (ada id).
  function setModeFormAdmin(row){
    const edit = !!row;
    $('#ad_id').value     = edit ? row.id_user : '';
    $('#ad_nama').value   = edit ? row.nama : '';
    $('#adding_hp').value = edit ? row.no_hp : '';
    $('#ad_alamat').value = edit ? (row.alamat || '') : '';

    $('#adminFormTitle').textContent = edit ? `Ubah Admin #${row.id_user}` : 'Tambah Admin Baru';
    $('#adminFormIcon').className    = edit ? 'fas fa-user-edit mr-1' : 'fas fa-user-plus mr-1';
    $('#adminFormSubmit').innerHTML  = edit
      ? '<i class="fas fa-save mr-1"></i> Simpan Perubahan'
      : '<i class="fas fa-plus mr-1"></i> Tambah';
    $('#adminFormSubmit').className  = edit ? 'btn btn-primary' : 'btn btn-success';
    $('#adminFormHint').className    = edit ? 'callout callout-warning py-2 mb-0' : 'callout callout-info py-2 mb-0';
    $('#adminFormHint').innerHTML    = edit
      ? '<small>Password tidak ikut berubah. Untuk mengganti password, pakai tombol <b>Reset PW</b> di tabel.</small>'
      : '<small>Password default: <code>Karangsewu777</code></small>';

    if (edit) $('#ad_nama').focus();
  }

  function bindAdminControls(){
    $('#adminPerPage').addEventListener('change', e => { adminState.perPage = +e.target.value || 10; adminState.page = 1; loadAdmins(); });
    $('#adminSearch').addEventListener('input',  e => { adminState.q = e.target.value.trim(); adminState.page = 1; loadAdmins(); });
    $('#reloadAdmins').addEventListener('click', () => loadAdmins());
    $('#prevPage').addEventListener('click', () => { if (adminState.page > 1){ adminState.page--; loadAdmins(); } });
    $('#nextPage').addEventListener('click', () => { adminState.page++; loadAdmins(); });
    $('#exportAdmins').addEventListener('click', () => { window.location.href = `${API}?action=exportAdmins`; });
    $('#adminFormCancel').addEventListener('click', () => setModeFormAdmin(null));

    $('#addAdminForm').addEventListener('submit', async ev => {
      ev.preventDefault();
      const id = $('#ad_id').value.trim();
      const fd = new FormData();
      fd.append('nama',   $('#ad_nama').value.trim());
      fd.append('no_hp',  $('#adding_hp').value.trim());
      fd.append('alamat', $('#ad_alamat').value.trim());
      if (id) fd.append('id_user', id);

      try {
        const r = await jpost(`${API}?action=${id ? 'updateAdmin' : 'createAdmin'}`, fd);
        if (r.success){
          toast(id ? 'Data admin diperbarui' : 'Admin ditambahkan');
          setModeFormAdmin(null);
          loadStats(); loadAdmins();
        } else toast(r.error || 'Gagal menyimpan data admin', false);
      } catch(e){ toast('Gagal menyimpan data admin', false); }
    });
  }

  async function loadAdmins(){
    const tb = $('#adminsTable tbody');
    tb.innerHTML = rowLoading(6);
    try{
      const url = `${API}?action=listAdmins&q=${encodeURIComponent(adminState.q)}&page=${adminState.page}&per_page=${adminState.perPage}`;
      const { rows, page, per_page, total } = await jget(url);
      barisAdmin = rows;

      tb.innerHTML = rows.length ? rows.map(r => `
        <tr>
          <td>${r.id_user}</td>
          <td>${esc(r.nama)}</td>
          <td>${esc(r.no_hp)}</td>
          <td>${esc(r.alamat || '-')}</td>
          <td>${badgeYa(+r.active_90d)}</td>
          <td>
            <button class="btn btn-xs btn-outline-primary" data-edit="${r.id_user}" title="Ubah data admin">
              <i class="fas fa-edit"></i>
            </button>
            <button class="btn btn-xs btn-outline-secondary" data-reset="${r.id_user}" title="Reset password ke default">
              <i class="fas fa-key"></i>
            </button>
            <button class="btn btn-xs btn-outline-danger${+r.active_90d ? ' btn-terkunci' : ''}" data-del="${r.id_user}"
              data-aktif="${+r.active_90d ? 1 : 0}"
              ${+r.active_90d ? 'title="Tidak bisa hapus: masih mencatat transaksi ≤90 hari"' : 'title="Hapus admin"'}>
              <i class="fas fa-trash"></i>
            </button>
          </td>
        </tr>`).join('') : rowState(6, 'Belum ada data');

      const maxPage = Math.max(1, Math.ceil((total || 0) / (per_page || 10)));
      $('#pageInfo').textContent = `Hal. ${page} dari ${maxPage} · ${total || 0} admin`;
      $('#prevPage').disabled = page <= 1;
      $('#nextPage').disabled = page >= maxPage;

      $$('#adminsTable [data-edit]').forEach(b => b.addEventListener('click', () => {
        const row = barisAdmin.find(x => +x.id_user === +b.dataset.edit);
        if (row) setModeFormAdmin(row);
      }));

      $$('#adminsTable [data-reset]').forEach(b => b.addEventListener('click', async () => {
        if (!confirm('Reset password admin ini ke default (Karangsewu777)?')) return;
        const fd = new FormData(); fd.append('id_user', b.dataset.reset);
        const r = await jpost(`${API}?action=resetAdminPassword`, fd);
        r.success ? toast('Password direset') : toast(r.error || 'Gagal reset password', false);
      }));

      /* Tombol hapus admin yang masih aktif tidak lagi dinonaktifkan.
         Tombol nonaktif tidak bisa diklik sehingga alasannya hanya muncul
         sebagai tooltip, yang tidak terlihat di layar sentuh. Sekarang
         permintaan tetap dikirim tanpa konfirmasi dan server yang menolak,
         lalu alasannya tampil sebagai notifikasi. */
      $$('#adminsTable [data-del]').forEach(b => b.addEventListener('click', async () => {
        if (b.dataset.aktif !== '1' && !confirm('Hapus admin ini?')) return;
        const fd = new FormData(); fd.append('id_user', b.dataset.del);
        const r = await jpost(`${API}?action=deleteAdmin`, fd);
        if (r.success){ toast('Admin dihapus'); setModeFormAdmin(null); loadStats(); loadAdmins(); }
        else toast(r.error || 'Gagal hapus admin', false);
      }));
    } catch(e){ console.error(e); tb.innerHTML = rowState(6, 'Gagal memuat data'); }
  }

  /* =============================== User ============================= */
  const userState = { page:1, perPage:10, q:'', onlyInactive:false };

  function bindUserControls(){
    $('#userPerPage').addEventListener('change', e => { userState.perPage = +e.target.value || 10; userState.page = 1; loadUsers(); });
    $('#userSearch').addEventListener('input',  e => { userState.q = e.target.value.trim(); userState.page = 1; loadUsers(); });
    $('#onlyInactive').addEventListener('change', e => { userState.onlyInactive = e.target.checked; userState.page = 1; loadUsers(); });
    $('#reloadUsers').addEventListener('click', () => loadUsers());
    $('#uPrev').addEventListener('click', () => { if (userState.page > 1){ userState.page--; loadUsers(); } });
    $('#uNext').addEventListener('click', () => { userState.page++; loadUsers(); });
    $('#exportUsers').addEventListener('click', () => { window.location.href = `${API}?action=exportUsers`; });
  }

  async function loadUsers(){
    const tb = $('#usersTable tbody');
    tb.innerHTML = rowLoading(7);
    try{
      const url = `${API}?action=listUsers&q=${encodeURIComponent(userState.q)}&page=${userState.page}`
                + `&per_page=${userState.perPage}&only_inactive=${userState.onlyInactive ? 1 : 0}`;
      const { rows, page, per_page, total } = await jget(url);

      tb.innerHTML = rows.length ? rows.map(r => `
        <tr>
          <td>${r.id_user}</td>
          <td>${esc(r.nama)}</td>
          <td>${esc(r.no_hp)}</td>
          <td>${esc(r.alamat || '-')}</td>
          <td>${r.status_verifikasi === 'terverifikasi'
                ? '<span class="badge badge-success">Terverifikasi</span>'
                : '<span class="badge badge-warning">Belum</span>'}</td>
          <td>${badgeYa(+r.active_90d)}</td>
          <td>
            <button class="btn btn-xs btn-outline-danger${+r.active_90d ? ' btn-terkunci' : ''}" data-del="${r.id_user}"
              data-aktif="${+r.active_90d ? 1 : 0}"
              ${+r.active_90d ? 'title="Tidak bisa hapus: masih aktif ≤90 hari"' : 'title="Hapus user"'}>
              <i class="fas fa-trash"></i>
            </button>
          </td>
        </tr>`).join('') : rowState(7, 'Belum ada data');

      const maxPage = Math.max(1, Math.ceil((total || 0) / (per_page || 10)));
      $('#uPageInfo').textContent = `Hal. ${page} dari ${maxPage} · ${total || 0} user`;
      $('#uPrev').disabled = page <= 1;
      $('#uNext').disabled = page >= maxPage;

      $$('#usersTable [data-del]').forEach(b => b.addEventListener('click', async () => {
        if (b.dataset.aktif !== '1' && !confirm('Hapus user ini?')) return;
        const fd = new FormData(); fd.append('id_user', b.dataset.del);
        const r = await jpost(`${API}?action=deleteUser`, fd);
        if (r.success){ toast('User dihapus'); loadStats(); loadUsers(); }
        else toast(r.error || 'Gagal hapus user', false);
      }));
    } catch(e){ console.error(e); tb.innerHTML = rowState(7, 'Gagal memuat data'); }
  }

  /* ======================= Monitoring Transaksi ===================== */
  const trxState = { page:1, perPage:20 };

  // Satu tempat penyusun parameter saringan, dipakai tabel maupun ekspor
  // CSV — supaya berkas yang diunduh persis sama dengan yang di layar.
  function trxParams(){
    const p = new URLSearchParams();
    const dari   = $('#trxDari').value;
    const sampai = $('#trxSampai').value;
    const adm    = $('#trxAdmin').value;
    const jns    = $('#trxJenis').value;
    const q      = $('#trxQ').value.trim();
    if (dari)   p.set('dari', dari);
    if (sampai) p.set('sampai', sampai);
    if (adm)    p.set('id_admin', adm);
    if (jns)    p.set('id_jenis', jns);
    if (q)      p.set('q', q);
    return p;
  }

  async function loadOpsiFilterTransaksi(){
    try{
      const [admins, jenis] = await Promise.all([
        jget(`${API}?action=adminOptions`),
        jget(`${API}?action=readSampah`),
      ]);
      $('#trxAdmin').innerHTML = '<option value="">Semua pengepul</option>'
        + admins.map(a => `<option value="${a.id_user}">${esc(a.nama)}</option>`).join('');
      $('#trxJenis').innerHTML = '<option value="">Semua jenis</option>'
        + jenis.map(j => `<option value="${j.id_jenis}">${esc(j.jenis)}</option>`).join('');
    } catch(e){ console.error(e); }
  }

  async function loadTransaksi(){
    const tb = $('#trxTable tbody');
    tb.innerHTML = rowLoading(10);
    try{
      const p = trxParams();
      p.set('page', trxState.page);
      p.set('per_page', trxState.perPage);
      const { rows, page, per_page, total, ringkas } = await jget(`${API}?action=listTransactions&${p}`);

      $('#trxStatN').textContent  = num(ringkas.n);
      $('#trxStatKg').textContent = kg(ringkas.kg);
      $('#trxStatRp').textContent = rp(ringkas.rp);

      tb.innerHTML = rows.length ? rows.map(t => `
        <tr>
          <td>${t.id_trans}</td>
          <td>${tgl(t.tanggal)}</td>
          <td>${esc(t.nasabah)}</td>
          <td>${esc(t.no_hp)}</td>
          <td>${esc(t.pengepul)}</td>
          <td>${esc(t.jenis)}</td>
          <td><span class="badge badge-light border">${esc(t.kategori)}</span></td>
          <td>${kg(t.jumlah_setoran)}</td>
          <td>${rp(t.harga_satuan)}</td>
          <td><strong>${rp(t.nominal)}</strong></td>
        </tr>`).join('') : rowState(10, 'Tidak ada transaksi pada saringan ini');

      const maxPage = Math.max(1, Math.ceil((total || 0) / (per_page || 20)));
      $('#trxPageInfo').textContent = `Hal. ${page} dari ${maxPage} · ${num(total)} transaksi`;
      $('#trxPrev').disabled = page <= 1;
      $('#trxNext').disabled = page >= maxPage;
    } catch(e){ console.error(e); tb.innerHTML = rowState(10, 'Gagal memuat transaksi'); }
  }

  function bindTransaksiControls(){
    $('#trxApply').addEventListener('click', () => { trxState.page = 1; loadTransaksi(); });
    $('#trxPerPage').addEventListener('change', e => { trxState.perPage = +e.target.value || 20; trxState.page = 1; loadTransaksi(); });
    $('#trxQ').addEventListener('keydown', e => { if (e.key === 'Enter'){ trxState.page = 1; loadTransaksi(); } });
    $('#trxPrev').addEventListener('click', () => { if (trxState.page > 1){ trxState.page--; loadTransaksi(); } });
    $('#trxNext').addEventListener('click', () => { trxState.page++; loadTransaksi(); });
    $('#trxReset').addEventListener('click', () => {
      $('#trxDari').value = ''; $('#trxSampai').value = '';
      $('#trxAdmin').value = ''; $('#trxJenis').value = ''; $('#trxQ').value = '';
      trxState.page = 1; loadTransaksi();
    });
  }

  /* ============================= Laporan ============================ */
  function lapParams(){
    const p = new URLSearchParams();
    if ($('#lapDari').value)   p.set('dari',   $('#lapDari').value);
    if ($('#lapSampai').value) p.set('sampai', $('#lapSampai').value);
    return p;
  }

  async function loadLaporan(){
    const p = lapParams().toString();
    const qs = p ? '&' + p : '';

    const tBulan = $('#lapBulananTable tbody');
    const tJenis = $('#lapJenisTable tbody');
    const tPeng  = $('#lapPengepulTable tbody');
    const tTab   = $('#lapTabunganTable tbody');
    tBulan.innerHTML = rowLoading(5);
    tJenis.innerHTML = rowLoading(5);
    tPeng.innerHTML  = rowLoading(7);
    tTab.innerHTML   = rowLoading(8);

    try{
      const [ringkas, bulanan, jenis, pengepul, tabungan] = await Promise.all([
        jget(`${API}?action=laporanRingkas${qs}`),
        jget(`${API}?action=laporanBulanan${qs}`),
        jget(`${API}?action=laporanJenis${qs}`),
        jget(`${API}?action=laporanPengepul${qs}`),
        jget(`${API}?action=laporanTabungan`),
      ]);

      $('#lapN').textContent     = num(ringkas.n_transaksi);
      $('#lapKg').textContent    = num(ringkas.total_kg);
      $('#lapRp').textContent    = rp(ringkas.total_rp);
      $('#lapSaldo').textContent = rp(ringkas.saldo_tersimpan);

      tBulan.innerHTML = bulanan.length ? bulanan.map(b => `
        <tr>
          <td><strong>${esc(b.bulan)}</strong></td>
          <td>${num(b.n_transaksi)}</td>
          <td>${kg(b.total_kg)}</td>
          <td>${rp(b.total_rp)}</td>
          <td>${num(b.n_nasabah)}</td>
        </tr>`).join('') : rowState(5, 'Belum ada data');

      tJenis.innerHTML = jenis.length ? jenis.map(j => `
        <tr>
          <td>${esc(j.jenis)}</td>
          <td><span class="badge badge-light border">${esc(j.kategori)}</span></td>
          <td>${num(j.n_transaksi)}</td>
          <td>${kg(j.total_kg)}</td>
          <td>${rp(j.total_rp)}</td>
        </tr>`).join('') : rowState(5, 'Belum ada data');

      tPeng.innerHTML = pengepul.length ? pengepul.map(p2 => `
        <tr>
          <td>${esc(p2.pengepul)}</td>
          <td>${esc(p2.no_hp)}</td>
          <td>${num(p2.n_transaksi)}</td>
          <td>${num(p2.n_nasabah)}</td>
          <td>${kg(p2.total_kg)}</td>
          <td>${rp(p2.total_rp)}</td>
          <td>${tgl(p2.transaksi_terakhir)}</td>
        </tr>`).join('') : rowState(7, 'Belum ada data');

      tTab.innerHTML = tabungan.length ? tabungan.map(t => `
        <tr>
          <td>${t.id_user}</td>
          <td>${esc(t.nama)}</td>
          <td>${esc(t.no_hp)}</td>
          <td><strong>${rp(t.saldo)}</strong></td>
          <td>${num(t.n_transaksi)}</td>
          <td>${kg(t.total_kg)}</td>
          <td>${rp(t.total_setoran)}</td>
          <td>${rp(t.total_ditarik)}</td>
        </tr>`).join('') : rowState(8, 'Belum ada data');

    } catch(e){
      console.error(e);
      tBulan.innerHTML = rowState(5, 'Gagal memuat laporan');
      tJenis.innerHTML = rowState(5, 'Gagal memuat laporan');
      tPeng.innerHTML  = rowState(7, 'Gagal memuat laporan');
      tTab.innerHTML   = rowState(8, 'Gagal memuat laporan');
    }
  }

  function bindLaporanControls(){
    $('#lapApply').addEventListener('click', loadLaporan);
    $('#lapReset').addEventListener('click', () => {
      $('#lapDari').value = ''; $('#lapSampai').value = '';
      loadLaporan();
    });
  }

  /* ========================= Peta & Titik =========================== */
  let map, markersLayer, markers = new Map(), pendingMarker = null;

  function initMap(){
    map = L.map('adminMap', { zoomControl:true }).setView([-7.8715, 110.1150], 14);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 20, attribution: '&copy; OpenStreetMap'
    }).addTo(map);
    markersLayer = L.layerGroup().addTo(map);

    map.on('click', e => {
      const { lat, lng } = e.latlng;
      $('#point_id').value  = '';
      $('#point_lat').value = lat.toFixed(7);
      $('#point_lng').value = lng.toFixed(7);
      if (pendingMarker) markersLayer.removeLayer(pendingMarker);
      pendingMarker = L.marker([lat, lng], { draggable:true }).addTo(markersLayer);
      pendingMarker.on('dragend', () => {
        const p = pendingMarker.getLatLng();
        $('#point_lat').value = p.lat.toFixed(7);
        $('#point_lng').value = p.lng.toFixed(7);
      });
      toast('Koordinat terisi dari klik peta');
    });

    $('#locateMe').addEventListener('click', () => map.locate({ setView:true, maxZoom:16 }));
    $('#fitAll').addEventListener('click', () => {
      const group = L.featureGroup([...markers.values()]);
      if (group.getLayers().length) map.fitBounds(group.getBounds().pad(0.2));
      else toast('Belum ada marker', false);
    });
    $('#applyFilter').addEventListener('click', () => loadPoints());
    $('#exportPoints').addEventListener('click', () => { window.location.href = `${API}?action=exportPoints`; });
    $('#resetPoint').addEventListener('click', () => {
      $('#pointForm').reset();
      $('#point_id').value = '';
      if (pendingMarker){ markersLayer.removeLayer(pendingMarker); pendingMarker = null; }
    });
    $('#savePoint').addEventListener('click', savePoint);
  }

  function readPointForm(){
    return {
      id:      $('#point_id').value.trim(),
      name:    $('#point_name').value.trim(),
      type:    $('#point_type').value,
      phone:   $('#point_phone').value.trim(),
      address: $('#point_address').value.trim(),
      lat:     $('#point_lat').value.trim(),
      lng:     $('#point_lng').value.trim(),
      active:  $('#point_active').checked ? 1 : 0,
    };
  }

  async function savePoint(){
    const d = readPointForm();
    if (!d.name || !d.lat || !d.lng) return toast('Nama, lat, lng wajib diisi', false);
    const fd = new FormData();
    for (const k of Object.keys(d)) if (k !== 'id') fd.append(k, d[k]);
    try{
      if (d.id){
        fd.append('id', d.id);
        const r = await jpost(`${API}?action=updatePoint`, fd);
        r.success ? (toast('Titik diperbarui'), loadPoints()) : toast(r.error || 'Gagal update titik', false);
      } else {
        const r = await jpost(`${API}?action=createPoint`, fd);
        r.success ? (toast('Titik ditambahkan'), $('#pointForm').reset(), loadPoints(), loadStats())
                  : toast(r.error || 'Gagal menambah titik', false);
      }
    } catch(e){ toast('Operasi titik gagal', false); }
  }

  async function loadPoints(){
    markersLayer.clearLayers(); markers.clear(); pendingMarker = null;
    const only = $('#fltActive').checked ? 1 : 0;
    const type = $('#fltType').value;
    const q    = $('#fltQ').value.trim();
    const url  = `${API}?action=getPoints&only_active=${only}&type=${encodeURIComponent(type)}&q=${encodeURIComponent(q)}`;

    const tb = $('#pointsTable tbody');
    tb.innerHTML = rowLoading(7);
    try{
      const rows = await jget(url);
      if (!rows.length){ tb.innerHTML = rowState(7, 'Tidak ada titik'); return; }

      tb.innerHTML = rows.map(r => `
        <tr>
          <td>${r.id}</td>
          <td>${esc(r.name)}</td>
          <td><span class="badge badge-light border">${esc(r.type)}</span></td>
          <td>${Number(r.lat).toFixed(6)}</td>
          <td>${Number(r.lng).toFixed(6)}</td>
          <td>${badgeYa(+r.active)}</td>
          <td>
            <button class="btn btn-xs btn-outline-primary" data-edit="${r.id}"><i class="fas fa-edit"></i> Edit</button>
            <button class="btn btn-xs btn-outline-danger" data-del="${r.id}"><i class="fas fa-trash"></i></button>
          </td>
        </tr>`).join('');

      rows.forEach(r => {
        const m = L.marker([r.lat, r.lng])
          .bindPopup(`<b>${esc(r.name)}</b><br>${esc(r.type)}<br>${esc(r.address || '')}`)
          .addTo(markersLayer);
        markers.set(r.id, m);
      });

      $$('#pointsTable [data-edit]').forEach(b => b.addEventListener('click', () => {
        const row = rows.find(x => +x.id === +b.dataset.edit);
        if (!row) return;
        $('#point_id').value      = row.id;
        $('#point_name').value    = row.name;
        $('#point_type').value    = row.type;
        $('#point_phone').value   = row.phone || '';
        $('#point_address').value = row.address || '';
        $('#point_lat').value     = Number(row.lat).toFixed(7);
        $('#point_lng').value     = Number(row.lng).toFixed(7);
        $('#point_active').checked = !!+row.active;
        map.setView([row.lat, row.lng], 17);
        const ex = markers.get(row.id); if (ex) ex.openPopup();
        toast('Form terisi dari tabel');
      }));

      $$('#pointsTable [data-del]').forEach(b => b.addEventListener('click', async () => {
        if (!confirm('Hapus titik ini?')) return;
        const fd = new FormData(); fd.append('id', b.dataset.del);
        const r = await jpost(`${API}?action=deletePoint`, fd);
        r.success ? (toast('Titik dihapus'), loadPoints(), loadStats()) : toast(r.error || 'Gagal hapus titik', false);
      }));
    } catch(e){ console.error(e); tb.innerHTML = rowState(7, 'Gagal memuat titik'); }
  }

  /* ====================== Penarikan (read-only) ===================== */
  const WD_LABEL = { pending:'Menunggu', disetujui:'Disetujui', ditolak:'Ditolak' };
  const WD_BADGE = { pending:'badge-warning', disetujui:'badge-success', ditolak:'badge-danger' };

  async function loadWithdrawalStats(){
    try{
      const s = await jget(`${API}?action=withdrawalStats`);
      const pending = s.pending ?? 0;
      $('#wdStatPending').textContent  = pending;
      $('#wdStatApproved').textContent = s.disetujui ?? 0;
      $('#wdStatTotal').textContent    = rp(s.total_disetujui);
      $('#ovWdPending').textContent    = pending;
      $('#navBadgeWd').textContent     = pending;
    } catch(e){ console.error(e); }
  }

  async function loadAllWithdrawals(){
    const tb = $('#withdrawalsTable tbody');
    const status = $('#wdFilterStatus')?.value || '';
    tb.innerHTML = rowLoading(8);
    try{
      const rows = await jget(`${API}?action=listAllWithdrawals&status=${encodeURIComponent(status)}`);
      tb.innerHTML = rows.length ? rows.map(w => `
        <tr>
          <td>${w.id_tarik}</td>
          <td>${esc(w.nama)}</td>
          <td>${esc(w.no_hp)}</td>
          <td>${rp(w.jumlah)}</td>
          <td><span class="badge ${WD_BADGE[w.status] || 'badge-secondary'}">${esc(WD_LABEL[w.status] || w.status)}</span></td>
          <td>${tgl(w.tanggal_pengajuan)}</td>
          <td>${esc(w.diproses_oleh || '-')}</td>
          <td>${esc(w.catatan || '-')}</td>
        </tr>`).join('') : rowState(8, 'Tidak ada data');
    } catch(e){ console.error(e); tb.innerHTML = rowState(8, 'Gagal memuat data'); }
  }

  function bindWithdrawalControls(){
    $('#wdFilterStatus')?.addEventListener('change', loadAllWithdrawals);
    $('#reloadWithdrawals')?.addEventListener('click', loadAllWithdrawals);
  }

  /* =================== Jenis Sampah & Kategori ====================== */
  // Satu fungsi mengisi DUA tempat: dropdown di form jenis sampah, dan
  // tabel kategori di panel yang sama.
  async function loadKategori(){
    const sel = $('#sampah_kategori');
    const tb  = $('#katTable tbody');
    tb.innerHTML = rowLoading(4);
    try {
      const rows = await jget(`${API}?action=readKategori`);

      const terpilih = sel.value;
      sel.innerHTML = rows.map(r => `<option value="${r.id_kategori}">${esc(r.kategori)}</option>`).join('');
      if (terpilih) sel.value = terpilih;

      tb.innerHTML = rows.length ? rows.map(r => `
        <tr>
          <td>${r.id_kategori}</td>
          <td>${esc(r.kategori)}</td>
          <td><span class="badge badge-light border">${r.jumlah_jenis} jenis</span></td>
          <td>
            <button class="btn btn-xs btn-outline-primary" data-kat-edit="${r.id_kategori}"><i class="fas fa-edit"></i></button>
            <button class="btn btn-xs btn-outline-danger" data-kat-del="${r.id_kategori}"
              ${+r.jumlah_jenis > 0 ? 'disabled title="Masih dipakai jenis sampah"' : 'title="Hapus kategori"'}>
              <i class="fas fa-trash"></i>
            </button>
          </td>
        </tr>`).join('') : rowState(4, 'Belum ada kategori');

      $$('#katTable [data-kat-edit]').forEach(b => b.addEventListener('click', () => {
        const row = rows.find(x => +x.id_kategori === +b.dataset.katEdit);
        if (!row) return;
        $('#kat_id').value   = row.id_kategori;
        $('#kat_nama').value = row.kategori;
        $('#kat_nama').focus();
      }));

      $$('#katTable [data-kat-del]').forEach(b => b.addEventListener('click', async () => {
        if (b.disabled) return;
        if (!confirm('Hapus kategori ini?')) return;
        const fd = new FormData(); fd.append('id_kategori', b.dataset.katDel);
        const r = await jpost(`${API}?action=deleteKategori`, fd);
        if (r.success){ toast('Kategori dihapus'); loadKategori(); }
        else toast(r.error || 'Gagal hapus kategori', false);
      }));
    } catch(e){
      console.error(e);
      sel.innerHTML = '<option value="">[Gagal memuat kategori]</option>';
      tb.innerHTML = rowState(4, 'Gagal memuat kategori');
    }
  }

  function bindKategoriControls(){
    $('#katForm').addEventListener('submit', async ev => {
      ev.preventDefault();
      const nama = $('#kat_nama').value.trim();
      if (!nama) return toast('Nama kategori wajib diisi', false);
      const id = $('#kat_id').value.trim();
      const fd = new FormData();
      fd.append('kategori', nama);
      if (id) fd.append('id_kategori', id);

      const r = await jpost(`${API}?action=${id ? 'updateKategori' : 'createKategori'}`, fd);
      if (r.success){
        toast(id ? 'Kategori diperbarui' : 'Kategori ditambahkan');
        $('#kat_id').value = ''; $('#kat_nama').value = '';
        loadKategori();
      } else toast(r.error || 'Gagal menyimpan kategori', false);
    });

    $('#katReset').addEventListener('click', () => {
      $('#kat_id').value = ''; $('#kat_nama').value = '';
    });
  }

  async function loadSampah(){
    const tb = $('#sampahTable tbody');
    tb.innerHTML = rowLoading(5);
    try {
      const rows = await jget(`${API}?action=readSampah`);
      if (!rows.length){ tb.innerHTML = rowState(5, 'Belum ada data'); return; }

      tb.innerHTML = rows.map(r => `
        <tr>
          <td>${r.id_jenis}</td>
          <td>${esc(r.jenis)}</td>
          <td><span class="badge badge-light border">${esc(r.kategori || '-')}</span></td>
          <td>${rp(r.harga)}</td>
          <td>
            <button class="btn btn-xs btn-outline-primary" data-edit="${r.id_jenis}"><i class="fas fa-edit"></i> Edit</button>
            <button class="btn btn-xs btn-outline-danger" data-del="${r.id_jenis}"><i class="fas fa-trash"></i></button>
          </td>
        </tr>`).join('');

      $$('#sampahTable [data-edit]').forEach(b => b.addEventListener('click', () => {
        const row = rows.find(x => +x.id_jenis === +b.dataset.edit);
        if (!row) return;
        $('#sampah_id').value       = row.id_jenis;
        $('#sampah_jenis').value    = row.jenis;
        $('#sampah_harga').value    = row.harga;
        $('#sampah_kategori').value = row.id_kategori;
        toast('Form jenis sampah terisi (mode edit)');
      }));

      $$('#sampahTable [data-del]').forEach(b => b.addEventListener('click', async () => {
        if (!confirm('Hapus jenis sampah ini?')) return;
        const fd = new FormData(); fd.append('id_jenis', b.dataset.del);
        const r = await jpost(`${API}?action=deleteSampah`, fd);
        if (r.success){ toast('Jenis dihapus'); loadSampah(); loadKategori(); }
        else toast(r.error || 'Gagal hapus jenis', false);
      }));
    } catch(e){ console.error(e); tb.innerHTML = rowState(5, 'Gagal memuat data'); }
  }

  function bindSampahControls(){
    $('#sampahForm')?.addEventListener('submit', async ev => {
      ev.preventDefault();
      const jenis = $('#sampah_jenis').value.trim();
      const harga = parseInt($('#sampah_harga').value, 10) || 0;
      const kat   = parseInt($('#sampah_kategori').value, 10) || 0;
      if (!jenis || harga <= 0 || kat <= 0) return toast('Jenis, harga & kategori wajib diisi', false);

      const id = $('#sampah_id').value.trim();
      const fd = new FormData();
      fd.append('jenis', jenis); fd.append('harga', harga); fd.append('id_kategori', kat);
      if (id) fd.append('id_jenis', id);

      const r = await jpost(`${API}?action=${id ? 'updateSampah' : 'createSampah'}`, fd);
      if (r.success){
        toast(id ? 'Jenis diperbarui' : 'Jenis ditambahkan');
        $('#sampahForm').reset(); $('#sampah_id').value = '';
        loadSampah(); loadKategori();
        // Perubahan harga mungkin baru saja tercatat — segarkan riwayatnya.
        loadRiwayatHarga();
      } else toast(r.error || 'Gagal menyimpan jenis sampah', false);
    });

    $('#sampahReset')?.addEventListener('click', () => { $('#sampah_id').value = ''; });
  }

  /* ========================= Riwayat Harga ========================== */
  async function loadRiwayatHarga(){
    const tb = $('#rhTable tbody');
    tb.innerHTML = rowLoading(6);
    try{
      const rows = await jget(`${API}?action=listRiwayatHarga`);
      tb.innerHTML = rows.length ? rows.map(r => {
        const baru  = +r.harga_lama === 0;      // jenis baru, bukan kenaikan harga
        const naik = +r.selisih > 0;
        const warna = naik ? 'text-success' : 'text-danger';
        const panah = naik ? 'fa-arrow-up' : 'fa-arrow-down';
        return `
        <tr>
          <td>${esc(r.jenis)}</td>
          <td>${baru ? '<span class="badge badge-info">Jenis baru</span>' : rp(r.harga_lama)}</td>
          <td><strong>${rp(r.harga_baru)}</strong></td>
          <td class="${baru ? 'text-muted' : warna}">${baru ? '-' : `<i class="fas ${panah} mr-1"></i>${rp(Math.abs(r.selisih))}`}</td>
          <td>${esc(r.diubah_oleh)}</td>
          <td>${tgl(r.tanggal)}</td>
        </tr>`; }).join('')
        : rowState(6, 'Belum ada perubahan harga yang tercatat');
    } catch(e){ console.error(e); tb.innerHTML = rowState(6, 'Gagal memuat riwayat harga'); }
  }

  /* ============================== Ekspor ============================ */
  function bindExport(){
    // Ekspor biasa: seluruh periode, tanpa saringan.
    $$('[data-export]').forEach(b => b.addEventListener('click', () => {
      window.location.href = `${API}?action=${b.dataset.export}`;
    }));
    // Ekspor mengikuti saringan yang sedang aktif di panel Transaksi.
    $$('[data-export-trx]').forEach(b => b.addEventListener('click', () => {
      window.location.href = `${API}?action=${b.dataset.exportTrx}&${trxParams()}`;
    }));
    // Ekspor mengikuti rentang tanggal di panel Laporan.
    $$('[data-export-lap]').forEach(b => b.addEventListener('click', () => {
      window.location.href = `${API}?action=${b.dataset.exportLap}&${lapParams()}`;
    }));
  }

  /* =============================== Init ============================= */
  function bindGlobal(){
    $('#btnRefreshAll')?.addEventListener('click', async ev => {
      ev.preventDefault();
      const icon = ev.currentTarget.querySelector('i');
      icon?.classList.add('fa-spin');
      await refreshAll();
      icon?.classList.remove('fa-spin');
      toast('Data dimuat ulang');
    });
  }

  async function refreshAll(){
    const tugas = [
      loadStats(), loadAdmins(), loadUsers(), loadPoints(),
      loadKategori(), loadSampah(), loadRiwayatHarga(),
      loadWithdrawalStats(), loadAllWithdrawals(),
    ];
    if (sudahDimuat.transaksi) tugas.push(loadTransaksi());
    if (sudahDimuat.laporan)   tugas.push(loadLaporan());
    await Promise.all(tugas);
  }

  document.addEventListener('DOMContentLoaded', async () => {
    bindNav();
    bindGlobal();
    bindAdminControls();
    bindUserControls();
    bindTransaksiControls();
    bindLaporanControls();
    bindWithdrawalControls();
    bindKategoriControls();
    bindSampahControls();
    bindExport();
    initMap();

    await refreshAll();
  });
})();
