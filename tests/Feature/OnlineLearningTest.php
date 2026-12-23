<?php

use App\Jobs\ProcessZoomEvent;
use App\Jobs\SyncOnlineSession;
use App\Models\Dosen;
use App\Models\JadwalKuliah;
use App\Models\Kelas;
use App\Models\Krs;
use App\Models\Mahasiswa;
use App\Models\MataKuliah;
use App\Models\OnlineEnrollment;
use App\Models\OnlineParticipant;
use App\Models\OnlineSession;
use App\Models\Pertemuan;
use App\Models\Presensi;
use App\Models\TahunAkademik;
use App\Models\User;
use App\Models\ZoomEvent;
use App\Services\OnlineAttendanceService;
use App\Services\PresensiService;
use App\Services\ZoomService;
use Database\Seeders\OnlineLearningSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 7)->setTime(12, 0));
    $this->withoutVite();
    $this->dosen = Dosen::factory()->create();
    $mk = MataKuliah::create(['kode_mk' => 'ZOOM101', 'nama_mk' => 'Kuliah Online', 'sks' => 2, 'semester' => 1, 'prodi_id' => $this->dosen->prodi_id]);
    $this->kelas = Kelas::create(['mata_kuliah_id' => $mk->id, 'dosen_id' => $this->dosen->id, 'tahun_akademik_id' => TahunAkademik::factory()->create()->id, 'nama_kelas' => 'A', 'kapasitas' => 30]);
    $jadwal = JadwalKuliah::create(['kelas_id' => $this->kelas->id, 'hari' => 'Sabtu', 'jam_mulai' => '08:00', 'jam_selesai' => '10:00']);
    $this->meeting = Pertemuan::create(['jadwal_kuliah_id' => $jadwal->id, 'pertemuan_ke' => 1, 'tanggal' => '2026-11-07', 'materi' => 'Pengantar', 'status' => 'terlaksana']);
    $this->session = OnlineSession::create(['pertemuan_id' => $this->meeting->id, 'starts_at' => '2026-11-07 08:00:00', 'ends_at' => '2026-11-07 10:00:00', 'meeting_id' => '123', 'state' => 'ready']);
    $this->student = Mahasiswa::factory()->create();
    $krs = Krs::create(['mahasiswa_id' => $this->student->id, 'tahun_akademik_id' => $this->kelas->tahun_akademik_id, 'status' => 'approved']);
    $krs->krsDetail()->create(['kelas_id' => $this->kelas->id]);
    $this->participant = OnlineParticipant::factory()->create(['online_session_id' => $this->session->id, 'mahasiswa_id' => $this->student->id, 'registrant_id' => 'registered-1']);
    OnlineEnrollment::factory()->create(['kelas_id' => $this->kelas->id, 'mahasiswa_id' => $this->student->id, 'linked_by' => $this->dosen->user_id, 'starts_at' => '2026-11-01 00:00:00']);
    $this->attendance = app(OnlineAttendanceService::class);
});

it('calculates exact seconds with clipped union intervals', function (array $intervals, int $seconds) {
    expect($this->attendance->seconds($intervals, $this->session))->toBe($seconds);
})->with([
    '29 minutes 59 seconds' => [[['join_time' => '2026-11-07T08:00:00+07:00', 'leave_time' => '2026-11-07T08:29:59+07:00']], 1799],
    'exactly 30 minutes' => [[['join_time' => '2026-11-07T08:00:00+07:00', 'leave_time' => '2026-11-07T08:30:00+07:00']], 1800],
    'reconnect 20 plus 10' => [[['join_time' => '2026-11-07 08:00', 'leave_time' => '2026-11-07 08:20'], ['join_time' => '2026-11-07 09:00', 'leave_time' => '2026-11-07 09:10']], 1800],
    'two devices and duplicate' => [[['join_time' => '2026-11-07 08:00', 'leave_time' => '2026-11-07 08:20'], ['join_time' => '2026-11-07 08:10', 'leave_time' => '2026-11-07 08:30'], ['join_time' => '2026-11-07 08:00', 'leave_time' => '2026-11-07 08:20']], 1800],
    'outside schedule' => [[['join_time' => '2026-11-07 07:00', 'leave_time' => '2026-11-07 08:10'], ['join_time' => '2026-11-07 09:50', 'leave_time' => '2026-11-07 11:00']], 1200],
    'waiting room' => [[['join_time' => '2026-11-07 08:00', 'leave_time' => '2026-11-07 09:00', 'in_waiting_room' => true]], 0],
    'other date same meeting' => [[['join_time' => '2026-11-08 08:00', 'leave_time' => '2026-11-08 09:00']], 0],
    'missing leave' => [[['join_time' => '2026-11-07 08:00', 'leave_time' => null]], 0],
]);

