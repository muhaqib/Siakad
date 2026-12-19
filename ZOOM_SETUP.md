# Konfigurasi kuliah online Zoom

## Akun dan izin

Gunakan Server-to-Server OAuth milik akun kampus dan host berlisensi Pro atau lebih tinggi. Isi `.env` menggunakan variabel pada `.env.example`: `ZOOM_ACCOUNT_ID`, `ZOOM_CLIENT_ID`, `ZOOM_CLIENT_SECRET`, `ZOOM_WEBHOOK_SECRET`, dan `ZOOM_HOST_ID` (user ID atau email host). Jangan memasukkan secret ke Blade atau JavaScript.

Implementasi awal memakai satu host kampus. Pastikan izin host, registrasi meeting, laporan peserta, dan jumlah meeting bersamaan benar-benar tersedia pada akun. `ZOOM_MAX_CONCURRENT_MEETINGS=1` adalah batas konservatif aplikasi; ubah hanya setelah admin Zoom memverifikasi kemampuan host. Sesi bertabrakan ditahan dan ditampilkan untuk penanganan admin. Host perlu menekan **Mulai Zoom (host)**; scheduler tidak membuka aplikasi Zoom.

Untuk app dengan scopes klasik, operasi ini memerlukan `meeting:write:admin` dan `meeting:read:admin`. Bila Marketplace memakai granular scopes, aktifkan izin admin untuk operasi berikut sesuai katalog akun:

- Membuat, membaca, memperbarui, menghapus, dan mendaftar meeting host.
- Menambahkan, membaca, dan mendaftar registrant meeting.
- Mendaftar past meeting instances (`meeting:read:list_past_instances:admin`).
- Membaca past meeting details (`meeting:read:past_meeting:admin`).
- Mendaftar past participants (`meeting:read:list_past_participants:admin`).

API peserta yang dipakai adalah `/past_meetings/{uuid}/participants`, bukan Reports API, sehingga `report:read:admin` tidak dipakai oleh implementasi ini. Request menyertakan `include_fields=registrant_id`. Aktifkan **Show one person meetings and webinars on Dashboard and Reports** agar sesi yang hanya dihadiri host juga dapat direkonsiliasi. Jangan mengaktifkan presensi otomatis di produksi sebelum pengujian akun staging membuktikan registrant ID dan interval peserta tersedia.

