/* ===========================================================
   tema.js — Pengatur mode terang / gelap untuk seluruh situs

   Pasangan dari tema.css. Dimuat di akhir <body>; bagian yang
   MENERAPKAN tema sudah dijalankan lebih dulu oleh potongan kecil
   di dalam <head> setiap halaman, supaya tidak ada kedipan putih
   sebelum halaman digambar.

   Pilihan pengguna disimpan di localStorage dengan kunci "tema":
     "gelap"  -> paksa gelap
     "terang" -> paksa terang
     (kosong) -> ikuti pengaturan sistem operasi
   =========================================================== */
(function () {
  'use strict';

  var KUNCI = 'tema';

  function sistemGelap() {
    try { return window.matchMedia('(prefers-color-scheme: dark)').matches; }
    catch (e) { return false; }
  }

  function tersimpan() {
    try { return localStorage.getItem(KUNCI); } catch (e) { return null; }
  }

  function temaAktif() {
    var t = tersimpan();
    if (t === 'gelap' || t === 'terang') return t;
    return sistemGelap() ? 'gelap' : 'terang';
  }

  /* Menempelkan class ke <html>. Class dipasang di <html>, bukan
     <body>, karena hanya elemen itu yang sudah ada saat potongan
     <head> berjalan — dan seluruh aturan .dark-mode milik AdminLTE
     berupa selector keturunan, sehingga tetap berlaku dari sana.
     <body> ikut ditandai bila sudah ada, untuk aturan AdminLTE yang
     menata elemen pembawa class itu sendiri. */
  function terapkan(tema) {
    var gelap = (tema === 'gelap');
    var h = document.documentElement;
    h.classList.toggle('tema-gelap', gelap);
    h.classList.toggle('dark-mode', gelap);
    if (document.body) document.body.classList.toggle('dark-mode', gelap);

    document.querySelectorAll('.tombol-tema').forEach(function (b) {
      b.setAttribute('data-tema', tema);
      b.setAttribute('aria-pressed', gelap ? 'true' : 'false');
      b.title = gelap ? 'Ganti ke mode terang' : 'Ganti ke mode gelap';
      b.setAttribute('aria-label', b.title);
      var ikon = b.querySelector('i');
      if (ikon) ikon.className = gelap ? 'fas fa-sun' : 'fas fa-moon';
      else b.textContent = gelap ? '☀' : '☾';
    });
  }

  function ganti() {
    var baru = (temaAktif() === 'gelap') ? 'terang' : 'gelap';
    try { localStorage.setItem(KUNCI, baru); } catch (e) {}
    terapkan(baru);
  }

  function pasang() {
    terapkan(temaAktif());
    document.querySelectorAll('.tombol-tema').forEach(function (b) {
      b.addEventListener('click', function (e) { e.preventDefault(); ganti(); });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', pasang);
  } else {
    pasang();
  }

  /* Bila pengguna belum pernah memilih sendiri, ikuti perubahan
     pengaturan sistem secara langsung. */
  try {
    window.matchMedia('(prefers-color-scheme: dark)')
      .addEventListener('change', function () { if (!tersimpan()) terapkan(temaAktif()); });
  } catch (e) {}

  window.gantiTema = ganti;
})();