it('writes hadir online at the exact threshold and counts it in existing recap', function () {
    $this->attendance->apply($this->session, [['registrant_id' => 'registered-1', 'join_time' => '2026-11-07 08:00', 'leave_time' => '2026-11-07 08:30']], true);
    $record = Presensi::firstOrFail();
    expect($record->status)->toBe('hadir')->and($record->getStatusLabel())->toBe('Hadir Online');
    expect(app(PresensiService::class)->getRekapPresensi($this->student->id, $this->kelas->id)['hadir'])->toBe(1);
});

it('does not infer absence until complete reconciliation', function () {
    $this->attendance->apply($this->session, [], false);
    $this->assertDatabaseCount('presensi', 0);
    $this->attendance->apply($this->session, [], true);
    $this->assertDatabaseHas('presensi', ['status' => 'alpa', 'method' => 'online']);
});

it('finalizes 29 minutes 59 seconds as alpa then corrects late automatic evidence', function () {
    $row = ['registrant_id' => 'registered-1', 'join_time' => '2026-11-07 08:00', 'leave_time' => '2026-11-07 08:29:59'];
    $this->attendance->apply($this->session, [$row], true);
    expect(Presensi::first()->status)->toBe('alpa');
    $row['leave_time'] = '2026-11-07 08:30:00';
    $this->attendance->apply($this->session, [$row], true);
    expect(Presensi::first()->status)->toBe('hadir')->and(Presensi::first()->online_audit)->toHaveCount(2);
});

it('protects approved excuses and manual attendance', function (string $status, bool $manual) {
    Presensi::create(['pertemuan_id' => $this->meeting->id, 'mahasiswa_id' => $this->student->id, 'status' => $status, 'method' => 'online', 'manual_override' => $manual]);
    $this->attendance->apply($this->session, [], true);
    expect(Presensi::first()->status)->toBe($status);
})->with([['izin', false], ['sakit', false], ['hadir', true]]);

it('holds ambiguous identities and missing intervals for verification', function (array $row) {
    $this->attendance->apply($this->session, [$row], true);
    $this->assertDatabaseCount('presensi', 0);
    expect($this->participant->fresh()->state)->toBe('Perlu Verifikasi');
})->with([
    [['registrant_id' => 'unknown', 'join_time' => '2026-11-07 08:00', 'leave_time' => '2026-11-07 09:00']],
    [['registrant_id' => 'registered-1', 'join_time' => '2026-11-07 08:00', 'leave_time' => null]],
]);

it('never finalizes cancelled and short sessions', function (string $type) {
    $this->session->update($type === 'cancelled' ? ['state' => 'cancelled'] : ['ends_at' => '2026-11-07 08:20']);
    $this->attendance->apply($this->session, [], true);
    $this->assertDatabaseCount('presensi', 0);
})->with(['cancelled', 'short']);

it('denies unlinked students and requires server side consent', function () {
    $this->session->update(['starts_at' => now()->subMinutes(10), 'ends_at' => now()->addHour()]);
    $this->participant->delete();
    OnlineEnrollment::query()->delete();
    $this->actingAs($this->student->user)->get(route('online.consent', $this->session))->assertForbidden();
    $this->session->update(['roster_frozen' => false]);
    OnlineEnrollment::factory()->create(['kelas_id' => $this->kelas->id, 'mahasiswa_id' => $this->student->id, 'linked_by' => $this->dosen->user_id, 'starts_at' => now()->subHour()]);
    $this->get(route('online.consent', $this->session))->assertSuccessful()->assertSee('ketentuan');
    $this->post(route('online.join', $this->session), [])->assertSessionHasErrors('accepted');
    $this->assertDatabaseCount('presensi', 0);
});

