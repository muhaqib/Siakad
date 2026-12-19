<?php

namespace Database\Factories;

use App\Models\Dosen;
use App\Models\JadwalKuliah;
use App\Models\Kelas;
use App\Models\MataKuliah;
use App\Models\OnlineSession;
use App\Models\Pertemuan;
use App\Models\TahunAkademik;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OnlineSession> */
class OnlineSessionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'pertemuan_id' => function (): int {
                $dosen = Dosen::factory()->create();
                $course = MataKuliah::create(['kode_mk' => fake()->unique()->bothify('ON####'), 'nama_mk' => 'Kuliah Online', 'sks' => 2, 'semester' => 1, 'prodi_id' => $dosen->prodi_id]);
                $kelas = Kelas::create(['mata_kuliah_id' => $course->id, 'dosen_id' => $dosen->id, 'tahun_akademik_id' => TahunAkademik::factory()->create()->id, 'nama_kelas' => 'Online Demo', 'kapasitas' => 30]);
                $jadwal = JadwalKuliah::create(['kelas_id' => $kelas->id, 'hari' => 'Senin', 'jam_mulai' => '08:00', 'jam_selesai' => '10:00']);

                return Pertemuan::create(['jadwal_kuliah_id' => $jadwal->id, 'pertemuan_ke' => 1, 'tanggal' => now()->addDay()->toDateString(), 'materi' => 'Pengantar', 'status' => 'terlaksana'])->id;
            },
            'starts_at' => now()->addDay()->setTime(8, 0),
            'ends_at' => now()->addDay()->setTime(10, 0),
            'state' => 'pending',
        ];
    }
}
