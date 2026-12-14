/* ================================
   admin.js — Data logic / API
================================== */

// Elements
const transaksiForm  = document.getElementById('transaksiForm');
const transaksiTbody = document.querySelector('#riwayat tbody');
const jenisSelect    = document.getElementById('jenis');
const elJumlah       = document.getElementById('jumlah');
const elHarga        = document.getElementById('hargaPerKg');
const elTotal        = document.getElementById('totalNominal');

const userForm  = document.getElementById('userForm');
const userTbody = document.querySelector('#userTable tbody');
let   userRows  = [];   // baris nasabah yang sedang tampil, dipakai form verifikasi

const sampahForm     = document.getElementById('sampahForm');
const sampahTbody    = document.querySelector('#sampahTable tbody');
const kategoriSelect = document.getElementById('sampah_kategori');

let jenisList = [];      // {id, name, harga, catId}
let kategoriList = [];   // {id, name}

// Helpers
const IDR = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR' });

/* Berat desimal (masukan UAT 12 Des 2026). Aturannya sama dengan berat.php:
   berat diolah dalam perseratus kg, nilai rupiah dibulatkan ke rupiah
   terdekat, sehingga angka di layar sama dengan yang disimpan server. */
function beratPerseratus(teks){
  const s = String(teks ?? '').trim().replace(',', '.');
  const m = /^(\d{1,8})(?:\.(\d{1,2}))?$/.exec(s);
  if (!m) return null;
  const v = Number(m[1]) * 100 + Number((m[2] || '').padEnd(2, '0'));
  return v > 0 ? v : null;
}
const nilaiSetoran = (b100, harga) => Math.floor((b100 * harga + 50) / 100);
const fmtKg = v => Number(v || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 });
const fmtDateTime = (s) => {
  if (!s) return '';
  try { const d = new Date(s.replace(' ', 'T')); return isNaN(d.getTime()) ? String(s) : d.toLocaleString('id-ID'); }
  catch { return String(s); }
};

