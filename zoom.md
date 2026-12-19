Kamu bekerja pada proyek SIAKAD Laravel kami yang sudah berjalan. Implementasikan fitur peserta kuliah online dengan integrasi Zoom dan presensi otomatis. Pelajari struktur kode, database, autentikasi, jadwal, KRS/peserta kelas, dan presensi yang sudah ada sebelum mengubah kode.

Tujuan:
Mahasiswa tetap berada pada kelas mata kuliah yang sama dengan mahasiswa offline. Admin cukup menautkan mahasiswa tertentu sebagai peserta online pada kelas tersebut. Mahasiswa yang ditautkan mendapat akses Zoom di dashboard. Jika mengikuti kuliah minimal 30 menit, status pada absensi kelas yang sudah ada menjadi “Hadir Online”. Jika sampai batas waktu perkuliahan belum memenuhi 30 menit, status menjadi “Alpa” setelah sinkronisasi selesai.

Pertahankan alur presensi offline yang sudah berjalan. Buat tampilan dan pengaturan sesederhana mungkin.

1. PENAUTAN PESERTA ONLINE

- Tambahkan pengaturan “Peserta Online” pada halaman pengelolaan kelas mata kuliah.
- Admin dapat mencari dan memilih satu atau beberapa mahasiswa dari daftar peserta kelas yang sah.
- Penautan berlaku per mahasiswa, per kelas mata kuliah, dan per semester. Jangan mengubah status mahasiswa secara global.
- Jangan memindahkan mahasiswa dari kelas asal atau membuat kelas akademik duplikat.
- Cegah penautan ganda.
- Simpan siapa yang menautkan, waktu penautan, serta tanggal mulai/akhir berlaku.
- Admin dapat mengakhiri penautan agar mahasiswa mengikuti perkuliahan offline kembali.
- Perubahan penautan hanya memengaruhi pertemuan berikutnya, tidak menulis ulang histori presensi.
- Gunakan struktur relasi yang sudah ada jika memungkinkan.

2. JADWAL DAN SESI ZOOM

- Setiap pertemuan kuliah memiliki sesi online yang terhubung dengan kelas, tanggal, jam mulai, dan jam selesai.
- Gunakan zona waktu Asia/Jakarta untuk tampilan dan penjadwalan; simpan waktu secara konsisten sesuai standar proyek.
- Sediakan integrasi Zoom API untuk membuat meeting dari jadwal perkuliahan.
- Pembuatan meeting harus idempotent: pengulangan job tidak boleh membuat meeting duplikat.
- Jika proyek sudah memiliki kolom atau integrasi meeting Zoom, kembangkan yang sudah ada.
- Jika tautan Zoom digunakan berulang, setiap pelaksanaan kuliah harus tetap memiliki identitas sesi tersendiri. Gunakan UUID pelaksanaan meeting Zoom untuk membedakan data kehadirannya, bukan hanya meeting ID berulang.
- Jangan menggabungkan presensi dari tanggal atau sesi berbeda.
- Tangani perubahan jadwal, pembatalan, dan kuliah pengganti.
- Pertemuan yang dibatalkan tidak menghasilkan Alpa.
- Jika waktu yang tersedia kurang dari 30 menit, tampilkan peringatan kepada admin/dosen dan minta penanganan sesi tersebut; jangan otomatis membuat seluruh peserta Alpa.
- Pembuatan meeting terjadwal tidak berarti aplikasi Zoom atau meeting otomatis dibuka oleh host. Sediakan tindakan memulai meeting bagi host yang berwenang.

3. DASHBOARD MAHASISWA

Untuk mahasiswa yang ditautkan sebagai peserta online, tampilkan kartu perkuliahan berisi:

- Mata kuliah dan kelas.
- Nama dosen.
- Tanggal serta jam kuliah.
- Status sesi.
- Total durasi kehadiran yang sudah tercatat.
- Status presensi.
- Tombol “Ikuti Kuliah Online”.

