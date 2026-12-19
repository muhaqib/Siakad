<?php

namespace App\Services;

use App\Models\OnlineParticipant;
use App\Models\OnlineSession;
use App\Models\Presensi;
use Carbon\CarbonImmutable;

class OnlineAttendanceService
{
    /** @param array<int, array{join_time:string, leave_time:string}> $intervals */
    public function seconds(array $intervals, OnlineSession $session): int
    {
        $ranges = [];
        foreach ($intervals as $row) {
            if (empty($row['join_time']) || empty($row['leave_time']) || (! empty($row['in_waiting_room']) || ($row['status'] ?? '') === 'in_waiting_room')) {
                continue;
            }
            $start = max(CarbonImmutable::parse($row['join_time'])->timestamp, $session->starts_at->timestamp);
            $end = min(CarbonImmutable::parse($row['leave_time'])->timestamp, $session->ends_at->timestamp);
            if ($end > $start) {
                $ranges[] = [$start, $end];
            }
        }
        sort($ranges);
        $total = 0;
        $last = null;
        foreach ($ranges as [$start, $end]) {
            if ($last !== null && $start <= $last[1]) {
                $last[1] = max($last[1], $end);
            } else {
                if ($last !== null) {
                    $total += $last[1] - $last[0];
                } $last = [$start, $end];
            }
        }

        return $total + ($last === null ? 0 : $last[1] - $last[0]);
    }

    public function apply(OnlineSession $session, array $rows, bool $complete): void
    {
        $session->getConnection()->transaction(function () use ($session, $rows, $complete) {
            $session = OnlineSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($session->state === 'cancelled' || $session->pertemuan->status === 'libur' || $session->starts_at->diffInSeconds($session->ends_at, false) < 1800) {
                return;
            }
            $excludedRegistrants = OnlineParticipant::query()->where('online_session_id', $session->id)->where('is_eligible', false)->pluck('registrant_id')->filter();
            $rows = array_values(array_filter($rows, fn ($r) => ! $excludedRegistrants->contains($r['registrant_id'] ?? null)));
            $rows = array_values(array_filter($rows, fn ($r) => empty($r['in_waiting_room']) && ($r['status'] ?? '') !== 'in_waiting_room'));
            $participants = $session->participants()->get();
            $known = $participants->pluck('registrant_id')->filter();
            $ambiguous = collect($rows)->contains(fn ($r) => empty($r['registrant_id']) || ! $known->contains($r['registrant_id']));
            foreach ($participants as $participant) {
                $matched = array_values(array_filter($rows, fn ($r) => $participant->registrant_id && ($r['registrant_id'] ?? null) === $participant->registrant_id));
                $incomplete = collect($matched)->contains(fn ($r) => empty($r['join_time']) || empty($r['leave_time']) || CarbonImmutable::parse($r['leave_time'])->lt(CarbonImmutable::parse($r['join_time'])));
                $identityProblem = $participant->accepted_at && ! $participant->registrant_id;
                $seconds = $this->seconds($matched, $session);
                $provisional = collect($matched)->contains(fn ($r) => ! empty($r['provisional']));
                $final = $complete && ! $ambiguous && ! $incomplete && ! $identityProblem && now()->gte($session->ends_at);
                $first = collect($matched)->pluck('join_time')->filter()->sort()->first();
                $last = collect($matched)->pluck('leave_time')->filter()->sort()->last();
                $participant->update(['first_join_at' => $first ? CarbonImmutable::parse($first)->timezone(config('app.timezone')) : null, 'last_leave_at' => $last ? CarbonImmutable::parse($last)->timezone(config('app.timezone')) : null, 'duration_seconds' => $seconds, 'state' => $seconds >= 1800 ? ($provisional ? 'Hadir Online (sementara)' : 'Hadir Online') : ($final ? 'Alpa' : ($identityProblem || $ambiguous || $incomplete ? 'Perlu Verifikasi' : ($provisional ? 'Sedang mengikuti' : 'Menunggu Sinkronisasi')))]);
                if ($seconds < 1800 && ! $final) {
                    continue;
                }
                $attendance = Presensi::query()->firstOrNew(['pertemuan_id' => $session->pertemuan_id, 'mahasiswa_id' => $participant->mahasiswa_id]);
                if ($attendance->exists && ($attendance->manual_override || $attendance->method !== 'online' || in_array($attendance->status, ['izin', 'sakit']))) {
                    continue;
                }
                $status = $seconds >= 1800 ? 'hadir' : 'alpa';
                if ($attendance->status === $status && $attendance->exists) {
                    continue;
                }
                $audit = $attendance->online_audit ?? [];
                $audit[] = ['at' => now()->toIso8601String(), 'from' => $attendance->status, 'to' => $status, 'seconds' => $seconds, 'provisional' => $provisional];
                $attendance->fill(['status' => $status, 'method' => 'online', 'online_audit' => $audit, 'waktu_presensi' => $status === 'hadir' ? now()->format('H:i:s') : null])->save();
            }
            $session->update(['sync_state' => $complete && ! $participants->contains(fn ($p) => $p->accepted_at && ! $p->registrant_id) && ! $ambiguous && ! collect($rows)->contains(fn ($r) => empty($r['join_time']) || empty($r['leave_time'])) ? 'complete' : 'verification', 'synced_at' => now()]);
        });
    }
}