/* ==== Fetch helper: baca body SEKALI, lalu parse JSON ==== */
async function api(url, opts = {}) {
  const r = await fetch(url, { credentials: 'same-origin', ...opts });
  if (r.status === 401 || r.status === 403) {
    alert('Sesi berakhir/unauthorized.');
    try { location.href = 'login.php'; } catch {}
    throw new Error('Unauthorized');
  }
  const txt = await r.text(); // baca sekali
  let data = null;
  try { data = JSON.parse(txt); } catch { /* bukan JSON, ditangani di bawah */ }

  /* Muatan JSON ikut ditempelkan ke objek Error (err.data). Sebelumnya hanya
     pesannya yang terbawa, sehingga keterangan tambahan dari server — misalnya
     kode "perlu_verifikasi" beserta identitas nasabahnya — hilang begitu saja.
     Pemanggil lama yang cuma membaca err.message tetap berjalan seperti semula. */
  const lempar = (pesan) => { const e = new Error(pesan); e.data = data; throw e; };

  if (!r.ok) lempar((data && data.error) || txt || `HTTP ${r.status}`);
  if (data === null) throw new Error(txt || 'Respon bukan JSON');
  if (typeof data === 'object' && data.error) lempar(data.error);
  return data;
}
function escapeHtml(str){
  return (str===null||str===undefined) ? '' :
    String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;')
               .replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

// =================== Kalkulasi langsung ===================
function getHargaTerpilih() {
  const opt = jenisSelect?.selectedOptions?.[0];
  if (opt && opt.dataset.harga) return Number(opt.dataset.harga) || 0;
  const id = Number(jenisSelect?.value || 0);
  const f = jenisList.find(x => x.id === id);
  return f ? Number(f.harga) || 0 : 0;
}
function updateCalc() {
  if (!elHarga || !elTotal) return;
  const harga = getHargaTerpilih();
  const b100  = beratPerseratus(elJumlah?.value);
  elHarga.textContent = IDR.format(harga || 0);
  elTotal.textContent = IDR.format((harga > 0 && b100) ? nilaiSetoran(b100, harga) : 0);
}
jenisSelect?.addEventListener('change', updateCalc);
elJumlah?.addEventListener('input', updateCalc);

// =================== Kategori ===================
async function loadKategori() {
  try {
    const data = await api('admin.php?action=readKategori');
    if (!Array.isArray(data)) return console.error('readKategori unexpected', data);

    kategoriList = data.map(k => ({ id:Number(k.id_kategori), name:(k.kategori ?? k.nama_kategori ?? '').toString() }));

    if (kategoriSelect) {
      kategoriSelect.innerHTML = '<option value="">-- Pilih Kategori --</option>';
      kategoriList.forEach(k => {
        const opt = document.createElement('option');
        opt.value = String(k.id);
        opt.textContent = k.name;
        kategoriSelect.appendChild(opt);
      });
    }
  } catch (err) { console.error('LoadKategori error:', err); }
}

// =================== Jenis Sampah ===================
function renderJenisDropdown(list){
  if (!jenisSelect) return;
  jenisSelect.innerHTML = '<option value="">-- Pilih Jenis Sampah --</option>';
  list.forEach(j => {
    const opt = document.createElement('option');
    opt.value = String(j.id);
    opt.textContent = `${j.name} (${IDR.format(j.harga)}/kg)`;
    opt.dataset.harga = String(j.harga);
    jenisSelect.appendChild(opt);
  });
}

async function loadSampah() {
  try {
    const data = await api('admin.php?action=readSampah');
    if (!Array.isArray(data)) return console.error('readSampah unexpected', data);

    jenisList = data.map(r => ({
      id: Number(r.id_jenis),
      name: (r.nama_jenis ?? r.jenis ?? r.nama ?? '').toString(),
      harga: Number(r.harga) || 0,
      catId: r.id_kategori ? Number(r.id_kategori) : null
    }));

    renderJenisDropdown(jenisList);
    updateCalc();

    // Isi juga penyaring jenis pada riwayat transaksi, sambil menjaga
    // pilihan yang sedang aktif agar tidak ikut ter-reset.
    const filterJenis = document.getElementById('trxJenisFilter');
    if (filterJenis) {
      const terpilih = filterJenis.value;
      filterJenis.innerHTML = '<option value="">Semua jenis</option>'
        + jenisList.map(j => `<option value="${j.id}">${escapeHtml(j.name)}</option>`).join('');
      if (terpilih) filterJenis.value = terpilih;
    }

    if (sampahTbody) {
      sampahTbody.innerHTML = '';
      jenisList.forEach(j => {
        sampahTbody.insertAdjacentHTML('beforeend', `
          <tr>
            <td>${escapeHtml(String(j.id))}</td>
            <td>${escapeHtml(j.name)}</td>
            <td>${escapeHtml(IDR.format(j.harga))}</td>
            <td>
              <button class="btn sm" onclick="editJenis(${j.id})">Edit</button>
              <button class="btn danger sm" onclick="deleteJenis(${j.id})">Hapus</button>
            </td>
          </tr>
        `);
      });
    }
  } catch (err) { console.error('LoadSampah error:', err); }
}

// =================== Statistik ringkas ===================
async function loadStats() {
  const set = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
  try {
    const s = await api('admin.php?action=stats');
    const n = (x) => Number(x || 0).toLocaleString('id-ID');

    set('stHariIniN',   n(s.hari_ini.n));
    set('stHariIniSub', `${n(s.hari_ini.kg)} kg · ${IDR.format(s.hari_ini.rp)}`);
    set('stTotalKg',    `${n(s.semua.kg)} kg`);
    set('stTotalSub',   `${n(s.semua.n)} transaksi · ${IDR.format(s.semua.rp)}`);
    set('stSayaN',      n(s.saya.n));
    set('stSayaSub',    `${n(s.saya.kg)} kg · ${IDR.format(s.saya.rp)}`);
    set('stNasabah',    n(s.n_nasabah));
    set('stWdPending',  n(s.wd_pending));
    set('stBelumVerif', n(s.belum_verifikasi));
  } catch (err) { console.error('LoadStats error:', err); }
}

// =================== Transaksi ===================
let trxRows = [];   // baris riwayat yang sedang tampil, dipakai form Edit

// Menyusun parameter penyaring riwayat dari kontrol di layar.
function trxFilterParams() {
  const p = new URLSearchParams();
  const periode = document.getElementById('trxPeriode')?.value || 'semua';
  const jenis   = document.getElementById('trxJenisFilter')?.value || '';
  const cari    = (document.getElementById('trxSearch')?.value || '').trim();

  if (periode === 'custom') {
    const dari   = document.getElementById('trxDari')?.value || '';
    const sampai = document.getElementById('trxSampai')?.value || '';
    if (dari)   p.set('dari', dari);
    if (sampai) p.set('sampai', sampai);
  } else if (periode !== 'semua') {
    p.set('periode', periode);
  }
  if (jenis) p.set('id_jenis', jenis);
  if (cari)  p.set('q', cari);
  return p;
}

async function loadData() {
  if (!transaksiTbody) return;
  try {
    const data = await api(`admin.php?action=read&${trxFilterParams()}`);
    if (!Array.isArray(data)) return console.error('read(transactions) unexpected', data);
    trxRows = data;

    transaksiTbody.innerHTML = '';
    if (!data.length) {
      transaksiTbody.innerHTML = `<tr><td colspan="9" style="text-align:center;padding:22px;color:var(--muted)">Tidak ada transaksi pada penyaring ini</td></tr>`;
    }

    let totalKg = 0, totalRp = 0;
    data.forEach(row => {
      const displayJenis = (row.jenis_sampah ?? row.jenis ?? '').toString();
      totalKg += Number(row.jumlah_setoran || 0);
      totalRp += Number(row.nominal || 0);

      transaksiTbody.insertAdjacentHTML('beforeend', `
        <tr>
          <td>${escapeHtml(String(row.id_trans ?? ''))}</td>
          <td>${escapeHtml(row.nama ?? '')}</td>
          <td>${escapeHtml(displayJenis)}</td>
          <td class="num">${escapeHtml(fmtKg(row.jumlah_setoran))}</td>
          <td class="num">${escapeHtml(IDR.format(row.harga || 0))}</td>
          <td class="num"><strong>${escapeHtml(IDR.format(row.nominal || 0))}</strong></td>
          <td class="hide-mobile">${escapeHtml(row.dicatat_oleh ?? '-')}</td>
          <td>${escapeHtml(fmtDateTime(row.tanggal))}</td>
          <td class="hide-mobile">
            <button class="btn sm" onclick="editData(${Number(row.id_trans)})">Edit</button>
            <button class="btn danger sm" onclick="deleteData(${Number(row.id_trans)})">Hapus</button>
          </td>
        </tr>
      `);
    });

    const elCount = document.getElementById('trxCount');
    const elSum   = document.getElementById('trxSum');
    if (elCount) elCount.textContent = `${data.length.toLocaleString('id-ID')} transaksi`;
    if (elSum)   elSum.textContent = data.length
      ? `Total: ${fmtKg(totalKg)} kg · ${IDR.format(totalRp)}`
      : '';
  } catch (err) { console.error('LoadData error:', err); alert('Gagal memuat transaksi: '+err.message); }
}

// Penyaring riwayat transaksi
(function(){
  const periode  = document.getElementById('trxPeriode');
  const rangeBox = document.getElementById('trxDateRange');
  const jenisF   = document.getElementById('trxJenisFilter');
  const cari     = document.getElementById('trxSearch');
  const clearBtn = document.getElementById('trxClearSearch');
  const reload   = document.getElementById('trxReload');
  const applyDt  = document.getElementById('trxApplyDate');
  if (!periode) return;

  periode.addEventListener('change', () => {
    const custom = periode.value === 'custom';
    if (rangeBox) rangeBox.hidden = !custom;
    // Rentang khusus baru dimuat setelah tombol Terapkan ditekan,
    // supaya tidak memanggil server saat tanggal masih setengah terisi.
    if (!custom) loadData();
  });

  applyDt?.addEventListener('click', loadData);
  jenisF?.addEventListener('change', loadData);
  reload?.addEventListener('click', loadData);

  // Pencarian ditunda sejenak agar tidak memanggil server tiap ketikan.
  let jeda;
  cari?.addEventListener('input', () => { clearTimeout(jeda); jeda = setTimeout(loadData, 350); });
  clearBtn?.addEventListener('click', () => { if (cari){ cari.value = ''; loadData(); } });
})();

// submit transaksi
if (transaksiForm) {
  transaksiForm.addEventListener('submit', async e => {
    e.preventDefault();
    const nama   = (document.getElementById('nama')?.value || '').trim();
    const idJenis= (document.getElementById('jenis')?.value || '').trim();
    const jumlah = (document.getElementById('jumlah')?.value || '').trim();

    if (!nama || !idJenis || Number(idJenis) <= 0 || !jumlah) {
      alert('Nama, jenis, dan berat harus diisi dengan benar.');
      return;
    }
    if (beratPerseratus(jumlah) === null) {
      alert('Berat harus lebih dari 0 dan paling banyak dua angka di belakang koma, misalnya 2,5.');
      return;
    }

    const formData = new FormData();
    formData.append('nama', nama);
    formData.append('id_jenis', idJenis);
    formData.append('jumlah', jumlah);

    try {
      const res = await api('admin.php?action=create', { method:'POST', body:formData });
      if (res?.success) {
        const harga = getHargaTerpilih();
        const total = nilaiSetoran(beratPerseratus(jumlah), harga || 0);
        alert(`Transaksi tersimpan.\n\nRincian:\nHarga/kg: ${IDR.format(harga)}\nBerat: ${fmtKg(beratPerseratus(jumlah) / 100)} kg\nTotal: ${IDR.format(total)}`);
        transaksiForm.reset();
        updateCalc();
        await Promise.all([loadData(), loadStats()]);
      } else {
        alert(res?.error || 'Gagal menambah transaksi');
      }
    } catch (err) {
      /* Server menolak setoran karena nasabahnya belum diverifikasi. Daripada
         sekadar menampilkan pesan, formulir verifikasinya langsung dibuka dan
         terisi — petugas tinggal melengkapi alamat lalu mengulang setoran. */
      if (err.data && err.data.kode === 'perlu_verifikasi') {
        alert(err.data.error);
        bukaModalVerifikasi({
          id_user: err.data.id_user,
          nama:    err.data.nama,
          no_hp:   err.data.no_hp,
          alamat:  err.data.alamat || ''
        });
        return;
      }
      alert('Kesalahan saat menyimpan transaksi: '+err.message);
    }
  });

  transaksiForm.addEventListener('reset', () => setTimeout(updateCalc, 0));
}

// edit transaksi — membuka modal berisi dropdown jenis dan input jumlah.
// Sebelumnya memakai dua prompt() berantai yang mengharuskan admin
// mengetik nomor ID jenis sampah; salah ketik di sana langsung mengubah
// saldo nasabah.
window.editData = function(idTrans){
  const row = trxRows.find(r => Number(r.id_trans) === Number(idTrans));
  if (!row) return alert('Transaksi tidak ditemukan. Coba muat ulang riwayat.');
  bukaModalTransaksi(row);
};

let bukaModalTransaksi = () => alert('Form edit belum siap.');

(function(){
  const modal = document.getElementById('trxModal');
  if (!modal) return;

  const form   = document.getElementById('trxEditForm');
  const selJ   = document.getElementById('trx_jenis');
  const inJml  = document.getElementById('trx_jumlah');
  const elId   = document.getElementById('trx_id');
  const elIdTx = document.getElementById('trxEditId');
  const elNama = document.getElementById('trxEditNama');
  const elLama = document.getElementById('trxNilaiLama');
  const elBaru = document.getElementById('trxNilaiBaru');
  const elSel  = document.getElementById('trxSelisih');
  const cancel = document.getElementById('trxCancel');
  const back   = document.getElementById('trxBackdrop');

  let aktif = null;   // baris transaksi yang sedang diedit

  function isiDropdown(){
    selJ.innerHTML = jenisList.map(j =>
      `<option value="${j.id}">${escapeHtml(j.name)} (${IDR.format(j.harga)}/kg)</option>`
    ).join('');
  }

  // Mengikuti aturan yang sama dengan server: jenis tidak diganti -> pakai
  // harga yang terkunci di transaksi; jenis diganti -> pakai harga berlaku.
  function hargaDipakai(){
    if (!aktif) return 0;
    const idBaru = Number(selJ.value || 0);
    if (idBaru === Number(aktif.id_jenis)) return Number(aktif.harga || 0);
    const j = jenisList.find(x => x.id === idBaru);
    return j ? Number(j.harga) : 0;
  }

  function hitung(){
    if (!aktif) return;
    const lama = Number(aktif.nominal || 0);
    const b100 = beratPerseratus(inJml.value);
    const baru = b100 ? nilaiSetoran(b100, hargaDipakai()) : 0;
    elLama.textContent = IDR.format(lama);
    elBaru.textContent = IDR.format(baru);
    const d = baru - lama;
    elSel.textContent = (d > 0 ? '+ ' : d < 0 ? '− ' : '') + IDR.format(Math.abs(d));
    elSel.style.color = d === 0 ? '' : (d > 0 ? 'var(--brand-2)' : 'var(--danger)');
  }

  const show = () => { modal.classList.add('open'); modal.setAttribute('aria-hidden','false'); };
  const hide = () => { modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); aktif = null; };

  bukaModalTransaksi = function(row){
    aktif = row;
    isiDropdown();
    elId.value         = row.id_trans;
    elIdTx.textContent = `#${row.id_trans}`;
    elNama.textContent = row.nama ?? '-';
    selJ.value         = String(row.id_jenis ?? '');
    inJml.value        = row.jumlah_setoran != null ? String(Number(row.jumlah_setoran)) : '';
    hitung();
    show();
    inJml.focus();
  };

  selJ.addEventListener('change', hitung);
  inJml.addEventListener('input', hitung);
  cancel?.addEventListener('click', hide);
  back?.addEventListener('click', hide);
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && modal.classList.contains('open')) hide();
  });

  form.addEventListener('submit', async e => {
    e.preventDefault();
    const b100 = beratPerseratus(inJml.value);
    if (b100 === null) return alert('Berat harus lebih dari 0 dan paling banyak dua angka di belakang koma, misalnya 2,5.');
    const jml = (b100 / 100).toFixed(2);
    const idJ = Number(selJ.value || 0);
    if (!idJ) return alert('Pilih jenis sampah terlebih dahulu.');

    const fd = new FormData();
    fd.append('id', String(elId.value));
    fd.append('id_jenis', String(idJ));
    fd.append('jumlah', String(jml));
    try {
      const res = await api('admin.php?action=update', { method:'POST', body:fd });
      if (res?.success){ hide(); await Promise.all([loadData(), loadStats()]); }
      else alert(res?.error || 'Gagal update transaksi');
    } catch (err) { alert('Kesalahan saat update: ' + err.message); }
  });
})();

