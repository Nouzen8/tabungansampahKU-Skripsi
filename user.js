// user.js — Dashboard User (lengkap)
(() => {
  const $  = (s, el=document) => el.querySelector(s);
  const $$ = (s, el=document) => [...el.querySelectorAll(s)];
  const rupiah = n => `Rp ${Intl.NumberFormat('id-ID').format(Math.round(n||0))}`;
  // Berat bisa desimal (mis. 2,5 kg); tampilkan paling banyak dua angka desimal.
  const fmtKg = v => Number(v || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 });

  // Timestamp MySQL ("2026-08-03 22:05:20.000000") -> "03 Agu 2026 22.05"
  const tgl = s => {
    if (!s) return '-';
    const d = new Date(String(s).replace(' ', 'T').replace(/\.\d+$/, ''));
    if (isNaN(d.getTime())) return String(s);
    return d.toLocaleDateString('id-ID', {day:'2-digit', month:'short', year:'numeric'})
         + ' ' + d.toLocaleTimeString('id-ID', {hour:'2-digit', minute:'2-digit'});
  };

  function toast(msg, ok=true){
    const t = $('#toast'); if (!t) return alert(msg);
    t.textContent = msg; t.classList.toggle('bad', !ok);
    t.style.display='block';
    requestAnimationFrame(()=>t.classList.add('show'));
    setTimeout(()=>{ t.classList.remove('show'); setTimeout(()=>t.style.display='none',200); }, 2200);
  }
  const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;')
    .replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');

  // ===== Stats =====
  async function loadStats(){
    try{
      const r = await fetch('user.php?action=getStats',{credentials:'same-origin'});
      const j = await r.json();
      $('#statSaldo').textContent = rupiah(j.saldo||0);
      $('#statTotal').textContent = j.total ?? 0;
      $('#statTop').textContent   = j.top ?? '-';
    }catch(e){ console.error(e); }
  }

  // ===== Jenis options =====
  async function loadJenis(){
    const res = await fetch('user.php?action=jenisOptions');
    const rows = await res.json();
    const sel = $('#jenisFilter');
    sel.innerHTML = `<option value="0">Semua Jenis</option>` +
      rows.map(r=>`<option value="${r.id_jenis}">${esc(r.jenis)}</option>`).join('');
  }

  // ===== Daftar harga sampah yang berlaku =====
  async function loadHarga(){
    const tb = $('#hargaTbody');
    if (!tb) return;
    try{
      const r = await fetch('user.php?action=hargaSampah',{credentials:'same-origin'});
      const rows = await r.json();
      if (!Array.isArray(rows) || rows.length === 0){
        tb.innerHTML = `<tr><td colspan="3" class="empty">Belum ada data harga</td></tr>`;
        return;
      }
      // Nama kategori hanya dicetak pada baris pertama tiap kelompok,
      // supaya tabel tidak penuh pengulangan. Data sudah diurutkan
      // per kategori oleh server.
      let kategoriTerakhir = null;
      tb.innerHTML = rows.map(x=>{
        const awalKelompok = x.kategori !== kategoriTerakhir;
        kategoriTerakhir = x.kategori;
        return `
        <tr>
          <td>${awalKelompok ? `<strong>${esc(x.kategori)}</strong>` : ''}</td>
          <td>${esc(x.jenis)}</td>
          <td class="text-right">${rupiah(x.harga)}</td>
        </tr>`;
      }).join('');
    }catch(e){
      console.error(e);
      tb.innerHTML = `<tr><td colspan="3" class="empty">Gagal memuat daftar harga</td></tr>`;
    }
  }

  // ===== Transaksi (search + filter + CSV) =====
  const state = { q:'', jenis:0 };
  const tbody = $('#tbody');

  function setRingkas(n, kg, rp){
    const c = $('#trxCount'), s = $('#trxRingkas');
    if (c) c.textContent = `${n.toLocaleString('id-ID')} setoran`;
    if (s) s.innerHTML = n
      ? `Total <strong>${fmtKg(kg)} kg</strong> senilai <strong>${rupiah(rp)}</strong>`
      : '';
  }

  async function loadRows(){
    tbody.innerHTML = `<tr><td colspan="7" class="empty">Memuat…</td></tr>`;
    const url = `user.php?action=listTransactions&q=${encodeURIComponent(state.q)}&jenis=${state.jenis}`;
    try{
      const r = await fetch(url,{credentials:'same-origin'});
      const rows = await r.json();
      if (!Array.isArray(rows) || rows.length===0){
        tbody.innerHTML = `<tr><td colspan="7" class="empty">Tidak ada data</td></tr>`;
        setRingkas(0,0,0);
        return;
      }
      // Kolom "Nama" lama dihapus karena isinya selalu nama warga itu
      // sendiri. Tempatnya diisi nama pengepul yang mencatat setoran.
      // Harga dan nilai memakai harga saat setoran dicatat, sehingga
      // jumlahnya bisa dicocokkan langsung dengan saldo.
      let totKg = 0, totRp = 0;
      tbody.innerHTML = rows.map(r=>{
        totKg += Number(r.jumlah_setoran || 0);
        totRp += Number(r.nominal || 0);
        return `
        <tr>
          <td>${esc(r.id_transaksi)}</td>
          <td>${esc(r.jenis_sampah)}</td>
          <td class="text-right">${esc(fmtKg(r.jumlah_setoran))} kg</td>
          <td class="text-right">${rupiah(r.harga)}</td>
          <td class="text-right"><strong>${rupiah(r.nominal)}</strong></td>
          <td>${esc(r.dicatat_oleh)}</td>
          <td>${esc(tgl(r.tanggal))}</td>
        </tr>`;
      }).join('');
      setRingkas(rows.length, totKg, totRp);
    }catch(e){
      console.error(e);
      tbody.innerHTML = `<tr><td colspan="7" class="empty">Gagal memuat</td></tr>`;
      setRingkas(0,0,0);
    }
  }

  function bindToolbar(){
    const q = $('#q'), clearQ = $('#clearQ'), jenis = $('#jenisFilter');
    let timer=null;
    q.addEventListener('input', e=>{
      state.q = e.target.value.trim();
      clearTimeout(timer); timer = setTimeout(loadRows, 250);
    });
    clearQ.addEventListener('click', ()=>{ q.value=''; state.q=''; loadRows(); });
    jenis.addEventListener('change', ()=>{ state.jenis = parseInt(jenis.value||'0',10)||0; loadRows(); });

    $('#btnReset').addEventListener('click', ()=>{ state.q=''; state.jenis=0; q.value=''; jenis.value='0'; loadRows(); });
    $('#btnCSV').addEventListener('click', ()=>{ window.location.href = `user.php?action=exportCSV&q=${encodeURIComponent(state.q)}&jenis=${state.jenis}`; });
  }

  // ===== Tarik Saldo =====
  const wdLock  = $('#wdLock');
  const wdForm  = $('#wdForm');
  const wdInput = $('#wd_jumlah');
  const wdSubmit= $('#wdSubmit');
  const wdTbody = $('#wdTbody');
  const wdAll   = $('#wdAll');
  const wdErr   = $('#wdErr');
  const mutTbody= $('#mutTbody');
  const statusLabel = { pending:'Menunggu', disetujui:'Disetujui', ditolak:'Ditolak' };
  let wdUnlocked = false;
  /* Dua sumber yang dimuat bersamaan: withdrawInfo (jumlah pengajuan
     menunggu) dan listWithdrawals (daftar pengajuan). Masing-masing punya
     penanda sendiri agar yang selesai belakangan tidak menimpa yang lain. */
  let wdPendingInfo = false, wdPendingRows = false;
  const wdHasPendingNow = () => wdPendingInfo || wdPendingRows;
  // Keadaan terakhir dari withdrawInfo; dipakai untuk menjelaskan alasan
  // tombol dinonaktifkan dan untuk memeriksa nominal sebelum dikirim.
  let wdInfo = { saldo:0, first_tx:null, unlock_at:null, days_left:null, pending_jumlah:0 };

  /* Alasan pengajuan belum dapat dibuat, atau '' bila boleh.
     Urutannya sama dengan urutan pemeriksaan di server (user.php),
     sehingga pesan di layar tidak bertentangan dengan penolakan server. */
  function wdBlockReason(){
    if (!wdInfo.first_tx) return 'Belum ada setoran. Saldo dapat ditarik 30 hari setelah setoran pertama Anda.';
    if (!wdUnlocked)      return `Saldo dapat diajukan mulai ${tgl(wdInfo.unlock_at)}, yaitu 30 × 24 jam sejak setoran pertama.`;
    if (wdHasPendingNow()) return `Pengajuan sebesar ${rupiah(wdInfo.pending_jumlah)} sedang menunggu diproses pengepul. Pengajuan baru dapat dibuat setelah pengajuan itu disetujui atau ditolak.`;
    if ((wdInfo.saldo||0) <= 0) return 'Saldo Anda masih Rp 0.';
    return '';
  }

  // Memeriksa nominal di browser; server tetap memeriksa ulang.
  function wdNominalError(){
    if (!wdInput || wdInput.value === '') return '';
    const v = parseInt(wdInput.value, 10);
    if (!v || v <= 0) return 'Nominal harus lebih dari Rp 0.';
    if (v > (wdInfo.saldo||0)) return `Nominal melebihi saldo tersedia (${rupiah(wdInfo.saldo)}).`;
    return '';
  }

  function refreshWdSubmitState(){
    const blok = wdBlockReason();
    const err  = blok ? '' : wdNominalError();
    if (wdSubmit) wdSubmit.disabled = !!blok || !!err || !wdInput || wdInput.value === '';
    if (wdInput)  wdInput.disabled  = !!blok;
    if (wdAll)    wdAll.disabled    = !!blok;
    if (wdErr){ wdErr.textContent = err; wdErr.hidden = !err; }
    if (wdInput)  wdInput.classList.toggle('is-invalid', !!err);
    const hint = $('#wdHint');
    if (hint) hint.textContent = blok ||
      'Isi nominal hingga sebesar saldo tersedia. Uang diserahkan tunai oleh pengepul setelah pengajuan disetujui.';
  }

  /* Sisa waktu kunci. Di bawah satu hari ditampilkan dalam jam atau menit,
     karena "1 hari lagi" menyesatkan bila kunci terbuka beberapa menit lagi. */
  function sisaTeks(j){
    const d = Number(j.sisa_detik);
    if (!isFinite(d)) return `${j.days_left} hari lagi`;
    if (d >= 86400) return `${Math.ceil(d / 86400)} hari lagi`;
    if (d >= 3600)  return `${Math.ceil(d / 3600)} jam lagi`;
    return `${Math.max(1, Math.ceil(d / 60))} menit lagi`;
  }

  async function loadWithdrawInfo(){
    if (!wdLock) return;
    try{
      const r = await fetch('user.php?action=withdrawInfo',{credentials:'same-origin'});
      const j = await r.json();
      wdInfo = j || wdInfo;
      wdUnlocked = !!j.unlocked;
      wdPendingInfo = (j.pending_count|0) > 0;
      if (wdUnlocked){
        wdLock.textContent = 'Bisa ditarik';
        wdLock.className = 'lock-pill unlocked';
      } else {
        wdLock.textContent = j.first_tx ? `Terkunci — ${sisaTeks(j)}` : 'Belum ada setoran';
        wdLock.className = 'lock-pill locked';
      }
      const elSaldo = $('#wdSaldo'), elStatus = $('#wdStatus');
      if (elSaldo) elSaldo.textContent = rupiah(j.saldo);
      if (elStatus) elStatus.textContent = !j.first_tx ? 'Belum ada setoran'
        : (wdUnlocked ? `Dapat ditarik sejak ${tgl(j.unlock_at)}`
                      : `Terkunci sampai ${tgl(j.unlock_at)}`);
      if (wdInput) wdInput.max = String(j.saldo || 0);
      refreshWdSubmitState();
    }catch(e){ console.error(e); }
  }

  async function loadWithdrawHistory(){
    if (!wdTbody) return;
    try{
      const r = await fetch('user.php?action=listWithdrawals',{credentials:'same-origin'});
      const rows = await r.json();
      wdPendingRows = Array.isArray(rows) && rows.some(w => w.status === 'pending');
      refreshWdSubmitState();
      if (!Array.isArray(rows) || rows.length===0){
        wdTbody.innerHTML = `<tr><td colspan="6" class="empty">Belum ada pengajuan</td></tr>`;
        return;
      }
      // Alasan penolakan ditampilkan menonjol: tanpa itu warga tidak tahu
      // apa yang harus diperbaiki sebelum mengajukan lagi.
      wdTbody.innerHTML = rows.map(w=>{
        const ditolak = w.status === 'ditolak';
        const catatan = w.catatan ? esc(w.catatan) : (ditolak ? '<em>Tanpa catatan dari pengepul</em>' : '-');
        const proses  = w.tanggal_proses
          ? esc(tgl(w.tanggal_proses)) + (w.diproses_oleh ? `<br><small class="text-muted">oleh ${esc(w.diproses_oleh)}</small>` : '')
          : '-';
        return `
        <tr>
          <td>${esc(w.id_tarik)}</td>
          <td>${rupiah(w.jumlah)}</td>
          <td><span class="status-pill ${esc(w.status)}">${esc(statusLabel[w.status] || w.status)}</span></td>
          <td>${esc(tgl(w.tanggal_pengajuan))}</td>
          <td>${proses}</td>
          <td class="${ditolak ? 'text-danger' : ''}" style="white-space:normal;min-width:10rem">${ditolak && w.catatan ? 'Alasan: ' : ''}${catatan}</td>
        </tr>`;
      }).join('');
    }catch(e){
      console.error(e);
      wdTbody.innerHTML = `<tr><td colspan="6" class="empty">Gagal memuat</td></tr>`;
    }
  }

  async function loadMutasi(){
    if (!mutTbody) return;
    const info = $('#mutInfo');
    try{
      const r = await fetch('user.php?action=listMutasi',{credentials:'same-origin'});
      const j = await r.json();
      const rows = Array.isArray(j.rows) ? j.rows : [];
      if (!rows.length){
        mutTbody.innerHTML = `<tr><td colspan="6" class="empty">Belum ada mutasi</td></tr>`;
      } else {
        mutTbody.innerHTML = rows.map(m=>{
          const setor = m.jenis_mutasi === 'setor';
          const ket = setor
            ? `Setor ${esc(m.jenis_sampah || '-')} <small class="text-muted">${esc(fmtKg(m.berat))} kg × ${rupiah(m.harga_satuan)}</small>`
            : 'Penarikan disetujui';
          const mutasi = m.masuk ? `+${rupiah(m.masuk)}` : `−${rupiah(m.keluar)}`;
          return `
          <tr>
            <td class="d-none d-sm-table-cell">${esc(tgl(m.waktu))}</td>
            <td class="mut-ket">${ket}<small class="d-block d-sm-none text-muted">${esc(tgl(m.waktu))}</small></td>
            <td class="text-right masuk d-none d-sm-table-cell">${m.masuk ? rupiah(m.masuk) : ''}</td>
            <td class="text-right keluar d-none d-sm-table-cell">${m.keluar ? rupiah(m.keluar) : ''}</td>
            <td class="text-right d-sm-none ${m.masuk ? 'masuk' : 'keluar'}">${mutasi}</td>
            <td class="text-right"><strong>${rupiah(m.saldo)}</strong></td>
          </tr>`;
        }).join('');
      }
      if (info){
        info.className = 'small ' + (j.cocok ? 'text-muted' : 'text-danger');
        info.textContent = j.cocok
          ? `Saldo akhir mutasi sama dengan saldo tersimpan (${rupiah(j.saldo_tersimpan)}).`
          : `Saldo akhir mutasi (${rupiah(j.saldo_akhir)}) berbeda dengan saldo tersimpan (${rupiah(j.saldo_tersimpan)}). Mohon sampaikan kepada pengepul agar diperiksa.`;
      }
    }catch(e){
      console.error(e);
      mutTbody.innerHTML = `<tr><td colspan="6" class="empty">Gagal memuat</td></tr>`;
    }
  }

  function bindWithdrawForm(){
    if (!wdForm) return;
    if (wdInput) wdInput.addEventListener('input', refreshWdSubmitState);
    if (wdAll) wdAll.addEventListener('click', ()=>{
      wdInput.value = String(wdInfo.saldo || 0);
      refreshWdSubmitState();
      wdInput.focus();
    });
    wdForm.addEventListener('submit', async e=>{
      e.preventDefault();
      const jumlah = parseInt(wdInput.value, 10);
      if (!jumlah || jumlah <= 0){ toast('Jumlah tidak valid', false); return; }
      const err = wdNominalError();
      if (err){ toast(err, false); return; }

      wdSubmit.disabled = true;
      try{
        const fd = new FormData();
        fd.append('jumlah', String(jumlah));
        const r = await fetch('user.php?action=requestWithdrawal', { method:'POST', body:fd, credentials:'same-origin' });
        const j = await r.json();
        if (j.success){
          toast('Pengajuan penarikan terkirim');
          wdForm.reset();
          await Promise.all([loadWithdrawInfo(), loadWithdrawHistory(), loadStats(), loadMutasi()]);
        } else {
          toast(j.error || 'Gagal mengajukan penarikan', false);
        }
      }catch(err){
        toast('Jaringan bermasalah', false);
      }finally{
        refreshWdSubmitState();
      }
    });
  }

  // ===== Map =====
  function initMap(){
    const el = $('#map'); if (!el) return;
    const map = L.map('map',{zoomControl:true}).setView([-7.9539772,110.1813977],12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom:20, attribution:'&copy; OpenStreetMap' }).addTo(map);
    const layer = L.layerGroup().addTo(map);
    const bounds = L.latLngBounds();

    fetch('user.php?action=getPoints',{credentials:'same-origin'})
      .then(r=>r.json())
      .then(rows=>{
        if(!Array.isArray(rows)||!rows.length) return;
        rows.forEach(p=>{
          const lat=+p.lat, lng=+p.lng; if(isNaN(lat)||isNaN(lng)) return;
          const html = `
            <b>${esc(p.name||'')}</b><br/>
            ${esc(p.type||'')}${p.address?'<br/>'+esc(p.address):''}${p.phone?'<br/><small>☎ '+esc(p.phone)+'</small>':''}
            <br/><a target="_blank" rel="noopener" href="https://www.google.com/maps?q=${lat},${lng}">Buka di Google Maps</a>`;
          L.marker([lat,lng]).bindPopup(html).addTo(layer);
          bounds.extend([lat,lng]);
        });
        if(bounds.isValid()) map.fitBounds(bounds.pad(0.2));
      })
      .catch(console.error);
  }

  // ===== Password helpers =====
  function pwStrength(pw){
    let score = 0;
    if (pw.length >= 6) score += 1;
    if (/[A-Z]/.test(pw) && /[a-z]/.test(pw)) score += 1;
    if (/\d/.test(pw)) score += 1;
    if (/[^A-Za-z0-9]/.test(pw)) score += 1;
    return Math.min(score, 4); // 0..4
  }
  function updateMeter(pw){
    const bar = $('#pwBar')?.parentElement;
    const txt = $('#pwText');
    const s = pwStrength(pw);
    const cls = ['','pw-meter--25','pw-meter--50','pw-meter--75','pw-meter--100'][s];
    ['pw-meter--25','pw-meter--50','pw-meter--75','pw-meter--100'].forEach(c=>bar?.classList.remove(c));
    if (cls) bar?.classList.add(cls);
    const label = ['Sangat lemah','Lemah','Sedang','Cukup','Kuat'][s];
    if (txt) txt.textContent = `Kekuatan: ${label ?? '-'}`;
  }

  // ===== Change password modal =====
  function bindPasswordModal(){
    const modal = $('#modalPass'); const form = $('#passForm');
    const open  = $('#btnChangePass'); const close = $('#closePass'); const back = $('#backdrop');
    const btnSave = $('#btnSavePw');
    const newInput = $('#new_password'); const confInput = $('#confirm_password');

    const show = ()=>{ modal.classList.add('open'); modal.setAttribute('aria-hidden','false'); $('#old_password')?.focus(); updateMeter(''); };
    const hide = ()=>{ modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); form.reset(); updateMeter(''); };

    open.addEventListener('click', show);
    close.addEventListener('click', hide);
    back.addEventListener('click', hide);
    document.addEventListener('keydown', e=>{ if(e.key==='Escape') hide(); });

    // toggle show/hide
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

    // strength meter live
    newInput?.addEventListener('input', e=> updateMeter(e.target.value));

    // submit
    form.addEventListener('submit', async e=>{
      e.preventDefault();
      const oldVal = form.old_password.value.trim();
      const newVal = form.new_password.value; // jangan trim
      const confVal = confInput.value;

      if (!oldVal){ toast('Password lama wajib diisi', false); return; }
      if ((newVal || '').trim().length < 6){ toast('Minimal 6 karakter.', false); return; }
      if (newVal === oldVal){ toast('Password baru tidak boleh sama dengan password lama.', false); return; }
      if (newVal !== confVal){ toast('Konfirmasi password tidak cocok.', false); return; }

      try{
        btnSave.disabled = true;
        btnSave.textContent = 'Menyimpan...';

        const fd = new FormData(form); // berisi old_password & new_password
        const r = await fetch('user.php?action=changePassword',{ method:'POST', body:fd, credentials:'same-origin' });
        let j;
        try { j = await r.json(); }
        catch { j = { success:false, error:'Respon tidak valid' }; }

        if(j.success){ toast('Password berhasil diganti'); hide(); }
        else{ toast(j.error || 'Gagal ganti password', false); }
      }catch(err){
        toast('Jaringan bermasalah', false);
      }finally{
        btnSave.disabled = false;
        btnSave.textContent = 'Simpan';
      }
    });
  }

  // ===== Init =====
  document.addEventListener('DOMContentLoaded', async ()=>{
    bindToolbar();
    bindPasswordModal();
    bindWithdrawForm();
    await loadJenis();
    await loadStats();
    await loadRows();
    await Promise.all([loadHarga(), loadWithdrawInfo(), loadWithdrawHistory(), loadMutasi()]);
    initMap();
  });
})();