Tombol masuk tersedia mulai 15 menit sebelum jadwal hingga batas akhir sesi. Waktu sebelum kuliah dimulai tidak dihitung sebagai durasi hadir.

Tampilkan pesan yang jelas jika meeting belum siap, jadwal berubah, sesi selesai, atau integrasi sedang bermasalah.

4. PERSYARATAN SEBELUM MASUK

Sebelum mengarahkan mahasiswa ke Zoom, tampilkan dialog persyaratan:

- Wajib menyalakan kamera selama mengikuti perkuliahan, kecuali mendapat izin dosen.
- Menggunakan identitas sendiri.
- Mengikuti kuliah dengan tertib.
- Total kehadiran minimal 30 menit agar tercatat “Hadir Online”.
- Membuka tautan saja tidak dihitung hadir.
- Jika koneksi terputus, masuk kembali; durasi kehadiran akan dijumlahkan.

Tambahkan checkbox:
“Saya telah membaca dan menyetujui ketentuan perkuliahan online.”

Tombol “Setuju dan Masuk Zoom” aktif setelah dicentang.

Simpan persetujuan per mahasiswa per sesi, waktu persetujuan, dan versi ketentuan. Validasi persetujuan di server, bukan hanya di frontend.

Persetujuan ini bukan bukti kamera benar-benar menyala. Jangan menampilkan indikator “kamera terverifikasi” atau menghitung durasi kamera tanpa integrasi yang memang mendukungnya. Tahap awal, pemeriksaan kamera dilakukan oleh dosen dengan fasilitas catatan/koreksi presensi.

5. PENCOCOKAN IDENTITAS ZOOM

Ini merupakan syarat utama sebelum presensi otomatis diaktifkan.

- Jangan mencocokkan peserta hanya dari nama tampilan Zoom.
- Jangan menganggap mahasiswa hadir hanya karena menekan tombol masuk.
- Pelajari kemampuan Zoom dan hak akses akun yang tersedia.
- Utamakan registrasi Zoom per mahasiswa dengan registrant ID dan tautan peserta individual, jika didukung konfigurasi meeting dan akun.
- Jika memakai email, gunakan email Zoom yang telah ditautkan dan diverifikasi; tangani kondisi email tidak tersedia.
- Simpan pemetaan identitas Zoom ke mahasiswa dan sesi.
- Jangan menebak identitas jika data ambigu.
- Peserta yang tidak dapat dicocokkan masuk daftar “Perlu Verifikasi” untuk admin/dosen dan tidak otomatis menghasilkan presensi mahasiswa lain.
- Jika persyaratan akun Zoom belum mendukung pemetaan yang dapat diandalkan, jelaskan batasannya secara konkret dan jangan membuat pencocokan palsu seolah berhasil.
- Tautan peserta bersifat pribadi; jangan tampilkan tautan peserta mahasiswa lain.

6. PENCATATAN KEHADIRAN

Integrasikan webhook Zoom yang relevan, termasuk:

- meeting.participant_joined
- meeting.participant_left
- meeting.ended

Catat sesi masuk/keluar peserta dan hitung durasi dengan aturan:

- Ambang hadir adalah 1.800 detik atau 30 menit.
- Hitung hanya waktu ketika mahasiswa benar-benar berada di meeting pada jendela waktu perkuliahan yang sah.
- Waktu di waiting room tidak dihitung.
- Waktu sebelum jadwal mulai dan setelah jadwal selesai tidak dihitung.
- Jika mahasiswa keluar lalu masuk kembali, jumlahkan interval kehadirannya dalam sesi yang sama.
- Gabungkan interval yang bertumpang tindih agar dua perangkat tidak menggandakan durasi.
- Jangan membulatkan 29 menit 59 detik menjadi 30 menit.
- Ketika mencapai 30 menit, tulis status “Hadir Online” pada presensi kelas yang sudah ada.
- Untuk peserta yang masih berada di meeting, gunakan job periodik agar status dapat berubah setelah 30 menit tanpa harus menunggu peserta keluar.
- Perhitungan sementara dari interval yang belum tertutup harus direkonsiliasi dengan data Zoom. Jangan menganggap peserta terus hadir sampai sesi berakhir jika webhook keluar hilang.
- Durasi di browser, timer JavaScript, dan waktu sejak tombol diklik bukan sumber kebenaran kehadiran.

