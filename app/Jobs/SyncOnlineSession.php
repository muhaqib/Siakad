<?php

namespace App\Jobs;

use App\Models\OnlineSession;
use App\Models\ZoomEvent;
use App\Services\OnlineAttendanceService;
use App\Services\ZoomService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncOnlineSession implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public int $sessionId)
    {
        $this->onConnection(config('zoom.queue_connection'));
    }

    public function backoff(): array
    {
        return [60, 120, 300, 600];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('zoom.session.'.$this->sessionId))->shared()->expireAfter(180)];
    }

    public function handle(ZoomService $zoom, OnlineAttendanceService $attendance): void
    {
        $session = OnlineSession::query()->find($this->sessionId);
        if (! $session) {
            return;
        }
        Cache::lock('zoom.schedule.'.$session->pertemuan_id, 240)->block(5, function () use ($zoom, $attendance): void {
            $this->synchronize($zoom, $attendance);
        });
    }

    private function synchronize(ZoomService $zoom, OnlineAttendanceService $attendance): void
    {
        $session = OnlineSession::query()->find($this->sessionId);
        if (! $session) {
            return;
        }
        $session->freezeRoster();
        if (now()->between($session->starts_at, $session->ends_at) && $session->sync_state !== 'complete') {
            $event = ZoomEvent::query()->where('meeting_id', $session->meeting_id)->where('created_at', '>=', $session->created_at)->latest('id')->get()->first(fn ($event) => (string) ($event->payload['payload']['object']['id'] ?? '') === $session->meeting_id && ! empty($event->payload['payload']['object']['participant']['join_time']));
            if ($event) {
                ProcessZoomEvent::dispatch($event->id, true);
            }
        }
        try {
            if ($session->state === 'cancelled' || $session->pertemuan->status === 'libur') {
                if ($session->pertemuan->status === 'libur') {
                    $session->update(['state' => 'cancelled']);
                }
                if ($session->meeting_id) {
                    $response = $zoom->api()->delete('/meetings/'.$session->meeting_id);
                    if ($response->status() !== 404) {
                        $response->throw();
                    }
                    $session->update(['meeting_id' => null, 'start_url' => null]);
                }

                return;
            }
            if ($session->starts_at->diffInSeconds($session->ends_at, false) < 1800) {
                $session->update(['sync_state' => 'short_session']);

                return;
            }
            if (! $session->meeting_id || $session->state === 'rescheduling') {
                $booked = OnlineSession::query()->whereKeyNot($session->id)->where('state', '!=', 'cancelled')
                    ->where('starts_at', '<', $session->ends_at)->where('ends_at', '>', $session->starts_at)
                    ->where(fn ($q) => $q->whereNotNull('meeting_id')->orWhere('id', '<', $session->id))->count();
                if ($booked >= max(1, config('zoom.max_concurrent_meetings'))) {
                    $session->update(['sync_state' => 'host_conflict']);

                    return;
                }
            }
            if ($session->state === 'rescheduling' && $session->meeting_id) {
                $zoom->api()->patch('/meetings/'.$session->meeting_id, ['start_time' => $session->starts_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'), 'duration' => (int) ceil($session->starts_at->diffInMinutes($session->ends_at)), 'timezone' => 'Asia/Jakarta'])->throw();
                $session->update(['state' => 'ready']);
            }
            if (! $session->meeting_id) {
                if ($session->state === 'creation_uncertain') {
                    $matches = [];
                    $page = 1;
                    do {
                        $list = $zoom->api()->get('/users/'.rawurlencode(config('zoom.host_id')).'/meetings', ['type' => 'scheduled', 'page_size' => 100, 'page_number' => $page])->throw()->json();
                        foreach ($list['meetings'] ?? [] as $meeting) {
                            if (($meeting['topic'] ?? '') === 'SIAKAD pertemuan '.$session->pertemuan_id && ! empty($meeting['start_time']) && CarbonImmutable::parse($meeting['start_time'])->equalTo($session->starts_at)) {
                                $matches[] = $meeting;
                            }
                        }
                        $page++;
                    } while ($page <= ($list['page_count'] ?? 1));
                    if (count($matches) === 1) {
                        $meeting = $zoom->api()->get('/meetings/'.$matches[0]['id'])->throw()->json();
                        $session->update(['meeting_id' => (string) $meeting['id'], 'start_url' => $meeting['start_url'], 'host_zoom_id' => $meeting['host_id'] ?? null, 'state' => 'ready']);
                    }

                    return;
                }
                $api = $zoom->api();
                $session->update(['state' => 'creation_uncertain']);
                $response = $api->post('/users/'.rawurlencode(config('zoom.host_id')).'/meetings', [
                    'topic' => 'SIAKAD pertemuan '.$session->pertemuan_id,
                    'type' => 2, 'start_time' => $session->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'duration' => (int) ceil($session->starts_at->diffInMinutes($session->ends_at)), 'timezone' => 'Asia/Jakarta',
                    'settings' => ['approval_type' => 0, 'registration_type' => 1, 'use_pmi' => false, 'join_before_host' => false, 'waiting_room' => true],
                ]);
                if ($response->clientError()) {
                    $session->update(['state' => 'pending']);
                }
                $data = $response->throw()->json();
                if (empty($data['id']) || empty($data['start_url'])) {
                    return;
                }
                $session->update(['meeting_id' => (string) $data['id'], 'start_url' => $data['start_url'], 'host_zoom_id' => $data['host_id'] ?? null, 'state' => 'ready']);
            }
            if (now()->lt($session->ends_at->copy()->addMinutes(10))) {
                return;
            }
            $meetingResponse = $zoom->api()->get('/meetings/'.$session->meeting_id);
            if ($meetingResponse->status() !== 404) {
                $meetingResponse->throw();
                if ($meetingResponse->json('status') === 'started') {
                    $session->update(['sync_state' => 'waiting']);

                    return;
                }
            }
            $instances = $zoom->api()->get('/past_meetings/'.$session->meeting_id.'/instances')->throw()->json('meetings');
            if (! is_array($instances) || ! $instances) {
                $session->update(['sync_state' => 'waiting']);

                return;
            }
            $rows = [];
            $uuids = [];
            $meetingWindows = [];
            foreach ($instances as $instance) {
                $start = CarbonImmutable::parse($instance['start_time']);
                if ($start->lt($session->starts_at->copy()->startOfDay()) || $start->gt($session->ends_at)) {
                    continue;
                }
                $encodedUuid = str_contains($instance['uuid'], '/') ? rawurlencode(rawurlencode($instance['uuid'])) : rawurlencode($instance['uuid']);
                $details = $zoom->api()->get('/past_meetings/'.$encodedUuid)->throw()->json();
                if (empty($details['start_time']) || empty($details['end_time'])) {
                    throw new \RuntimeException('Jendela pelaksanaan Zoom belum lengkap.');
                }
                if (CarbonImmutable::parse($details['end_time'])->lte($session->starts_at)) {
                    continue;
                }
                $meetingWindows[] = ['join_time' => $details['start_time'], 'leave_time' => $details['end_time']];
                $uuids[] = $instance['uuid'];
                $rows = array_merge($rows, $zoom->participants($instance['uuid']));
            }
            if (! $uuids) {
                $session->update(['sync_state' => 'verification']);

                return;
            }
            $session->update(['instances' => $uuids]);
            if ($attendance->seconds($meetingWindows, $session) < 1800) {
                $session->update(['sync_state' => 'short_session']);

                return;
            }
            $rows = array_values(array_filter($rows, fn ($row) => ! empty($row['registrant_id']) || ! $session->host_zoom_id || ($row['id'] ?? null) !== $session->host_zoom_id));
            $mappings = $session->identity_mappings ?? [];
            foreach ($rows as &$row) {
                $mapping = $mappings[$row['_identity_key'] ?? ''] ?? null;
                if ($mapping) {
                    $participant = $session->participants()->where('mahasiswa_id', $mapping['mahasiswa_id'])->first();
                    if ($participant) {
                        if (! $participant->registrant_id) {
                            $participant->update(['registrant_id' => 'manual:'.$participant->id]);
                        }
                        $row['registrant_id'] = $participant->registrant_id;
                    }
                }
            }
            unset($row);
            $known = $session->participants()->pluck('registrant_id')->filter();
            $unmatched = array_values(array_filter($rows, fn ($row) => ($row['status'] ?? '') !== 'in_waiting_room' && (empty($row['registrant_id']) || ! $known->contains($row['registrant_id']))));
            $session->update(['unmatched_participants' => $unmatched]);
            $fingerprint = hash('sha256', json_encode($rows));
            $stable = $session->report_fingerprint === $fingerprint && $session->report_seen_at && now()->gte($session->report_seen_at->copy()->addMinutes(10));
            if ($session->report_fingerprint !== $fingerprint) {
                $session->update(['report_fingerprint' => $fingerprint, 'report_seen_at' => now()]);
            }
            $reportedIds = collect($rows)->pluck('registrant_id')->filter();
            $missingEvidence = ZoomEvent::query()->where('meeting_id', $session->meeting_id)->where('created_at', '>=', $session->created_at)->get()->contains(function (ZoomEvent $event) use ($session, $reportedIds): bool {
                $participant = $event->payload['payload']['object']['participant'] ?? [];
                if (($event->payload['event'] ?? '') !== 'meeting.participant_joined' || empty($participant['join_time']) || empty($participant['registrant_id'])) {
                    return false;
                }

                return CarbonImmutable::parse($participant['join_time'])->between($session->starts_at, $session->ends_at) && ! $reportedIds->contains($participant['registrant_id']);
            });
            $attendance->apply($session, $rows, (bool) $stable && ! $missingEvidence);
        } catch (Throwable $exception) {
            $session->update(['sync_state' => 'error']);
            throw new \RuntimeException('Sinkronisasi Zoom gagal; data presensi belum difinalisasi.');
        }
    }
}
