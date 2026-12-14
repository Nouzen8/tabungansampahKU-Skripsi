// Smooth scroll
function smoothScrollTo(hash) {
  const el = document.querySelector(hash);
  if (!el) return;
  const top = el.getBoundingClientRect().top + window.scrollY - 64;
  window.scrollTo({ top, behavior: 'smooth' });
}

// Header + toTop
const header = document.getElementById('siteHeader');
const toTop  = document.getElementById('toTop');
window.addEventListener('scroll', () => {
  header.classList.toggle('scrolled', window.scrollY > 12);
  toTop.classList.toggle('show', window.scrollY > 480);
});
toTop?.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));

// Mobile menu (display selalu flex, sembunyi via opacity/visibility)
const mobileMenuToggle = document.getElementById('mobileMenuToggle');
const mobileMenu       = document.getElementById('mobileMenu');
const mobileClose      = document.getElementById('mobileMenuClose');

function openMenu(){
  mobileMenu.classList.add('active');
  mobileMenuToggle.classList.add('active');
  document.body.style.overflow = 'hidden';
  mobileMenuToggle.setAttribute('aria-expanded','true');
}
function closeMenu(){
  mobileMenu.classList.remove('active');
  mobileMenuToggle.classList.remove('active');
  document.body.style.overflow = '';
  mobileMenuToggle.setAttribute('aria-expanded','false');
}
mobileMenuToggle?.addEventListener('click', () => mobileMenu.classList.contains('active') ? closeMenu() : openMenu());
mobileClose?.addEventListener('click', closeMenu);
mobileMenu?.addEventListener('click', (e) => { if (e.target === mobileMenu) closeMenu(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && mobileMenu?.classList.contains('active')) closeMenu(); });

// Close menu & smooth scroll on anchor (internal)
document.querySelectorAll('.mobile-links a, .nav-desktop a[href^="#"]').forEach(a => {
  a.addEventListener('click', (e) => {
    const href = a.getAttribute('href');
    if (href && href.startsWith('#')) {
      e.preventDefault();
      closeMenu();
      smoothScrollTo(href);
    }
  });
});

// Slider (auto-play + dots + kenburns)
(function initSlider(){
  const slider = document.getElementById('slider');
  if (!slider) return;
  const slides = [...slider.querySelectorAll('.slide')];
  if (!slides.length) return;

  if (!slider.querySelector('.slide.active')) slides[0].classList.add('active');

  const dotsWrap = document.getElementById('sliderDots');
  slides.forEach((_, idx) => {
    const b = document.createElement('button');
    b.setAttribute('aria-label', 'Slide ' + (idx+1));
    if (idx === 0) b.classList.add('active');
    b.addEventListener('click', () => go(idx));
    dotsWrap.appendChild(b);
  });

  let i = slides.findIndex(s => s.classList.contains('active'));
  let timer = setInterval(next, 6000);

  function next(){ go((i + 1) % slides.length); }
  function go(n){
    slides[i].classList.remove('active');
    dotsWrap.children[i].classList.remove('active');
    i = n;
    slides[i].classList.add('active');
    dotsWrap.children[i].classList.add('active');
    clearInterval(timer);
    timer = setInterval(next, 6000);
  }
})();

// Reveal on scroll (stagger via CSS var --d sudah dipakai)
const io = new IntersectionObserver((entries) => {
  entries.forEach(e => { if (e.isIntersecting) e.target.classList.add('in'); });
}, { threshold:.12 });
document.querySelectorAll('.reveal').forEach(el => io.observe(el));

// Counter animation
function animateCounter(el){
  const target = +el.dataset.count || 0;
  // data-prefix dipakai statistik rupiah ("Rp "). Statistik lain tidak
  // memilikinya, jadi hasilnya tetap angka polos seperti sebelumnya.
  const prefix = el.dataset.prefix || '';
  const dur = 1500, start = performance.now();
  function tick(now){
    const p = Math.min(1, (now - start)/dur);
    el.textContent = prefix + Math.floor(target * (0.2 + 0.8*p)).toLocaleString('id-ID');
    if (p < 1) requestAnimationFrame(tick);
  }
  requestAnimationFrame(tick);
}
document.querySelectorAll('.stat .num').forEach(el => {
  const obs = new IntersectionObserver((e,o)=>{ if(e[0].isIntersecting){ animateCounter(el); o.disconnect(); } }, {threshold:.6});
  obs.observe(el);
});

