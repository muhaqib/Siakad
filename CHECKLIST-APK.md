# Checklist APK SIAKAD

Laravel tetap mengelola login, hak akses, data dan proses akademik. Rencana awal memakai PWA dan Trusted Web Activity (TWA) untuk mahasiswa dengan tampilan desktop tetap tersedia.

Centang langkah hanya setelah verifikasi berhasil. Catat bukti uji atau kendala di bawah tahap terkait. Buka kembali langkah jika pengujian berikutnya menemukan regresi.

## 1. Pemeriksaan awal

- [x] 01. Periksa rute dashboard dan pemisahan akses berdasarkan peran di routes/web.php dan routes/mahasiswa/dashboard.php.
- [x] 02. Periksa navigasi bawah dan menu mahasiswa di resources/views/layouts/app.blade.php.
- [x] 03. Jalankan tes navigasi mahasiswa sebagai acuan sebelum perubahan.
- [x] 04. Inventarisasi berkas PWA dan alat Android lokal.

Pada 23 Desember 2026, tests/Feature/Mahasiswa/MobileNavigationTest.php lulus dengan 3 tes dan 23 asersi. Skripsi dan KP memang hanya muncul di menu desktop sesuai tes. Android SDK dan adb tersedia. Perintah bubblewrap belum ditemukan di PATH. Manifest PWA dan service worker belum ditemukan di public atau resources.

## 2. Tampilan mahasiswa

- [x] 05. Uji login, dashboard dan menu pada lebar 360, 390, 768 dan 1280 piksel. Catat bagian yang terpotong atau tertutup navigasi.
- [x] 06. Perbaiki masalah yang ditemukan dan uji ulang navigasi, mode gelap dan tampilan desktop.
- [x] 07. Periksa jadwal, presensi, KRS, KHS, transkrip, pembayaran, LMS, tugas, biodata dan AI Advisor. Pertahankan cakupan menu yang sudah diuji.
- [x] 08. Tambahkan tes untuk perubahan dan jalankan Pest, Pint serta build frontend.

Pada 23 Desember 2026, Chrome headless memeriksa salinan HTML hasil render Laravel dengan data fiktif dan aset hasil build. Sebanyak 12 halaman × 4 lebar layar lolos pemeriksaan lebar halaman. Pada halaman mahasiswa, menu mobile, pergantian tema dan panel notifikasi juga diuji. Tombol tutup diperbesar dari 24 menjadi 44 piksel, ruang bawah mengikuti inset perangkat, dan judul panjang bisa menyusut. Pest meluluskan 81 tes dengan 278 asersi pada direktori Mahasiswa dan OnlineLearningTest. Pint dan build Vite berhasil. Pengujian Android fisik dan transaksi masih dijadwalkan pada tahap 5.

## 3. PWA

- [x] 09. Siapkan manifest, ikon, warna dan halaman awal. Uji pembukaan saat sudah login dan saat sesi berakhir.
- [x] 10. Tambahkan service worker dan halaman offline. Batasi cache aplikasi pada aset publik yang dipilih.
- [x] 11. Uji putus koneksi, sambung kembali, pembaruan versi, logout dan pergantian akun tanpa menampilkan data pengguna sebelumnya.
- [ ] 12. Uji instalasi dan pembukaan PWA di Android melalui HTTPS.

Pada 23 Desember 2026, 28 tes Pest lulus dengan 123 asersi termasuk login, logout dan pergantian akun mahasiswa ke dosen. Build Vite dan Pint berhasil. Chrome lokal dengan server uji menyimulasikan putus koneksi, tombol Coba lagi, respons 403 dan migrasi cache dari v0 ke v1. Cache SIAKAD hanya berisi /offline.html. Saat mengubah halaman offline, naikkan versi cache di public/sw.js.

Langkah 12 menunggu alamat HTTPS yang menyajikan versi ini dan perangkat Android. ADB belum mendeteksi perangkat dan belum ada emulator terkonfigurasi. Uji pemasangan dari Chrome, pembukaan dari ikon, login ulang serta pemulihan koneksi di Android.

## 4. APK uji coba

- [ ] 13. Tetapkan domain HTTPS, nama aplikasi, ID paket dan pengelola kunci penandatanganan bersama kampus.
- [ ] 14. Siapkan Bubblewrap, periksa JDK dan SDK, lalu buat proyek TWA.
- [ ] 15. Buat APK uji bertanda tangan. Simpan kunci dan kredensial di luar repositori.
- [ ] 16. Pasang Digital Asset Links di domain dan verifikasi aplikasi terbuka tanpa bilah alamat pada domain tersebut.

## 5. Pengujian Android

- [ ] 17. Uji login biasa, Google, tombol kembali, logout, sesi kedaluwarsa dan pembatasan peran.
- [ ] 18. Uji presensi sesuai alur yang tersedia, unggah tugas dan unduh PDF pada perangkat fisik.
- [ ] 19. Uji Midtrans di sandbox termasuk pembayaran berhasil, tertunda, dibatalkan dan kembali ke aplikasi.
- [ ] 20. Uji pada beberapa ukuran layar dan versi Android, lalu catat hasil uji coba terbatas mahasiswa dan perbaiki masalah yang menghambat rilis.

## 6. Distribusi setelah persetujuan kampus

- [ ] 21. Pilih distribusi langsung, Google Play atau keduanya. Siapkan versi rilis dan uji pembaruan dari versi sebelumnya.
- [ ] 22. Untuk distribusi langsung, verifikasi tanda tangan APK dan uji instalasi dari kanal resmi kampus.
- [ ] 23. Untuk Google Play, siapkan AAB, verifikasi sertifikat Play App Signing di Digital Asset Links dan uji melalui jalur internal.
- [ ] 24. Publikasikan melalui kanal yang disetujui dan pantau masalah login, presensi serta pembayaran.

## Pengembangan lanjutan

- [ ] 25. Uji notifikasi dengan persetujuan pengguna dan pastikan langganan terputus saat logout.
- [ ] 26. Audit dan optimalkan alur dosen sebelum memperluas uji coba.
