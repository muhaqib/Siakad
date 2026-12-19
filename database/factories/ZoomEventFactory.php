<?php

namespace Database\Factories;

use App\Models\ZoomEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ZoomEvent> */
class ZoomEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'fingerprint' => hash('sha256', fake()->uuid()),
            'meeting_id' => '123456789',
            'instance_uuid' => fake()->uuid(),
            'payload' => ['event' => 'meeting.participant_joined', 'event_ts' => now()->getTimestampMs(), 'payload' => ['object' => ['id' => '123456789', 'uuid' => fake()->uuid(), 'participant' => ['user_id' => 'device', 'registrant_id' => 'registrant', 'join_time' => now()->toIso8601String()]]]],
        ];
    }
}