Rujukan: [Meetings API](https://developers.zoom.us/docs/api/meetings/) dan [Meetings Webhooks](https://developers.zoom.us/docs/api/meetings/events/).

## Webhook dan worker

Di Event Subscriptions app Zoom, arahkan endpoint HTTPS publik ke path **`/zoom/webhook`** pada domain aplikasi. Daftarkan:

- `meeting.participant_joined`
- `meeting.participant_left`
- `meeting.ended`

Endpoint mendukung URL validation challenge, memverifikasi HMAC terhadap body asli serta timestamp maksimal 300 detik, dan menyimpan event terenkripsi sebelum memasukkan pekerjaan ke queue. Sinkronkan jam server dengan NTP. Waiting room tidak dihitung; jangan memakai event waiting room sebagai participant joined.

Set `DB_QUEUE_RETRY_AFTER=240` untuk queue database (atau `REDIS_QUEUE_RETRY_AFTER=240` untuk Redis). Gunakan koneksi queue asinkron (`ZOOM_QUEUE_CONNECTION=database`, atau Redis yang telah dikonfigurasi). Jangan gunakan driver `sync`. Setelah backup dan review migration, jalankan:

```sh
php artisan migrate --no-interaction
php artisan config:cache
php artisan queue:work database --tries=5 --timeout=180
```

Gunakan process supervisor untuk worker. Jika memilih Redis, ganti argumen koneksi worker. Pastikan `retry_after` koneksi lebih panjang daripada timeout worker agar satu pekerjaan tidak dijalankan dua worker sekaligus. Gunakan shared cache yang mendukung atomic locks pada deployment dengan beberapa server. Pertahankan `APP_KEY` karena payload event dan tautan privat dienkripsi dengannya.

Tambahkan cron scheduler standar Laravel (ganti path absolut proyek):

```cron
* * * * * cd /path/siakad && php artisan schedule:run >> /dev/null 2>&1
```

Task `zoom.sync` berjalan setiap lima menit untuk persiapan meeting, pembaruan durasi sementara, serta rekonsiliasi sampai tujuh hari setelah sesi. Tombol **Sinkronkan ulang** dapat digunakan setelahnya. Tidak ada perubahan dependency atau reset database.

## Alur penggunaan

1. Admin membuka **Data Kelas → Peserta Online**, memilih peserta dengan KRS disetujui pada semester kelas, lalu menetapkan mulai/akhir penautan dalam WIB.
2. Dosen membuat pertemuan akademik lewat alur lama. Admin/dosen menekan **Siapkan Zoom** pada pertemuan tersebut. Waktu disimpan mengikuti `config('app.timezone')` proyek; tampilan dan input selalu WIB, API Zoom memakai waktu UTC.
3. Mahasiswa melihat kartu dashboard untuk sesi dua hari terakhir sampai 30 hari mendatang. Tombol masuk tersedia dari 15 menit sebelum mulai sampai akhir sesi. Mahasiswa harus menyetujui ketentuan; registrasi menghasilkan tautan individual. Membuka tautan tidak mencatat hadir.
4. Peserta sesi dikunci saat mulai. Mengakhiri atau mengganti penautan mempertahankan roster pertemuan yang sudah dimulai dan audit sebelumnya. Persetujuan peserta tetap disimpan meskipun penautan berakhir sebelum sesi dimulai.
5. Durasi menggunakan gabungan interval Zoom pada jendela jadwal. Status interval terbuka ditandai sementara dan diperbarui periodik. Event keluar yang hilang diperbaiki menggunakan laporan Zoom, termasuk menurunkan Hadir Online sementara jika bukti akhirnya kurang dari 30 menit.
6. Setelah jadwal berakhir, sistem menunggu setidaknya 10 menit. Finalisasi Alpa memerlukan semua halaman laporan, interval lengkap, identitas jelas, meeting tidak sedang berjalan, serta dua pembacaan laporan identik terpisah setidaknya 10 menit. Stabilitas laporan adalah perlindungan terhadap keterlambatan data, bukan jaminan dari Zoom bahwa laporan tidak akan berubah. Bukti terlambat tetap direkonsiliasi dan diaudit.
7. Sesi dibatalkan/libur tidak menghasilkan Alpa. Jadwal atau gabungan pelaksanaan aktual kurang dari 30 menit memerlukan penanganan dosen. Meeting yang dimulai ulang memakai UUID pelaksanaan terpisah; interval digabung hanya dalam jendela sesi akademik yang sama.
8. Perubahan jadwal sebelum sesi dimulai diperbarui ke Zoom melalui queue. Setelah ada mahasiswa yang menyetujui ketentuan, batalkan dan buat pertemuan pengganti agar histori akses tetap jelas. Pembatalan juga mengantrekan penghapusan meeting Zoom. Jangan membatalkan dan menjadwalkan ulang bersamaan sebelum worker menyelesaikan pembatalan.

## Verifikasi dan koreksi

Presensi final tetap berada pada tabel `presensi`: `status=hadir`, `method=online`, ditampilkan sebagai **Hadir Online**. Rekap menghitungnya sebagai hadir. Pertemuan pengganti juga dihitung sebagai pertemuan terlaksana. Form presensi offline melewati peserta online agar tidak menimpa hasil otomatis.

Nama tampilan Zoom dan email yang tidak diverifikasi tidak dipakai untuk pencocokan otomatis. Registrant ID merupakan jalur utama. Jika laporan tidak menyediakan identitas yang cocok, admin/dosen mendapat daftar **Perlu Verifikasi**. Mereka dapat memeriksa registrasi melalui API atau memetakan satu identitas pelaksanaan dari laporan ke mahasiswa dengan alasan wajib. Pemetaan manual melekat pada UUID, ID peserta, dan waktu masuk; tidak diterapkan global. Bila ID pelaksanaan peserta juga tidak tersedia, gunakan koreksi presensi dengan alasan.

Izin/Sakit yang sudah tercatat, presensi offline, dan koreksi manual tidak ditimpa job. Catatan pelanggaran termasuk kamera dapat dimasukkan pada alasan/catatan koreksi. Persetujuan bukan bukti kamera menyala; implementasi ini tidak memeriksa video peserta.

Jika request membuat meeting timeout, job tidak membuat meeting kedua. Sinkronisasi berikutnya mencari meeting dengan penanda pertemuan dan waktu yang sama. Jika tidak ditemukan secara pasti, admin harus memeriksa akun Zoom; jangan menganggap meeting tidak pernah dibuat. Gangguan API, registrasi gagal, interval tidak lengkap, atau identitas ambigu menahan finalisasi Alpa.

## Pengujian staging

```sh
php artisan test --compact tests/Feature/OnlineLearningTest.php tests/Feature/Dosen/PertemuanTest.php tests/Feature/Admin/LaporanAbsensiTest.php
```

Pengujian otomatis memakai HTTP fake; koneksi akun kampus belum terbukti oleh pengujian tersebut. Di staging dengan kredensial nyata, buktikan:

- Challenge dan event bertanda tangan diterima melalui HTTPS dan diproses worker.
- Host berlisensi dapat membuat/memulai meeting dan registrasi individual berhasil; mahasiswa tidak melihat start URL atau tautan peserta lain.
- Akun mengembalikan registrant ID, waktu masuk/keluar, semua halaman laporan, dan data meeting satu peserta.
- Peserta 29:59, tepat 30:00, reconnect 20+10 menit, dan dua perangkat menghasilkan presensi yang benar.
- Waiting room, masuk sebelum jadwal, restart meeting, keterlambatan laporan, dan webhook keluar yang hilang direkonsiliasi dengan benar.
- Jadwal bertabrakan sesuai batas host, pembatalan, penjadwalan ulang, batas fakultas, akses dosen lain, serta mahasiswa tanpa penautan ditangani dengan benar.
- API yang ditolak/tidak lengkap tidak menghasilkan Alpa; koreksi dosen/Izin/Sakit tetap terlindungi.

Migration sudah diterapkan pada lingkungan lokal; database produksi tidak diubah. Tinjau dan jalankan pada proses deployment yang biasa digunakan proyek.

Factory tersedia untuk model pendukung. `OnlineLearningSeeder` opsional hanya bekerja pada lingkungan `local`/`testing`, membuat kelas baru dengan KRS disetujui tanpa meeting Zoom atau presensi simulasi. Seeder ini tidak dipanggil otomatis oleh `DatabaseSeeder`.
