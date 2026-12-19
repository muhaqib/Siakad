<?php

namespace Database\Seeders;

use App\Models\Krs;
use App\Models\Mahasiswa;
use App\Models\OnlineEnrollment;
use App\Models\OnlineSession;
use App\Models\User;
use Illuminate\Database\Seeder;

class OnlineLearningSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $session = OnlineSession::factory()->create();
        $kelas = $session->pertemuan->jadwalKuliah->kelas;
        $student = Mahasiswa::factory()->create(['prodi_id' => $kelas->dosen->prodi_id]);
        $krs = Krs::create(['mahasiswa_id' => $student->id, 'tahun_akademik_id' => $kelas->tahun_akademik_id, 'status' => 'approved']);
        $krs->krsDetail()->create(['kelas_id' => $kelas->id]);
        OnlineEnrollment::factory()->create(['kelas_id' => $kelas->id, 'mahasiswa_id' => $student->id, 'linked_by' => User::factory()->create(['role' => 'superadmin'])->id]);
    }
}