/* ============================================================
   Daftar harga sampah (publik)
   Diambil dari home.php?action=hargaSampah. Harga sengaja bisa
   dilihat tanpa login, karena itu pertanyaan pertama calon nasabah.
   ============================================================ */
(function initHarga(){
  const body = document.getElementById('hargaBody');
  if (!body) return;

  const cari   = document.getElementById('hargaCari');
  const urut   = document.getElementById('hargaUrut');
  const kgIsi  = document.getElementById('hargaKg');
  const chips  = document.getElementById('hargaChips');
  const hitung = document.getElementById('hargaHitung');

  const KOLOM  = 3; // jumlah kolom tabel, dipakai untuk colspan baris pesan
  const rupiah = n => 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
  const angka  = n => Number(n).toLocaleString('id-ID', { maximumFractionDigits: 2 });
  const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;')
                    .replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');

  /* Ikon untuk tiap kategori. Nama kategori dibuat pengelola lewat dashboard,
     jadi daftar ini hanya pemetaan untuk nama yang sudah ada sekarang —
     kategori baru yang belum terdaftar di sini otomatis memakai ikon daur
     ulang sebagai cadangan, bukan menjadi kosong. */
  const IKON = {
    'plastik'   : 'fa-bottle-water',
    'kertas'    : 'fa-newspaper',
    'logam'     : 'fa-screwdriver-wrench',
    'kaca'      : 'fa-wine-bottle',
    'elektronik': 'fa-plug',
    'lain-lain' : 'fa-recycle'
  };
  const ikon = k => IKON[String(k).toLowerCase()] || 'fa-recycle';

  let semua         = [];      // seluruh baris dari server
  let hargaMaks     = 0;       // harga tertinggi, jadi acuan lebar batang
  let kategoriAktif = 'semua'; // chip yang sedang dipilih
  let pertamaKali   = true;    // batang hanya dianimasikan pada gambar pertama

  function pesan(teks){
    body.innerHTML = '<tr><td colspan="' + KOLOM + '" class="harga-empty">'
                   + esc(teks) + '</td></tr>';
  }

  /* Berat simulasi. Koma diterjemahkan menjadi titik karena papan ketik
     angka di ponsel Indonesia mengirim koma, sementara parseFloat hanya
     mengerti titik. Kolomnya bertipe teks justru supaya koma itu sampai ke
     sini — pada input bertipe angka, browser sudah membuangnya lebih dulu.
     Batas atas dipasang agar angka iseng seperti 999999 tidak membuat kolom
     perkiraan melebar sampai merusak tata letak tabel. */
  const BERAT_MAKS = 9999;
  function beratSimulasi(){
    const n = parseFloat(String(kgIsi?.value ?? '').replace(',', '.'));
    if (!isFinite(n) || n <= 0) return 0;
    return Math.min(n, BERAT_MAKS);
  }

  /* Menyaring lalu mengurutkan. Dikembalikan bersama mode urutnya karena
     tampilan baris ikut berbeda antar mode. */
  function siapkanBaris(){
    const q = (cari?.value || '').trim().toLowerCase();
    let baris = semua;

    if (kategoriAktif !== 'semua') baris = baris.filter(r => r.kategori === kategoriAktif);
    if (q) baris = baris.filter(r => r.jenis.toLowerCase().includes(q)
                                  || r.kategori.toLowerCase().includes(q));

    const mode = urut?.value || 'kategori';
    const namaNaik = (a, b) => a.jenis.localeCompare(b.jenis, 'id');
    baris = baris.slice(); // jangan urutkan array aslinya
    if (mode === 'termahal')      baris.sort((a,b) => b.harga - a.harga || namaNaik(a,b));
    else if (mode === 'termurah') baris.sort((a,b) => a.harga - b.harga || namaNaik(a,b));
    else if (mode === 'nama')     baris.sort(namaNaik);
    else baris.sort((a,b) => a.kategori.localeCompare(b.kategori, 'id')
                          || b.harga - a.harga || namaNaik(a,b));

    return { baris, mode };
  }

  function render(){
    const { baris, mode } = siapkanBaris();
    if (!baris.length){
      pesan('Tidak ada jenis sampah yang cocok');
      perbaruiHitung(0);
      return;
    }

    const berat = beratSimulasi();

    /* Baris judul kategori hanya masuk akal pada urutan "per kategori".
       Begitu daftarnya diurutkan menurut harga atau nama, kelompoknya tidak
       utuh lagi — di mode itu kategori ditampilkan sebagai label kecil pada
       setiap baris supaya tetap jelas tanpa menyesatkan. */
    const pakaiGrup = (mode === 'kategori');

    // Jumlah anggota dan harga puncak tiap kategori, dihitung sekali saja.
    const statGrup = {};
    baris.forEach(r => {
      const g = statGrup[r.kategori] || (statGrup[r.kategori] = { jml: 0, puncak: 0 });
      g.jml++;
      if (r.harga > g.puncak) g.puncak = r.harga;
    });

    const kelasBatang = 'hb-isi' + (pertamaKali ? ' tumbuh' : '');
    let kategoriTerakhir = null;

    body.innerHTML = baris.map(r => {
      let html = '';

      if (pakaiGrup && r.kategori !== kategoriTerakhir){
        kategoriTerakhir = r.kategori;
        const g = statGrup[r.kategori];
        html += '<tr class="harga-grup"><th colspan="' + KOLOM + '" scope="colgroup">'
              +   '<i class="fas ' + ikon(r.kategori) + '" aria-hidden="true"></i>'
              +   '<span class="hg-nama">' + esc(r.kategori) + '</span>'
              +   '<span class="hg-info">' + g.jml + ' jenis &middot; hingga '
              +     rupiah(g.puncak) + '</span>'
              + '</th></tr>';
      }

      /* Lebar batang sebanding dengan harga tertinggi di seluruh daftar —
         bukan tertinggi di hasil saringan — supaya perbandingannya tidak
         ikut melar saat pengunjung menyaring satu kategori saja. Batas
         bawah 4% dipakai agar jenis termurah tetap terlihat punya batang. */
      const lebar  = hargaMaks > 0 ? Math.max(4, Math.round(r.harga / hargaMaks * 100)) : 0;
      const juara  = r.harga === hargaMaks && hargaMaks > 0;

      html += '<tr>'
            +   '<td class="kol-jenis">'
            +     '<span class="hj-nama">' + esc(r.jenis) + '</span>'
            +     (pakaiGrup ? '' :
                    '<span class="hj-kat"><i class="fas ' + ikon(r.kategori)
                    + '" aria-hidden="true"></i>' + esc(r.kategori) + '</span>')
            +     (juara ? '<span class="hj-top">termahal</span>' : '')
            +   '</td>'
            +   '<td class="kol-bar">'
            +     '<span class="hb" style="--lebar:' + lebar + '%">'
            +       '<span class="' + kelasBatang + '"></span>'
            +     '</span>'
            +   '</td>'
            +   '<td class="right kol-harga">'
            +     '<span class="hh-utama">' + rupiah(r.harga) + '</span>'
            +     (berat > 0 ? '<span class="hh-kira">&asymp; ' + rupiah(r.harga * berat)
                               + ' / ' + angka(berat) + ' kg</span>' : '')
            +   '</td>'
            + '</tr>';
      return html;
    }).join('');

    pertamaKali = false;
    perbaruiHitung(baris.length);
  }

  /* Chip kategori dibangun dari data yang sama dengan tabelnya. Akibatnya
     kategori yang belum punya satu pun jenis sampah tidak akan pernah muncul
     sebagai chip, jadi tidak ada chip bernilai nol yang menyesatkan. */
  function bangunChip(){
    if (!chips) return;
    const jml = {};
    semua.forEach(r => { jml[r.kategori] = (jml[r.kategori] || 0) + 1; });

    const buat = (nilai, label, n, kelasIkon) =>
      '<button type="button" class="chip' + (kategoriAktif === nilai ? ' aktif' : '') + '"'
      + ' data-kat="' + esc(nilai) + '" aria-pressed="' + (kategoriAktif === nilai) + '">'
      + '<i class="fas ' + kelasIkon + '" aria-hidden="true"></i>'
      + esc(label) + '<span class="chip-jml">' + n + '</span></button>';

    chips.innerHTML = buat('semua', 'Semua', semua.length, 'fa-layer-group')
      + Object.keys(jml).sort((a,b) => a.localeCompare(b, 'id'))
          .map(k => buat(k, k, jml[k], ikon(k))).join('');
  }

  function perbaruiHitung(n){
    if (!hitung) return;
    hitung.textContent = (n === semua.length)
      ? semua.length + ' jenis sampah diterima. '
      : 'Menampilkan ' + n + ' dari ' + semua.length + ' jenis. ';
  }

  fetch('home.php?action=hargaSampah', { credentials:'same-origin' })
    .then(r => r.json())
    .then(rows => {
      // Nilai dari server dirapikan dulu supaya sisa fungsi tidak perlu
      // berjaga-jaga terhadap null atau angka berbentuk teks.
      semua = Array.isArray(rows) ? rows.map(r => ({
        jenis   : String(r.jenis ?? ''),
        harga   : Number(r.harga) || 0,
        kategori: String(r.kategori ?? 'Lainnya')
      })) : [];

      if (!semua.length){ pesan('Daftar harga belum tersedia'); return; }

      hargaMaks = semua.reduce((m, r) => Math.max(m, r.harga), 0);
      bangunChip();
      render();

      cari?.addEventListener('input', render);
      urut?.addEventListener('change', render);

      /* Karena kolom berat kini bertipe teks, penyaringan karakter dikerjakan
         sendiri: huruf dan tanda baca lain dibuang begitu diketik. Nilainya
         hanya ditulis ulang bila memang ada yang dibuang, supaya posisi
         kursor tidak melompat ke belakang pada pengetikan normal. */
      kgIsi?.addEventListener('input', () => {
        const bersih = kgIsi.value.replace(/[^\d.,]/g, '');
        if (bersih !== kgIsi.value) kgIsi.value = bersih;
        render();
      });
      chips?.addEventListener('click', e => {
        const tombol = e.target.closest('.chip');
        if (!tombol) return;
        kategoriAktif = tombol.dataset.kat || 'semua';
        bangunChip();
        render();
      });
    })
    .catch(() => pesan('Gagal memuat daftar harga'));
})();

