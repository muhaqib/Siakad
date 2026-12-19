<?php

namespace Database\Factories;

use App\Models\Mahasiswa;
use App\Models\OnlineParticipant;
use App\Models\OnlineSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OnlineParticipant> */
class OnlineParticipantFactory extends Factory
{
    public function definition(): array
    {
        return ['online_session_id' => OnlineSession::factory(), 'mahasiswa_id' => Mahasiswa::factory()];
    }
}