// hapus transaksi
window.deleteData = async function(id){
  if (!confirm('Yakin ingin menghapus transaksi ini?\n\nSaldo nasabah akan dikurangi sebesar nilai transaksi tersebut.')) return;
  const fd = new FormData(); fd.append('id', String(id));
  try {
    const res = await api('admin.php?action=delete', { method:'POST', body:fd });
    if (res?.success) await Promise.all([loadData(), loadStats()]);
    else alert(res?.error || 'Gagal menghapus transaksi');
  } catch (err) { alert('Kesalahan saat menghapus transaksi: '+err.message); }
};

// =================== User (read-only list + create) ===================
/* ==== Saran nama dan status nasabah pada formulir Catat Setoran ====
   Datalist diisi dari daftar nasabah yang sama dengan tabel menu Nasabah.
   Begitu nama yang dipilih cocok, statusnya langsung ditampilkan: nasabah
   yang belum terverifikasi dapat diverifikasi di tempat, sebelum setoran
   disimpan. Server tetap menolak setoran untuk nasabah yang belum
   terverifikasi; pemeriksaan di sini hanya mempercepat kerja petugas. */
function isiSaranNasabah(rows){
  const dl = document.getElementById('nasabahList');
  if (dl) {
    dl.innerHTML = rows.map(r => {
      const ket = [r.no_hp, r.alamat].filter(Boolean).join(' · ');
      return `<option value="${escapeHtml(r.nama)}" label="${escapeHtml(ket)}"></option>`;
    }).join('');
  }
  perbaruiStatusNama();
}
function cariNasabah(nama){
  const kunci = (nama || '').trim().toLowerCase();   // kolom nama di MySQL tidak peka huruf besar
  return kunci ? (userRows || []).find(r => String(r.nama).trim().toLowerCase() === kunci) : null;
}
function perbaruiStatusNama(){
  const input = document.getElementById('nama');
  const box   = document.getElementById('namaStatus');
  if (!input || !box) return;
  const isi = input.value.trim();
  const row = isi ? cariNasabah(isi) : null;
  /* Gambar ulang hanya bila keadaannya berubah. Saat tombol Verifikasi
     diklik, kolom nama kehilangan fokus dan memicu event "change"; tanpa
     pemeriksaan ini tombolnya diganti sebelum klik selesai. */
  const kunci = !isi ? '' : (row ? `${row.id_user}:${row.status_verifikasi}` : 'tidak-cocok');
  if (box.dataset.kunci === kunci) return;
  box.dataset.kunci = kunci;
  if (!isi) { box.hidden = true; box.innerHTML = ''; return; }
  box.hidden = false;
  if (!row) {
    box.innerHTML = '<div class="alert alert-light border py-2 mb-0 small">Nama belum cocok dengan daftar nasabah. Pilih dari saran, atau daftarkan warga lewat menu Nasabah.</div>';
  } else if (row.status_verifikasi !== 'terverifikasi') {
    box.innerHTML = `
      <div class="alert alert-warning py-2 mb-0 d-flex align-items-center justify-content-between flex-wrap" style="gap:.5rem">
        <span class="small"><strong>Nasabah belum terverifikasi.</strong> Cocokkan identitas dan lengkapi alamatnya sebelum setoran dicatat.</span>
        <button type="button" class="btn sm" id="btnVerifNama">Verifikasi</button>
      </div>`;
    document.getElementById('btnVerifNama').addEventListener('click', () => bukaModalVerifikasi({
      id_user: row.id_user, nama: row.nama, no_hp: row.no_hp, alamat: row.alamat || ''
    }));
  } else {
    box.innerHTML = `<div class="small text-success"><i class="fas fa-check-circle mr-1"></i>Terverifikasi · ${escapeHtml(row.no_hp || '-')}${row.alamat ? ' · ' + escapeHtml(row.alamat) : ''}</div>`;
  }
}
(function(){
  const input = document.getElementById('nama');
  if (!input) return;
  input.addEventListener('input',  perbaruiStatusNama);
  input.addEventListener('change', perbaruiStatusNama);
  if (transaksiForm) transaksiForm.addEventListener('reset', () => setTimeout(perbaruiStatusNama, 0));
})();

