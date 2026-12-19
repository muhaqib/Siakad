<?php

namespace App\Jobs;

use App\Models\OnlineSession;
use App\Models\ZoomEvent;
use App\Services\OnlineAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class ProcessZoomEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $eventId, public bool $refresh = false)
    {
        $this->onConnection(config('zoom.queue_connection'));
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('zoom.events'))->expireAfter(180)];
    }

    public function handle(OnlineAttendanceService $attendance): void
    {
        $event = ZoomEvent::query()->findOrFail($this->eventId);
        if ($event->processed && ! $this->refresh) {
            return;
        }
        $payload = $event->payload;
        $object = $payload['payload']['object'] ?? [];
        $participant = $object['participant'] ?? [];
        $eventTime = $participant['join_time'] ?? $object['start_time'] ?? $participant['leave_time'] ?? null;
        if (! $eventTime || empty($object['uuid'])) {
            $event->update(['processed' => true]);

            return;
        }
        $time = CarbonImmutable::parse($eventTime)->timezone(config('app.timezone'));
        $sessions = OnlineSession::query()->where('meeting_id', (string) ($object['id'] ?? ''))
            ->where('starts_at', '<=', $time->addMinutes(15))->where('ends_at', '>=', $time)->get();
        if ($sessions->count() !== 1) {
            $event->update(['processed' => true]);

            return;
        }
        $session = $sessions->first();
        if ($session->sync_state === 'complete') {
            $event->update(['processed' => true]);

            return;
        }
        $session->freezeRoster();
        $rows = [];
        $joins = [];
        $events = ZoomEvent::query()->where(fn ($q) => $q->where('meeting_id', $session->meeting_id)->orWhereNull('meeting_id'))->where('created_at', '>=', $session->created_at->copy()->subDay())->get()
            ->filter(function (ZoomEvent $item) use ($session): bool {
                $object = $item->payload['payload']['object'] ?? [];
                $time = $object['participant']['join_time'] ?? $object['participant']['leave_time'] ?? $object['start_time'] ?? null;
                if (! $time || empty($object['uuid']) || (string) ($object['id'] ?? '') !== $session->meeting_id) {
                    return false;
                }

                return CarbonImmutable::parse($time)->between($session->starts_at->copy()->subMinutes(15), $session->ends_at);
            })->sortBy(fn (ZoomEvent $item) => $item->payload['event_ts'] ?? 0);
        $ended = [];
        foreach ($events as $item) {
            if ($item->payload['event'] === 'meeting.ended') {
                $ended[$item->payload['payload']['object']['uuid']] = true;
            }
        }
        foreach ($events as $item) {
            $object = $item->payload['payload']['object'];
            $participant = $object['participant'] ?? [];
            $device = $participant['participant_uuid'] ?? $participant['user_id'] ?? null;
            if (! $device || (! empty($session->host_zoom_id) && ($participant['id'] ?? null) === $session->host_zoom_id)) {
                continue;
            }
            $key = $object['uuid'].':'.$device;
            if ($item->payload['event'] === 'meeting.participant_joined') {
                $joins[$key] = $participant + ['instance_uuid' => $object['uuid']];
            } elseif ($item->payload['event'] === 'meeting.participant_left') {
                $join = $joins[$key] ?? [];
                $rows[] = ['registrant_id' => $participant['registrant_id'] ?? $join['registrant_id'] ?? null,
                    'join_time' => $participant['join_time'] ?? $join['join_time'] ?? null,
                    'leave_time' => $participant['leave_time'] ?? null];
                unset($joins[$key]);
            }
        }
        foreach ($joins as $join) {
            $rows[] = ['registrant_id' => $join['registrant_id'] ?? null, 'join_time' => $join['join_time'] ?? null,
                'leave_time' => now()->lt($session->ends_at) && empty($ended[$join['instance_uuid']]) ? now()->toIso8601String() : null,
                'provisional' => true];
        }
        $attendance->apply($session, $rows, false);
        $event->update(['processed' => true]);
        if ($payload['event'] === 'meeting.ended') {
            SyncOnlineSession::dispatch($session->id)->delay($session->ends_at->copy()->addMinutes(10));
        }
    }
}