it('registers individual links but clicking is never evidence of attendance', function () {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    $this->session->update(['starts_at' => now()->subMinutes(10), 'ends_at' => now()->addHour(), 'roster_frozen' => true]);
    Http::fake(['zoom.us/oauth/token' => Http::response(['access_token' => 'token']), 'api.zoom.us/v2/meetings/123/registrants*' => Http::response(['registrants' => [], 'registrant_id' => 'registered-1', 'join_url' => 'https://zoom.us/w/individual'])]);
    $this->actingAs($this->student->user)->post(route('online.join', $this->session), ['accepted' => 1])->assertRedirect('https://zoom.us/w/individual');
    expect($this->participant->fresh()->accepted_at)->not->toBeNull();
    $this->assertDatabaseCount('presensi', 0);
    expect($this->participant->fresh()->toArray())->not->toHaveKey('join_url');
});

it('denies other lecturers and faculty admins', function () {
    $this->actingAs(Dosen::factory()->create()->user)->get(route('online.kelas', $this->kelas))->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'admin_fakultas', 'fakultas_id' => null]))->get(route('online.kelas', $this->kelas))->assertForbidden();
    $this->actingAs($this->dosen->user)->get(route('online.kelas', $this->kelas))->assertSuccessful()->assertSee('Peserta Online');
});

it('requires reasons for manual corrections and protects them during sync', function () {
    $this->actingAs($this->dosen->user)->post(route('online.correct', $this->participant), ['status' => 'hadir'])->assertSessionHasErrors('reason');
    $this->post(route('online.correct', $this->participant), ['status' => 'hadir', 'reason' => 'Izin kamera dari dosen'])->assertSessionHasNoErrors();
    $this->attendance->apply($this->session, [], true);
    expect(Presensi::first()->status)->toBe('hadir')->and(Presensi::first()->manual_override)->toBeTrue();
});

it('does not overwrite online students through offline bulk input', function () {
    app(PresensiService::class)->recordPresensi($this->meeting->id, [$this->student->id => 'alpa']);
    $this->assertDatabaseCount('presensi', 0);
});

it('validates webhook signatures timestamps and deduplicates deliveries', function () {
    Queue::fake();
    config(['zoom.webhook_secret' => 'secret']);
    $payload = json_encode(['event' => 'meeting.participant_joined', 'event_ts' => now()->getTimestampMs(), 'payload' => ['object' => ['id' => '123', 'uuid' => 'instance', 'participant' => ['registrant_id' => 'registered-1', 'user_id' => 'device', 'join_time' => now()->toIso8601String()]]]]);
    $ts = (string) time();
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_ZM_REQUEST_TIMESTAMP' => $ts, 'HTTP_X_ZM_SIGNATURE' => 'v0='.hash_hmac('sha256', 'v0:'.$ts.':'.$payload, 'secret')];
    $this->call('POST', route('zoom.webhook'), [], [], [], $headers, $payload)->assertSuccessful();
    $this->call('POST', route('zoom.webhook'), [], [], [], $headers, $payload)->assertSuccessful();
    $this->assertDatabaseCount('zoom_events', 1);
    $headers['HTTP_X_ZM_SIGNATURE'] = 'invalid';
    $this->call('POST', route('zoom.webhook'), [], [], [], $headers, $payload)->assertUnauthorized();
});

it('keeps attendance pending when the zoom api fails', function () {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    Http::fake(['*' => Http::response([], 500)]);
    expect(fn () => (new SyncOnlineSession($this->session->id))->handle(app(ZoomService::class), $this->attendance))->toThrow(RuntimeException::class);
    expect($this->session->fresh()->sync_state)->toBe('error');
    $this->assertDatabaseCount('presensi', 0);
});

it('requires two stable complete api reports before assigning absence', function () {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    Http::fake([
        'zoom.us/oauth/token' => Http::response(['access_token' => 'token']),
        'api.zoom.us/v2/meetings/123' => Http::response(['status' => 'waiting']),
        'api.zoom.us/v2/past_meetings/123/instances' => Http::response(['meetings' => [['uuid' => 'instance/one', 'start_time' => '2026-11-07T01:00:00Z']]]),
        'api.zoom.us/v2/past_meetings/instance%252Fone' => Http::response(['start_time' => '2026-11-07T01:00:00Z', 'end_time' => '2026-11-07T03:00:00Z']),
        'api.zoom.us/v2/past_meetings/*/participants*' => Http::response(['participants' => [], 'total_records' => 0]),
    ]);
    $job = new SyncOnlineSession($this->session->id);
    $job->handle(app(ZoomService::class), $this->attendance);
    $this->assertDatabaseCount('presensi', 0);
    $this->travel(10)->minutes();
    $job->handle(app(ZoomService::class), $this->attendance);
    $this->assertDatabaseHas('presensi', ['mahasiswa_id' => $this->student->id, 'status' => 'alpa']);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'instance%252Fone/participants') && $request['include_fields'] === 'registrant_id');
});