async function loadUser() {
  if (!userTbody) return;
  try {
    const data = await api('admin.php?action=readUser');
    if (!Array.isArray(data)) return console.error('readUser unexpected', data);

    userTbody.innerHTML = '';
    data.forEach(row => {
      // Kolom Role WAJIB tetap di indeks ke-5: admin.ui.js menyaring
      // tabel ini berdasarkan posisi kolom tersebut.
      const sudah = row.status_verifikasi === 'terverifikasi';
      const status = sudah
        ? `<span class="status-pill disetujui" title="Diverifikasi oleh ${escapeHtml(row.diverifikasi_oleh ?? '-')}">Terverifikasi</span>`
        : '<span class="status-pill pending">Belum</span>';
      const aksi = sudah
        ? '<span class="muted" style="font-size:12px">—</span>'
        : `<button class="btn sm" onclick="verifikasiNasabah(${Number(row.id_user)})">Verifikasi</button>`;

      userTbody.insertAdjacentHTML('beforeend', `
        <tr>
          <td>${escapeHtml(String(row.id_user))}</td>
          <td>${escapeHtml(row.nama)}</td>
          <td>${escapeHtml(row.no_hp)}</td>
          <td>${escapeHtml(row.alamat ?? '')}</td>
          <td>${escapeHtml(row.role)}</td>
          <td>${status}</td>
          <td>${aksi}</td>
        </tr>
      `);
    });
    userRows = data;
    isiSaranNasabah(data);

    if (typeof window.applyUserFilters === 'function') window.applyUserFilters();
  } catch (err) { console.error('LoadUser error:', err); }
}