7. STATUS DAN FINALISASI

Pisahkan status proses integrasi dari status akademik akhir.

Selama sesi berlangsung:

- Belum masuk.
- Sedang mengikuti.
- Hadir Online jika ambang sudah terpenuhi.
- Perlu Verifikasi jika identitas atau data bermasalah.

Setelah jadwal berakhir:

- Tutup jendela perhitungan kehadiran.
- Lakukan rekonsiliasi dengan API peserta/laporan Zoom yang tersedia.
- Beri jeda sinkronisasi awal, misalnya 10 menit, dengan retry terkontrol karena data Zoom dapat terlambat.
- Setelah data dinyatakan lengkap, peserta yang memenuhi 30 menit mendapat “Hadir Online”.
- Peserta yang tidak memenuhi ambang atau tidak masuk mendapat “Alpa”.
- Jangan menimpa Izin/Sakit yang sudah disahkan atau koreksi manual dosen.
- Jika Zoom/API bermasalah, identitas belum terpetakan, atau data belum lengkap, tampilkan “Menunggu Sinkronisasi” atau “Perlu Verifikasi”. Jangan otomatis menjadikan masalah teknis sebagai Alpa.
- Jika data terlambat membuktikan durasi mencukupi, koreksi Alpa otomatis menjadi Hadir Online dengan catatan audit. Jangan menimpa koreksi manual.
- Jika meeting berakhir lebih awal atau dimulai ulang, jangan langsung memfinalisasi seluruh kelas. Hubungkan pelaksanaan meeting yang sah dengan sesi dan tangani berdasarkan batas waktu sesi.
- Dosen/admin dapat mengoreksi hasil dengan alasan yang wajib diisi.

8. INTEGRASI PRESENSI KELAS

- Gunakan sumber data presensi akademik yang sudah ada.
- Jangan membuat dua sumber presensi final yang saling berbeda.
- Jika sistem sudah memiliki status “Hadir”, pertimbangkan status hadir dengan atribut metode “online”, lalu tampilkan sebagai “Hadir Online”.
- Sesuaikan dengan arsitektur proyek agar rekap, persentase kehadiran, dan syarat ujian menghitung “Hadir Online” sebagai hadir.
- Gunakan tabel pendukung untuk event Zoom dan interval kehadiran, bukan sebagai pengganti presensi akademik.
- Cegah pencatatan offline dan online ganda untuk mahasiswa pada pertemuan yang sama.
- Tampilkan label “Peserta Online”, durasi, dan hasil presensi pada daftar absensi kelas.
- Mahasiswa offline tetap menggunakan alur yang sudah ada.

9. HALAMAN DOSEN/ADMIN

Pada halaman pertemuan, tampilkan ringkas:

- Nama/NIM.
- Mode perkuliahan.
- Waktu masuk pertama dan keluar terakhir.
- Total durasi.
- Status presensi.
- Status sinkronisasi bila bermasalah.

Sediakan:

- Kelola peserta online.
- Sinkronkan ulang.
- Verifikasi peserta yang belum cocok.
- Koreksi presensi dengan alasan.
- Catatan pelanggaran ketentuan, termasuk kamera.

Jangan memenuhi halaman utama dengan payload webhook, token, atau detail teknis. Letakkan diagnosis teknis pada area admin yang sesuai.

10. KEAMANAN DAN KEANDALAN