it('does not convert registration failures to absence', function () {
    $this->participant->update(['registrant_id' => null, 'accepted_at' => now(), 'state' => 'Perlu Verifikasi']);
    $this->attendance->apply($this->session, [], true);
    $this->assertDatabaseCount('presensi', 0);
    expect($this->participant->fresh()->state)->toBe('Perlu Verifikasi');
});

it('replays out of order official webhook payloads and duplicate joins safely', function () {
    Queue::fake();
    $this->session->update(['created_at' => now()->subDay()]);
    $make = function (string $kind, array $participant, int $ts): ZoomEvent {
        return ZoomEvent::create(['fingerprint' => hash('sha256', json_encode([$kind, $participant, $ts])), 'payload' => ['event' => $kind, 'event_ts' => $ts, 'payload' => ['object' => ['id' => '123', 'uuid' => 'instance-1', 'start_time' => '2026-11-07T01:00:00Z', 'participant' => $participant]]]]);
    };
    $left = $make('meeting.participant_left', ['user_id' => 'device', 'registrant_id' => 'registered-1', 'leave_time' => '2026-11-07T01:30:00Z'], 200);
    $make('meeting.participant_joined', ['user_id' => 'device', 'registrant_id' => 'registered-1', 'join_time' => '2026-11-07T01:00:00Z'], 100);
    $make('meeting.participant_joined', ['user_id' => 'device', 'registrant_id' => 'registered-1', 'join_time' => '2026-11-07T01:00:00Z'], 101);
    (new ProcessZoomEvent($left->id))->handle($this->attendance);
    expect($this->participant->fresh()->duration_seconds)->toBe(1800);
    expect(Presensi::first()->status)->toBe('hadir');
    (new ProcessZoomEvent($left->id))->handle($this->attendance);
    $this->assertDatabaseCount('presensi', 1);
});

it('updates provisional presence periodically then reconciles a missing leave', function () {
    Queue::fake();
    $this->travelTo(now()->setTime(8, 30));
    $this->session->update(['created_at' => now()->subDay()]);
    $event = ZoomEvent::create(['fingerprint' => str_repeat('a', 64), 'payload' => ['event' => 'meeting.participant_joined', 'event_ts' => 1, 'payload' => ['object' => ['id' => '123', 'uuid' => 'instance', 'participant' => ['registrant_id' => 'registered-1', 'user_id' => 'device', 'join_time' => '2026-11-07T01:00:00Z']]]]]);
    (new ProcessZoomEvent($event->id, true))->handle($this->attendance);
    expect(Presensi::first()->status)->toBe('hadir')->and($this->participant->fresh()->state)->toBe('Hadir Online (sementara)');
    $this->travelTo(now()->setTime(12, 0));
    $this->attendance->apply($this->session, [['registrant_id' => 'registered-1', 'join_time' => '2026-11-07T01:00:00Z', 'leave_time' => '2026-11-07T01:10:00Z']], true);
    expect(Presensi::first()->status)->toBe('alpa')->and($this->participant->fresh()->duration_seconds)->toBe(600);
});