if (userForm) {
  userForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const nama = document.getElementById('user_nama').value.trim();
    const hp   = document.getElementById('user_hp').value.trim();
    const al   = document.getElementById('user_alamat').value.trim();
    if (!nama || !hp) return alert('Nama dan No HP wajib diisi.');

    const fd = new FormData();
    fd.append('nama', nama);
    fd.append('no_hp', hp);
    fd.append('alamat', al);
    try {
      const res = await api('admin.php?action=createUser', { method:'POST', body:fd });
      if (res?.success) {
        userForm.reset();
        await loadUser();
        alert('User berhasil ditambahkan (role: user).');
      } else alert(res?.error || 'Gagal menambah user.');
    } catch (err) { alert('Kesalahan jaringan: ' + err.message); }
  });
}

// =================== Verifikasi Nasabah ===================
// Dipanggil dari tombol "Verifikasi" pada tabel nasabah.
window.verifikasiNasabah = function(id){
  const row = userRows.find(r => Number(r.id_user) === Number(id));
  if (!row) return alert('Nasabah tidak ditemukan. Coba muat ulang daftar.');
  bukaModalVerifikasi(row);
};

let bukaModalVerifikasi = () => alert('Form verifikasi belum siap.');

(function(){
  const modal = document.getElementById('verifModal');
  if (!modal) return;

  const form    = document.getElementById('verifForm');
  const elId    = document.getElementById('verif_id');
  const elIdTx  = document.getElementById('verifId');
  const elNama  = document.getElementById('verifNama');
  const elHp    = document.getElementById('verifHp');
  const elAlamat= document.getElementById('verif_alamat');
  const simpan  = document.getElementById('verifSave');
  const batal   = document.getElementById('verifCancel');
  const back    = document.getElementById('verifBackdrop');

  const show = () => { modal.classList.add('open'); modal.setAttribute('aria-hidden','false'); };
  const hide = () => { modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); };

  bukaModalVerifikasi = function(row){
    elId.value         = row.id_user;
    elIdTx.textContent = `#${row.id_user}`;
    elNama.textContent = row.nama ?? '-';
    elHp.textContent   = row.no_hp ?? '-';
    elAlamat.value     = row.alamat ?? '';
    show();
    elAlamat.focus();
  };

  batal?.addEventListener('click', hide);
  back?.addEventListener('click', hide);
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && modal.classList.contains('open')) hide();
  });

  form.addEventListener('submit', async e => {
    e.preventDefault();
    const alamat = elAlamat.value.trim();
    if (!alamat) return alert('Alamat atau padukuhan wajib diisi saat verifikasi.');

    const fd = new FormData();
    fd.append('id_user', String(elId.value));
    fd.append('alamat', alamat);

    simpan.disabled = true;
    try {
      const res = await api('admin.php?action=verifyUser', { method:'POST', body:fd });
      if (res?.success){
        hide();
        alert(`Nasabah "${res.nama}" terverifikasi. Setorannya sekarang bisa dicatat.`);
        await Promise.all([loadUser(), loadStats()]);
      } else alert(res?.error || 'Gagal memverifikasi nasabah.');
    } catch (err) {
      alert('Kesalahan saat verifikasi: ' + err.message);
    } finally {
      simpan.disabled = false;
    }
  });
})();

