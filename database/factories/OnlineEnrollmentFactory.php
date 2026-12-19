<?php

namespace Database\Factories;

use App\Models\Mahasiswa;
use App\Models\OnlineEnrollment;
use App\Models\OnlineSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OnlineEnrollment> */
class OnlineEnrollmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'kelas_id' => fn (): int => OnlineSession::factory()->create()->pertemuan->jadwalKuliah->kelas_id,
            'mahasiswa_id' => Mahasiswa::factory(),
            'linked_by' => User::factory()->state(['role' => 'superadmin']),
            'starts_at' => now(),
        ];
    }
}