it('isolates recurring meeting attendance by date and execution uuid', function () {
    Queue::fake();
    $this->session->update(['created_at' => now()->subDays(2)]);
    $otherMeeting = Pertemuan::create(['jadwal_kuliah_id' => $this->meeting->jadwal_kuliah_id, 'pertemuan_ke' => 2, 'tanggal' => '2026-11-08', 'materi' => 'Lanjutan', 'status' => 'terlaksana']);
    $other = OnlineSession::create(['pertemuan_id' => $otherMeeting->id, 'starts_at' => '2026-11-08 08:00', 'ends_at' => '2026-11-08 10:00', 'meeting_id' => '123', 'state' => 'ready']);
    $otherParticipant = $other->participants()->create(['mahasiswa_id' => $this->student->id, 'registrant_id' => 'registered-1']);
    foreach (['2026-11-07', '2026-11-08'] as $day) {
        foreach (['joined' => '08:00', 'left' => '08:30'] as $kind => $time) {
            $payload = ['event' => 'meeting.participant_'.$kind, 'event_ts' => strtotime($day.' '.$time) * 1000, 'payload' => ['object' => ['id' => '123', 'uuid' => $day, 'start_time' => $day.'T08:00:00+07:00', 'participant' => ['user_id' => 'device', 'registrant_id' => 'registered-1', ($kind === 'joined' ? 'join_time' : 'leave_time') => $day.'T'.$time.':00+07:00']]]];
            $event = ZoomEvent::create(['fingerprint' => hash('sha256', json_encode($payload)), 'payload' => $payload]);
            if ($day === '2026-11-07') {
                $target = $event;
            }
        }
    }
    (new ProcessZoomEvent($target->id))->handle($this->attendance);
    expect($this->participant->fresh()->duration_seconds)->toBe(1800)->and($otherParticipant->fresh()->duration_seconds)->toBe(0);
    $this->assertDatabaseCount('presensi', 1);
});

it('recovers uncertain meeting creation without posting a duplicate', function () {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    $this->session->update(['meeting_id' => null, 'state' => 'creation_uncertain']);
    Http::fake([
        'zoom.us/oauth/token' => Http::response(['access_token' => 'token']),
        'api.zoom.us/v2/users/host/meetings*' => Http::response(['meetings' => [['id' => 456, 'topic' => 'SIAKAD pertemuan '.$this->meeting->id, 'start_time' => '2026-11-07T01:00:00Z']], 'page_count' => 1]),
        'api.zoom.us/v2/meetings/456' => Http::response(['id' => 456, 'host_id' => 'host', 'start_url' => 'https://zoom.us/start/private']),
    ]);
    (new SyncOnlineSession($this->session->id))->handle(app(ZoomService::class), $this->attendance);
    expect($this->session->fresh()->meeting_id)->toBe('456');
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/meetings'));
});

it('links only approved class members without duplicate enrollment and preserves active session history', function () {
    Queue::fake();
    $admin = User::factory()->create(['role' => 'superadmin']);
    $payload = ['mahasiswa_ids' => [$this->student->id], 'starts_at' => now()->addDay()->format('Y-m-d\\TH:i')];
    $this->actingAs($admin)->post(route('online.enroll', $this->kelas), $payload)->assertSessionHasNoErrors();
    $this->post(route('online.enroll', $this->kelas), $payload)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('online_enrollments', 1);
    $outsider = Mahasiswa::factory()->create();
    $this->post(route('online.enroll', $this->kelas), [...$payload, 'mahasiswa_ids' => [$outsider->id]])->assertUnprocessable();
    $this->post(route('online.end', OnlineEnrollment::first()))->assertSessionHasNoErrors();
    expect($this->participant->fresh())->not->toBeNull();
    expect(OnlineEnrollment::first()->audit)->toHaveCount(3);
});