// =================== Penarikan Saldo ===================
const wdTbody        = document.querySelector('#wdTable tbody');
const wdStatusFilter = document.getElementById('wdStatusFilter');
const reloadWdBtn    = document.getElementById('reloadWd');
const wdStatusLabel  = { pending:'Menunggu', disetujui:'Disetujui', ditolak:'Ditolak' };

async function loadWithdrawals() {
  if (!wdTbody) return;
  try {
    const status = wdStatusFilter ? wdStatusFilter.value : '';
    const data = await api(`admin.php?action=listWithdrawals&status=${encodeURIComponent(status)}`);
    if (!Array.isArray(data)) return console.error('listWithdrawals unexpected', data);

    if (data.length === 0) {
      wdTbody.innerHTML = `<tr><td colspan="9" class="empty">Tidak ada data</td></tr>`;
      return;
    }

    wdTbody.innerHTML = '';
    data.forEach(w => {
      const actions = w.status === 'pending'
        ? `<button class="btn sm" onclick="approveWithdrawal(${Number(w.id_tarik)})">Setujui</button>
           <button class="btn danger sm" onclick="rejectWithdrawal(${Number(w.id_tarik)})">Tolak</button>`
        : '-';
      wdTbody.insertAdjacentHTML('beforeend', `
        <tr>
          <td>${escapeHtml(String(w.id_tarik))}</td>
          <td>${escapeHtml(w.nama)}</td>
          <td>${escapeHtml(w.no_hp)}</td>
          <td>${escapeHtml(IDR.format(w.jumlah))}</td>
          <td><span class="status-pill ${escapeHtml(w.status)}">${escapeHtml(wdStatusLabel[w.status] || w.status)}</span></td>
          <td>${escapeHtml(fmtDateTime(w.tanggal_pengajuan))}</td>
          <td class="hide-mobile">${escapeHtml(w.diproses_oleh || '-')}</td>
          <td class="hide-mobile">${escapeHtml(w.catatan || '-')}</td>
          <td>${actions}</td>
        </tr>
      `);
    });
  } catch (err) { console.error('LoadWithdrawals error:', err); }
}