- Gunakan autentikasi Zoom yang sesuai; Server-to-Server OAuth untuk akun kampus sendiri bila cocok dengan struktur akun.
- Simpan secret di konfigurasi server dan jangan kirim ke frontend.
- Validasi signature dan timestamp webhook serta tangani validasi endpoint Zoom sesuai dokumentasi resmi.
- Proses webhook melalui queue; respons endpoint harus cepat.
- Tangani pengiriman webhook duplikat, terlambat, tidak berurutan, dan percobaan ulang.
- Terapkan unique constraint, transaksi, dan penguncian yang diperlukan untuk mencegah presensi ganda.
- Jika event ambigu atau interval tidak lengkap, gunakan rekonsiliasi; jangan mengarang durasi.
- Batasi akses: mahasiswa hanya mengakses kelas yang diikuti dan ditautkan online; dosen hanya kelas yang diajar; admin sesuai izin.
- Jangan mengekspos start_url host kepada mahasiswa.
- Rahasiakan token dan tautan peserta dari log umum.
- Tampilkan kesalahan yang mudah dipahami ketika API gagal.
- Verifikasi dukungan paket, scopes, registrasi, laporan peserta, dan batas meeting bersamaan pada akun Zoom yang digunakan. Jangan mengasumsikan semua fitur tersedia.

11. PENGUJIAN PENTING

Buktikan dengan pengujian yang sesuai proyek bahwa:

- Mahasiswa yang tidak ditautkan tidak mendapat akses online.
- Klik tautan tanpa masuk Zoom tidak menghasilkan hadir.
- Durasi 29 menit 59 detik belum hadir.
- Durasi tepat 30 menit menghasilkan Hadir Online.
- Kehadiran 20 menit ditambah 10 menit menghasilkan Hadir Online.
- Dua perangkat dan webhook duplikat tidak menggandakan durasi.
- Waiting room dan waktu di luar jadwal tidak dihitung.
- Sesi berbeda dengan meeting ID yang sama tidak tercampur.
- Data tidak lengkap dan gangguan API tidak langsung menghasilkan Alpa.
- Peserta di bawah 30 menit menjadi Alpa setelah finalisasi yang berhasil.
- Izin/Sakit dan koreksi manual tetap terlindungi.
- Pembatalan sesi tidak menghasilkan Alpa.
- Rekap lama tetap berfungsi untuk mahasiswa offline dan online.

12. CARA MENGERJAKAN

- Mulai dengan memeriksa kode dan skema yang sudah ada.
- Jelaskan singkat lokasi integrasi dan keputusan desain, lalu implementasikan.
- Gunakan pola Laravel, frontend, dan komponen UI yang sudah dipakai proyek.
- Jangan mengganti framework atau merombak modul lain.
- Tambahkan migration yang menjaga data lama; jangan menghapus atau mereset database.
- Gunakan service/job yang jelas tanpa arsitektur berlebihan.
- Implementasikan alur lengkap, bukan mockup atau simulasi presensi.
- Jika kredensial belum tersedia, selesaikan kode dan pengaturannya, lalu jelaskan konfigurasi yang masih dibutuhkan. Jangan mengklaim integrasi langsung telah teruji.
- Sertakan panduan singkat konfigurasi Zoom, endpoint webhook, scopes, cron Scheduler, queue worker, dan pengujian di lingkungan staging.
- Laporkan perubahan, hasil pengujian, serta batasan yang benar-benar ditemukan.

Kriteria selesai:
Admin dapat menautkan mahasiswa online tanpa memindahkan kelas; mahasiswa melihat akses di dashboard, menyetujui ketentuan, masuk Zoom, dan durasi sebenarnya masuk ke presensi kelas. Minimal 30 menit menghasilkan “Hadir Online”; kurang dari 30 menit menghasilkan “Alpa” setelah sesi selesai dan sinkronisasi berhasil.