it('verifies endpoint challenge and rejects expired webhook signatures', function () {
    config(['zoom.webhook_secret' => 'secret']);
    $payload = json_encode(['event' => 'endpoint.url_validation', 'payload' => ['plainToken' => 'challenge']]);
    $send = function (int $timestamp) use ($payload) {
        return $this->call('POST', route('zoom.webhook'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_ZM_REQUEST_TIMESTAMP' => (string) $timestamp, 'HTTP_X_ZM_SIGNATURE' => 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$payload, 'secret')], $payload);
    };
    $send(time())->assertSuccessful()->assertJson(['plainToken' => 'challenge', 'encryptedToken' => hash_hmac('sha256', 'challenge', 'secret')]);
    $send(time() - 301)->assertUnauthorized();
});

it('creates one scheduled zoom meeting across repeated jobs', function () {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    $this->session->update(['meeting_id' => null, 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(3), 'state' => 'pending']);
    Http::fake(['zoom.us/oauth/token' => Http::response(['access_token' => 'token']), 'api.zoom.us/v2/users/host/meetings' => Http::response(['id' => 456, 'host_id' => 'host', 'start_url' => 'https://zoom.us/start/host-secret'])]);
    $job = new SyncOnlineSession($this->session->id);
    $job->handle(app(ZoomService::class), $this->attendance);
    $job->handle(app(ZoomService::class), $this->attendance);
    expect($this->session->fresh()->meeting_id)->toBe('456');
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->method() === 'POST' && ($request['settings']['approval_type'] ?? null) === 0 && $request['start_time'] === '2026-11-07T06:00:00Z');
    expect($this->session->fresh()->toArray())->not->toHaveKey('start_url');
});

it('shows the online card only to linked students without exposing private links', function () {
    $this->participant->update(['join_url' => 'https://zoom.us/private-student-token']);
    $this->session->update(['start_url' => 'https://zoom.us/private-host-token']);
    $this->actingAs($this->student->user)->get(route('mahasiswa.dashboard'))->assertSuccessful()->assertSee('Perkuliahan Online')->assertSee('Kuliah Online')->assertDontSee('private-host-token')->assertDontSee('private-student-token');
    $other = Mahasiswa::factory()->create();
    $this->actingAs($other->user)->get(route('mahasiswa.dashboard'))->assertSuccessful()->assertDontSee('Perkuliahan Online');
});

it('removes prejoined participants from future eligibility after linking ends', function () {
    $this->session->update(['starts_at' => now()->addMinutes(10), 'ends_at' => now()->addHours(2)]);
    $this->participant->update(['accepted_at' => now()]);
    $this->actingAs(User::factory()->create(['role' => 'superadmin']))->post(route('online.end', OnlineEnrollment::first()))->assertSessionHasNoErrors();
    $this->travel(15)->minutes();
    $this->session->freezeRoster();
    expect($this->participant->fresh()->is_eligible)->toBeFalse()->and($this->participant->fresh()->accepted_at)->not->toBeNull();
    $this->actingAs($this->student->user)->get(route('online.consent', $this->session))->assertForbidden();
});

it('requires evidence for manual mapping and records identity verification per execution', function () {
    Queue::fake();
    $key = str_repeat('b', 64);
    $this->session->update(['unmatched_participants' => [['_identity_key' => $key, '_instance_uuid' => 'instance', 'name' => 'Unmatched']]]);
    $this->actingAs($this->dosen->user)->post(route('online.resolve', $this->session), ['identity_key' => $key, 'mahasiswa_id' => $this->student->id])->assertSessionHasErrors('reason');
    $this->post(route('online.resolve', $this->session), ['identity_key' => $key, 'mahasiswa_id' => $this->student->id, 'reason' => 'Identitas diperiksa langsung oleh dosen'])->assertSessionHasNoErrors();
    expect($this->session->fresh()->identity_mappings[$key]['mahasiswa_id'])->toBe($this->student->id)->and($this->session->fresh()->identity_mappings[$key]['by'])->toBe($this->dosen->user_id);
    $this->assertDatabaseCount('presensi', 0);
});

it('counts replacement meetings and preserves ordinary offline attendance', function () {
    $this->meeting->update(['status' => 'pengganti']);
    $this->attendance->apply($this->session, [['registrant_id' => 'registered-1', 'join_time' => '2026-11-07 08:00', 'leave_time' => '2026-11-07 08:30']], true);
    expect(app(PresensiService::class)->getRekapPresensi($this->student->id, $this->kelas->id)['hadir'])->toBe(1);
    $offline = Mahasiswa::factory()->create();
    app(PresensiService::class)->recordPresensi($this->meeting->id, [$offline->id => 'hadir']);
    expect(app(PresensiService::class)->getRekapPresensi($offline->id, $this->kelas->id)['hadir'])->toBe(1);
    expect(Presensi::where('mahasiswa_id', $offline->id)->first()->method)->toBeNull();
});

it('patches changed future schedules instead of making a duplicate meeting', function () {
    Queue::fake();
    $this->session->update(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
    $this->actingAs($this->dosen->user)->post(route('online.session', $this->meeting), ['starts_at' => '2026-11-08T08:00', 'ends_at' => '2026-11-08T10:00'])->assertSessionHasNoErrors();
    expect($this->session->fresh()->state)->toBe('rescheduling')->and($this->meeting->fresh()->tanggal->format('Y-m-d'))->toBe('2026-11-08');
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    Http::fake(['zoom.us/oauth/token' => Http::response(['access_token' => 'token']), 'api.zoom.us/v2/meetings/123' => Http::response([], 204)]);
    (new SyncOnlineSession($this->session->id))->handle(app(ZoomService::class), $this->attendance);
    expect($this->session->fresh()->state)->toBe('ready');
    Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request['start_time'] === '2026-11-08T01:00:00Z');
});

it('deletes cancelled zoom meetings without assigning absence', function () {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    $this->session->update(['state' => 'cancelled']);
    Http::fake(['zoom.us/oauth/token' => Http::response(['access_token' => 'token']), 'api.zoom.us/v2/meetings/123' => Http::response([], 204)]);
    (new SyncOnlineSession($this->session->id))->handle(app(ZoomService::class), $this->attendance);
    expect($this->session->fresh()->meeting_id)->toBeNull();
    $this->assertDatabaseCount('presensi', 0);
    Http::assertSent(fn ($request) => $request->method() === 'DELETE');
});

it('holds finalization for short actual meeting execution', function () {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    Http::fake([
        'zoom.us/oauth/token' => Http::response(['access_token' => 'token']),
        'api.zoom.us/v2/meetings/123' => Http::response(['status' => 'waiting']),
        'api.zoom.us/v2/past_meetings/123/instances' => Http::response(['meetings' => [['uuid' => 'short', 'start_time' => '2026-11-07T01:00:00Z']]]),
        'api.zoom.us/v2/past_meetings/short' => Http::response(['start_time' => '2026-11-07T01:00:00Z', 'end_time' => '2026-11-07T01:20:00Z']),
        'api.zoom.us/v2/past_meetings/short/participants*' => Http::response(['participants' => [], 'total_records' => 0]),
    ]);
    (new SyncOnlineSession($this->session->id))->handle(app(ZoomService::class), $this->attendance);
    expect($this->session->fresh()->sync_state)->toBe('short_session');
    $this->assertDatabaseCount('presensi', 0);
});

it('seeds development data with approved enrollment without simulating attendance', function () {
    $this->seed(OnlineLearningSeeder::class);
    expect(OnlineSession::count())->toBe(2);
    $this->assertDatabaseCount('presensi', 0);
    $session = OnlineSession::latest('id')->first();
    expect($session->meeting_id)->toBeNull()->and($session->state)->toBe('pending');
    expect($session->pertemuan->getMahasiswaList())->toHaveCount(1);
});

it('holds sessions beyond the configured host concurrency limit', function () {
    $other = OnlineSession::factory()->create(['starts_at' => $this->session->starts_at, 'ends_at' => $this->session->ends_at]);
    config(['zoom.max_concurrent_meetings' => 1]);
    Http::fake();
    (new SyncOnlineSession($other->id))->handle(app(ZoomService::class), $this->attendance);
    expect($other->fresh()->sync_state)->toBe('host_conflict');
    Http::assertNothingSent();
    $this->assertDatabaseCount('presensi', 0);
});

it('rejects incomplete pagination and unprocessed zoom durations', function (array $data) {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    Http::fake(['zoom.us/oauth/token' => Http::response(['access_token' => 'token']), 'api.zoom.us/v2/past_meetings/instance/participants*' => Http::response($data)]);
    expect(fn () => app(ZoomService::class)->participants('instance'))->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('presensi', 0);
})->with([
    [['participants' => [], 'total_records' => 1]],
    [['participants' => [['duration' => 0, 'join_time' => '2026-11-07T01:00:00Z', 'leave_time' => '2026-11-07T01:30:00Z']], 'total_records' => 1]],
]);

it('does not finalize an empty report that contradicts a known joined webhook', function () {
    config(['zoom.client_id' => 'id', 'zoom.client_secret' => 'secret', 'zoom.host_id' => 'host', 'zoom.account_id' => 'account']);
    $this->session->update(['created_at' => now()->subDay()]);
    ZoomEvent::factory()->create(['meeting_id' => '123', 'payload' => ['event' => 'meeting.participant_joined', 'payload' => ['object' => ['id' => '123', 'uuid' => 'instance', 'participant' => ['registrant_id' => 'registered-1', 'join_time' => '2026-11-07T01:00:00Z']]]]]);
    Http::fake([
        'zoom.us/oauth/token' => Http::response(['access_token' => 'token']),
        'api.zoom.us/v2/meetings/123' => Http::response(['status' => 'waiting']),
        'api.zoom.us/v2/past_meetings/123/instances' => Http::response(['meetings' => [['uuid' => 'instance', 'start_time' => '2026-11-07T01:00:00Z']]]),
        'api.zoom.us/v2/past_meetings/instance' => Http::response(['start_time' => '2026-11-07T01:00:00Z', 'end_time' => '2026-11-07T03:00:00Z']),
        'api.zoom.us/v2/past_meetings/instance/participants*' => Http::response(['participants' => [], 'total_records' => 0]),
    ]);
    $job = new SyncOnlineSession($this->session->id);
    $job->handle(app(ZoomService::class), $this->attendance);
    $this->travel(10)->minutes();
    $job->handle(app(ZoomService::class), $this->attendance);
    $this->assertDatabaseCount('presensi', 0);
    expect($this->session->fresh()->sync_state)->not->toBe('complete');
});

it('shows student access only inside the join window for ready active sessions', function (string $time, string $state, string $meetingStatus, bool $available) {
    $this->travelTo(now()->setTimeFromTimeString($time));
    $this->session->update(['state' => $state]);
    $this->meeting->update(['status' => $meetingStatus]);
    $response = $this->actingAs($this->student->user)->get(route('mahasiswa.dashboard'));
    $response->assertSuccessful()->assertSee('Masuk Zoom langsung dari SIAKAD')->assertSee('Durasi tercatat')->assertSee('Presensi');
    if ($available) {
        $response->assertSee(route('online.consent', $this->session), false)->assertSee('Ikuti Kuliah Online')->assertSee('tautan pribadi Anda');
    } else {
        $response->assertDontSee(route('online.consent', $this->session), false);
    }
})->with([
    'before access opens' => ['07:44:59', 'ready', 'terlaksana', false],
    'exactly fifteen minutes early' => ['07:45:00', 'ready', 'terlaksana', true],
    'during class' => ['08:30:00', 'ready', 'terlaksana', true],
    'at end of class' => ['10:00:00', 'ready', 'terlaksana', true],
    'after class' => ['10:00:01', 'ready', 'terlaksana', false],
    'meeting not ready' => ['08:30:00', 'pending', 'terlaksana', false],
    'cancelled' => ['08:30:00', 'cancelled', 'terlaksana', false],
    'holiday' => ['08:30:00', 'ready', 'libur', false],
]);

it('uses the existing layout and explains student access on the management page', function () {
    $this->actingAs(User::factory()->create(['role' => 'superadmin']))->get(route('online.kelas', $this->kelas))
        ->assertSuccessful()->assertSee('Jadwal Kuliah Online')->assertSee('Sesi dan Kehadiran')
        ->assertSee('Bagaimana mahasiswa mendapatkan link?')->assertSee('Dashboard → Perkuliahan Online → Ikuti Kuliah Online')
        ->assertSee('Cari mahasiswa')->assertSee('Koreksi presensi')->assertSee('card-saas', false);
    $this->actingAs($this->dosen->user)->get(route('online.kelas', $this->kelas))
        ->assertSuccessful()->assertDontSee('name="mahasiswa_ids[]"', false)->assertSee('Jadwal Kuliah Online');
});

it('shows class context and keeps consent disabled until the checkbox is selected', function () {
    $this->travelTo(now()->setTime(8, 30));
    $this->actingAs($this->student->user)->get(route('online.consent', $this->session))
        ->assertSuccessful()->assertSee('Sebelum Masuk Zoom')->assertSee('Kuliah Online')
        ->assertSee('for="online-accepted"', false)->assertSee('type="submit" disabled', false)
        ->assertSee(':disabled="!accepted"', false)->assertSee('Jangan bagikan tautan tersebut');
});

it('shows mobile navigation for enrolled students viewing class assignments', function (): void {
    $this->kelas->mataKuliah->update(['nama_mk' => 'Metodologi Penelitian Pendidikan Agama Islam']);
    $response = $this->actingAs($this->student->user)
        ->get(route('mahasiswa.tugas.index', $this->kelas));
    $response->assertSuccessful()->assertSee('id="student-mobile-navigation"', false);
});