window.approveWithdrawal = async function(id){
  if (!confirm('Setujui penarikan ini? Saldo user akan langsung dipotong.')) return;
  const fd = new FormData();
  fd.append('id_tarik', String(id));
  fd.append('decision', 'approve');
  try {
    const res = await api('admin.php?action=processWithdrawal', { method:'POST', body:fd });
    if (res?.success) await loadWithdrawals();
    else alert(res?.error || 'Gagal menyetujui penarikan');
  } catch (err) { alert('Kesalahan saat menyetujui penarikan: '+err.message); }
};

window.rejectWithdrawal = async function(id){
  // Alasan wajib: nasabah melihat catatan ini di halaman Tarik Saldo dan
  // perlu tahu apa yang harus dilakukan sebelum mengajukan lagi.
  let catatan = '';
  while (!catatan) {
    const isi = prompt('Alasan penolakan (wajib, akan dilihat nasabah):', '');
    if (isi === null) return;                 // pengepul membatalkan
    catatan = isi.trim();
    if (!catatan) alert('Alasan penolakan wajib diisi.');
  }
  if (!confirm('Tolak pengajuan penarikan ini?')) return;
  const fd = new FormData();
  fd.append('id_tarik', String(id));
  fd.append('decision', 'reject');
  fd.append('catatan', catatan);
  try {
    const res = await api('admin.php?action=processWithdrawal', { method:'POST', body:fd });
    if (res?.success) await loadWithdrawals();
    else alert(res?.error || 'Gagal menolak penarikan');
  } catch (err) { alert('Kesalahan saat menolak penarikan: '+err.message); }
};

if (wdStatusFilter) wdStatusFilter.addEventListener('change', loadWithdrawals);
if (reloadWdBtn) reloadWdBtn.addEventListener('click', loadWithdrawals);

// =================== CRUD Jenis Sampah ===================
if (sampahForm) {
  sampahForm.addEventListener('submit', async e => {
    e.preventDefault();
    const idKategori = kategoriSelect?.value || '';
    const nama = document.getElementById('sampah_nama').value.trim();
    const harga = document.getElementById('sampah_harga').value.trim();

    if (!idKategori || !nama || !harga || Number(harga) <= 0) {
      alert('Semua field harus diisi dengan benar.');
      return;
    }

    const fd = new FormData();
    fd.append('id_kategori', idKategori);
    fd.append('nama_jenis', nama);
    fd.append('harga', harga);

    try {
      const res = await api('admin.php?action=createJenis', { method:'POST', body:fd });
      if (res?.success) {
        sampahForm.reset();
        await Promise.all([loadSampah(), loadKategori()]);
      } else alert(res?.error || 'Gagal menambah jenis sampah.');
    } catch (err) { alert('Kesalahan saat menambah jenis sampah: '+err.message); }
  });
}

// edit jenis sampah — modal, menggantikan tiga prompt() berantai yang
// mengharuskan admin mengetik nomor ID kategori secara manual.
window.editJenis = function(id){
  const j = jenisList.find(x => x.id === id);
  if (!j) return alert('Jenis tidak ditemukan.');
  bukaModalJenis(j);
};

let bukaModalJenis = () => alert('Form edit jenis belum siap.');

(function(){
  const modal = document.getElementById('jenisModal');
  if (!modal) return;

  const form   = document.getElementById('jenisEditForm');
  const elId   = document.getElementById('jenis_id');
  const elIdTx = document.getElementById('jenisEditId');
  const elNama = document.getElementById('jenis_nama');
  const elKat  = document.getElementById('jenis_kategori');
  const elHrg  = document.getElementById('jenis_harga');
  const cancel = document.getElementById('jenisCancel');
  const back   = document.getElementById('jenisBackdrop');

  const show = () => { modal.classList.add('open'); modal.setAttribute('aria-hidden','false'); };
  const hide = () => { modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); };

  bukaModalJenis = function(j){
    elKat.innerHTML = kategoriList.map(k =>
      `<option value="${k.id}">${escapeHtml(k.name)}</option>`
    ).join('');

    elId.value         = j.id;
    elIdTx.textContent = `#${j.id}`;
    elNama.value       = j.name;
    elHrg.value        = j.harga;
    if (j.catId) elKat.value = String(j.catId);

    show();
    elNama.focus();
    elNama.select();
  };

  cancel?.addEventListener('click', hide);
  back?.addEventListener('click', hide);
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && modal.classList.contains('open')) hide();
  });

  form.addEventListener('submit', async e => {
    e.preventDefault();
    const nama = elNama.value.trim();
    const h    = parseInt(elHrg.value, 10);
    const kat  = parseInt(elKat.value, 10);
    if (!nama) return alert('Nama jenis wajib diisi.');
    if (!Number.isFinite(h) || h <= 0) return alert('Harga tidak valid.');
    if (!Number.isFinite(kat) || kat <= 0) return alert('Pilih kategori terlebih dahulu.');

    const fd = new FormData();
    fd.append('id_jenis',   String(elId.value));
    fd.append('nama_jenis', nama);
    fd.append('harga',      String(h));
    fd.append('id_kategori',String(kat));

    try {
      const res = await api('admin.php?action=updateJenis', { method:'POST', body:fd });
      if (res?.success){
        hide();
        // Riwayat ikut dimuat ulang karena nama jenis tampil di sana.
        await Promise.all([loadSampah(), loadData()]);
      } else alert(res?.error || 'Gagal update jenis.');
    } catch (err) { alert('Kesalahan saat update jenis: ' + err.message); }
  });
})();

