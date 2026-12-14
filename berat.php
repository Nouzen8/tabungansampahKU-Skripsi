<?php
/* Berat setoran dalam kilogram dengan dua angka desimal (mis. 2,5 kg).
 *
 * Masukan dari uji penerimaan pengguna 12 Desember 2026: pengepul
 * menimbang sampah dalam pecahan kilogram, sedangkan sistem sebelumnya
 * hanya menerima bilangan bulat.
 *
 * Berat diolah sebagai bilangan bulat perseratus kilogram (2,35 kg = 235)
 * agar tidak ada galat pecahan biner. Nilai rupiah setiap setoran
 * dibulatkan ke rupiah terdekat (setengah ke atas), sama persis dengan
 * ROUND(jumlah_setoran * harga_satuan) di MySQL. Dengan begitu saldo yang
 * ditambahkan saat setoran sama dengan nilai yang dihitung ulang oleh
 * mutasi saldo dan laporan.
 */

const BERAT_MAKS_PERSERATUS = 9999999999; // batas DECIMAL(10,2)

/** "2,5" / "2.35" / "4" -> 250 / 235 / 400; null bila tidak sah. */
function berat_ke_perseratus($masukan): ?int {
  $s = str_replace(',', '.', trim((string)$masukan));
  if (!preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/', $s, $m)) return null;
  $desimal = isset($m[2]) ? str_pad($m[2], 2, '0') : '00';
  $nilai = (int)$m[1] * 100 + (int)$desimal;
  if ($nilai <= 0 || $nilai > BERAT_MAKS_PERSERATUS) return null;
  return $nilai;
}

/** Nilai kolom DECIMAL dari basis data ("2.50") -> 250. */
function berat_db_ke_perseratus($nilaiDb): int {
  $b = berat_ke_perseratus($nilaiDb);
  return $b ?? 0;
}

/** 235 -> "2.35", untuk disimpan ke kolom DECIMAL. */
function perseratus_ke_teks(int $b): string {
  return intdiv($b, 100) . '.' . str_pad((string)($b % 100), 2, '0', STR_PAD_LEFT);
}

/** Nilai rupiah setoran: berat x harga, dibulatkan ke rupiah terdekat. */
function nilai_setoran(int $beratPerseratus, int $harga): int {
  return intdiv($beratPerseratus * $harga + 50, 100);
}