// Leaflet Map (ambil titik dari DB via home.php?action=getPoints)
(function initMap(){
  const mapEl = document.getElementById('map');
  if (!mapEl) return;

  const defaultCenter = [-7.9539772, 110.1813977];
  const defaultZoom   = 11;

  const map = L.map('map', { scrollWheelZoom:false }).setView(defaultCenter, defaultZoom);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '© OpenStreetMap contributors',
    maxZoom: 20
  }).addTo(map);

  const layer  = L.layerGroup().addTo(map);
  const bounds = L.latLngBounds();

  const esc = s => String(s ?? '')
    .replace(/&/g,'&amp;').replace(/</g,'&lt;')
    .replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');

  fetch('home.php?action=getPoints', { credentials:'same-origin' })
    .then(r => r.json())
    .then(rows => {
      if (!Array.isArray(rows) || rows.length === 0) return;

      rows.forEach(p => {
        const lat = Number(p.lat), lng = Number(p.lng);
        if (isNaN(lat) || isNaN(lng)) return;

        const html = `
          <b>${esc(p.name || '')}</b><br/>
          ${p.type ? esc(p.type) + '<br/>' : ''}
          ${p.address ? esc(p.address) + '<br/>' : ''}
          ${p.phone ? '<small>☎ ' + esc(p.phone) + '</small><br/>' : ''}
          <a target="_blank" rel="noopener" href="https://www.google.com/maps?q=${lat},${lng}">Buka di Google Maps</a>
        `;
        L.marker([lat,lng]).addTo(layer).bindPopup(html);
        bounds.extend([lat,lng]);
      });

      // Jika ada titik, sesuaikan tampilan; jika tidak, tetap default
      if (bounds.isValid()) map.fitBounds(bounds.pad(0.2));
    })
    .catch(console.error);
})();

// Smooth scroll untuk anchor biasa
document.querySelectorAll('a[href^="#"]').forEach(a=>{
  a.addEventListener('click', (e)=>{
    const href = a.getAttribute('href');
    if (href === "#") return;
    const el = document.querySelector(href);
    if (!el) return;
    e.preventDefault();
    smoothScrollTo(href);
  });
});