window.deleteJenis = async function(id){
  if (!confirm('Hapus jenis ini? Jika sudah dipakai transaksi, penghapusan ditolak.')) return;
  const fd = new FormData(); fd.append('id_jenis', String(id));
  try {
    const res = await api('admin.php?action=deleteJenis', { method:'POST', body:fd });
    if (res?.success) await loadSampah();
    else alert(res?.error || 'Gagal menghapus jenis.');
  } catch (e) { alert('Kesalahan saat menghapus jenis: '+e.message); }
};

// =================== Ganti Password (Admin) ===================
(function(){
  const openBtn = document.getElementById('openPw');
  const modal   = document.getElementById('pwModal');
  if (!openBtn || !modal) return;

  const form    = document.getElementById('pwForm');
  const cancel  = document.getElementById('pwCancel');
  const back    = document.getElementById('pwBackdrop');
  const saveBtn = document.getElementById('pwSave');
  const oldI    = document.getElementById('old_password');
  const newI    = document.getElementById('new_password');
  const confI   = document.getElementById('confirm_password');
  const barWrap = document.getElementById('pwBar')?.parentElement;
  const txt     = document.getElementById('pwText');

  const show = ()=>{ modal.classList.add('open'); modal.setAttribute('aria-hidden','false'); oldI?.focus(); updateMeter(''); };
  const hide = ()=>{ modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); form.reset(); updateMeter(''); };

  openBtn.addEventListener('click', show);
  cancel.addEventListener('click', hide);
  back.addEventListener('click', hide);
  document.addEventListener('keydown', e=>{ if(e.key==='Escape') hide(); });

  // eye toggle
  modal.querySelectorAll('.pw-toggle').forEach(btn=>{
    btn.addEventListener('click', ()=>{
      const inp = btn.previousElementSibling;
      if (!inp) return;
      const showPw = (inp.type === 'password');
      inp.type = showPw ? 'text' : 'password';
      btn.classList.toggle('active', showPw);
      btn.setAttribute('aria-pressed', showPw ? 'true' : 'false');
    });
  });

  function pwStrength(pw){
    let s = 0;
    if (pw.length >= 6) s++;
    if (/[A-Z]/.test(pw) && /[a-z]/.test(pw)) s++;
    if (/\d/.test(pw)) s++;
    if (/[^A-Za-z0-9]/.test(pw)) s++;
    return Math.min(s,4); // 0..4
  }
  function updateMeter(pw){
    const s = pwStrength(pw);
    const cls = ['','pw-meter--25','pw-meter--50','pw-meter--75','pw-meter--100'][s];
    ['pw-meter--25','pw-meter--50','pw-meter--75','pw-meter--100'].forEach(c=>barWrap?.classList.remove(c));
    if (cls) barWrap?.classList.add(cls);
    const label = ['Sangat lemah','Lemah','Sedang','Cukup','Kuat'][s];
    if (txt) txt.textContent = `Kekuatan: ${label ?? '-'}`;
  }
  newI?.addEventListener('input', e=> updateMeter(e.target.value));

  form.addEventListener('submit', async (e)=>{
    e.preventDefault();
    const oldV = (oldI.value || '').trim();
    const newV = newI.value;            // jangan trim
    const cfV  = confI.value;

    if (!oldV){ alert('Password lama wajib diisi.'); return; }
    if ((newV || '').trim().length < 6){ alert('Minimal 6 karakter.'); return; }
    if (newV === oldV){ alert('Password baru tidak boleh sama dengan password lama.'); return; }
    if (newV !== cfV){ alert('Konfirmasi password tidak cocok.'); return; }

    try{
      saveBtn.disabled = true; saveBtn.textContent = 'Menyimpan...';
      const fd = new FormData(form); // old_password & new_password
      const res = await fetch('admin.php?action=changePassword', { method:'POST', body:fd, credentials:'same-origin' });
      const text = await res.text();
      let j; try{ j = JSON.parse(text); } catch{ j = {success:false, error:text||'Respon tidak valid'}; }

      if (j.success){ alert('Password berhasil diganti.'); hide(); }
      else{ alert(j.error || 'Gagal ganti password.'); }
    } catch(err){
      alert('Kesalahan jaringan: '+err.message);
    } finally {
      saveBtn.disabled = false; saveBtn.textContent = 'Simpan';
    }
  });
})();

// =================== Init ===================
window.addEventListener('DOMContentLoaded', async () => {
  // loadSampah didahulukan karena daftar jenis dipakai dropdown transaksi,
  // penyaring riwayat, dan form edit.
  await loadSampah();
  await Promise.all([loadKategori(), loadUser(), loadData(), loadWithdrawals(), loadStats()]);
  updateCalc();
});
