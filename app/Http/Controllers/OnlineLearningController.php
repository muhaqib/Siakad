<?php

namespace App\Http\Controllers;

use App\Http\Requests\OnlineLearningRequest;
use App\Jobs\SyncOnlineSession;
use App\Models\Kelas;
use App\Models\Mahasiswa;
use App\Models\OnlineEnrollment;
use App\Models\OnlineParticipant;
use App\Models\OnlineSession;
use App\Models\Pertemuan;
use App\Models\Presensi;
use App\Services\ZoomService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class OnlineLearningController extends Controller
{
    public function authorizeClass(Kelas $kelas): void
    {
        $user = auth()->user();
        abort_unless($user->isSuperAdmin() || ($user->role === 'admin_fakultas' && $user->fakultas_id && $user->fakultas_id === $kelas->dosen->prodi->fakultas_id) || ($user->role === 'dosen' && $user->dosen?->id === $kelas->dosen_id), 403);
    }

    public function kelas(Kelas $kelas): View
    {
        $this->authorizeClass($kelas);
        $students = Mahasiswa::query()->whereHas('krs', fn ($q) => $q->where('status', 'approved')->where('tahun_akademik_id', $kelas->tahun_akademik_id)->whereHas('krsDetail', fn ($q) => $q->where('kelas_id', $kelas->id)))->with('user')->get();
        $enrollments = OnlineEnrollment::query()->where('kelas_id', $kelas->id)->with('mahasiswa.user')->get();
        $meetings = Pertemuan::query()->byKelas($kelas->id)->with('jadwalKuliah')->orderBy('tanggal')->get();
        $sessions = OnlineSession::query()->whereIn('pertemuan_id', $meetings->pluck('id'))->with(['participants.mahasiswa.user', 'pertemuan.presensi'])->get();

        return view('online.kelas', compact('kelas', 'students', 'enrollments', 'meetings', 'sessions'));
    }

    public function enroll(OnlineLearningRequest $request, Kelas $kelas): RedirectResponse
    {
        $this->authorizeClass($kelas);
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validated();
        foreach ($data['mahasiswa_ids'] as $id) {
            abort_unless(Mahasiswa::query()->whereKey($id)->whereHas('krs', fn ($q) => $q->where('status', 'approved')->where('tahun_akademik_id', $kelas->tahun_akademik_id)->whereHas('krsDetail', fn ($q) => $q->where('kelas_id', $kelas->id)))->exists(), 422, 'Mahasiswa bukan peserta kelas yang sah.');
        }
        OnlineSession::query()->whereHas('pertemuan.jadwalKuliah', fn ($q) => $q->where('kelas_id', $kelas->id))->where('starts_at', '<=', now())->each(fn ($session) => $session->freezeRoster());
        foreach ($data['mahasiswa_ids'] as $id) {
            $enrollment = OnlineEnrollment::query()->firstOrNew(['kelas_id' => $kelas->id, 'mahasiswa_id' => $id]);
            $audit = $enrollment->audit ?? [];
            $audit[] = ['by' => $request->user()->id, 'at' => now()->toIso8601String(), 'previous' => $enrollment->only(['starts_at', 'ends_at', 'linked_by'])];
            $enrollment->fill(['linked_by' => $request->user()->id, 'starts_at' => CarbonImmutable::parse($data['starts_at'], 'Asia/Jakarta')->timezone(config('app.timezone')), 'ends_at' => empty($data['ends_at']) ? null : CarbonImmutable::parse($data['ends_at'], 'Asia/Jakarta')->timezone(config('app.timezone')), 'audit' => $audit])->save();
        }

        return back()->with('success', 'Peserta Online diperbarui. Histori pertemuan tetap tersimpan.');
    }

    public function end(OnlineEnrollment $enrollment): RedirectResponse
    {
        $this->authorizeClass(Kelas::query()->findOrFail($enrollment->kelas_id));
        abort_unless(auth()->user()->isAdmin(), 403);
        OnlineSession::query()->whereHas('pertemuan.jadwalKuliah', fn ($q) => $q->where('kelas_id', $enrollment->kelas_id))->where('starts_at', '<=', now())->each(fn ($session) => $session->freezeRoster());
        $audit = $enrollment->audit ?? [];
        $audit[] = ['by' => auth()->id(), 'at' => now()->toIso8601String(), 'action' => 'end'];
        $enrollment->update(['ends_at' => now()->timezone(config('app.timezone')), 'audit' => $audit]);

        return back()->with('success', 'Penautan berakhir untuk pertemuan berikutnya.');
    }

    public function session(OnlineLearningRequest $request, Pertemuan $pertemuan): RedirectResponse
    {
        return Cache::lock('zoom.schedule.'.$pertemuan->id, 240)->block(5, fn () => $this->schedule($request, $pertemuan));
    }

    private function schedule(OnlineLearningRequest $request, Pertemuan $pertemuan): RedirectResponse
    {
        $kelas = $pertemuan->jadwalKuliah->kelas;
        $this->authorizeClass($kelas);
        $data = $request->validated();
        $session = OnlineSession::query()->firstOrCreate(['pertemuan_id' => $pertemuan->id], ['starts_at' => CarbonImmutable::parse($data['starts_at'], 'Asia/Jakarta')->timezone(config('app.timezone')), 'ends_at' => CarbonImmutable::parse($data['ends_at'], 'Asia/Jakarta')->timezone(config('app.timezone'))]);
        abort_unless($session->starts_at->isFuture(), 422, 'Sesi yang telah dimulai tidak dapat dijadwal ulang.');
        abort_if($session->state === 'creation_uncertain', 422, 'Pembuatan Zoom belum dipastikan. Sinkronkan ulang sebelum mengubah jadwal.');
        abort_if($session->participants()->whereNotNull('accepted_at')->exists(), 422, 'Peserta sudah mengakses sesi. Batalkan dan buat pertemuan pengganti untuk menjaga histori.');
        $audit = $session->schedule_audit ?? [];
        $audit[] = ['by' => $request->user()->id, 'at' => now()->toIso8601String(), 'action' => 'schedule', 'previous' => $session->only(['starts_at', 'ends_at', 'meeting_id', 'state'])];
        $session->update(['starts_at' => CarbonImmutable::parse($data['starts_at'], 'Asia/Jakarta')->timezone(config('app.timezone')), 'ends_at' => CarbonImmutable::parse($data['ends_at'], 'Asia/Jakarta')->timezone(config('app.timezone')), 'state' => $session->meeting_id ? 'rescheduling' : 'pending', 'sync_state' => 'waiting', 'schedule_audit' => $audit]);
        $pertemuan->update(['tanggal' => CarbonImmutable::parse($data['starts_at'], 'Asia/Jakarta')->toDateString()]);
        SyncOnlineSession::dispatch($session->id);

        return back()->with('success', 'Sesi dijadwalkan. Sesi kurang dari 30 menit memerlukan penanganan dosen.');
    }

    public function sync(OnlineSession $session): RedirectResponse
    {
        $this->authorizeClass($session->pertemuan->jadwalKuliah->kelas);
        SyncOnlineSession::dispatch($session->id);

        return back()->with('success', 'Sinkronisasi masuk antrean.');
    }

    public function cancel(OnlineSession $session): RedirectResponse
    {
        $this->authorizeClass($session->pertemuan->jadwalKuliah->kelas);
        Cache::lock('zoom.schedule.'.$session->pertemuan_id, 240)->block(5, function () use ($session): void {
            $session->refresh();
            $audit = $session->schedule_audit ?? [];
            $audit[] = ['by' => auth()->id(), 'at' => now()->toIso8601String(), 'action' => 'cancel', 'meeting_id' => $session->meeting_id];
            $session->update(['state' => 'cancelled', 'schedule_audit' => $audit]);
            SyncOnlineSession::dispatch($session->id);

        });

        return back()->with('success', 'Sesi dibatalkan; tidak menghasilkan Alpa.');
    }

    public function host(OnlineSession $session, ZoomService $zoom): RedirectResponse
    {
        $this->authorizeClass($session->pertemuan->jadwalKuliah->kelas);
        abort_unless($session->meeting_id && $session->state !== 'cancelled' && now()->between($session->starts_at->copy()->subMinutes(15), $session->ends_at), 422, 'Meeting belum siap atau di luar waktu perkuliahan.');
        try {
            $url = $zoom->api()->get('/meetings/'.$session->meeting_id)->throw()->json('start_url');
        } catch (\Throwable) {
            return back()->withErrors(['zoom' => 'Meeting belum dapat dimulai. Periksa konfigurasi Zoom.']);
        }
        abort_unless(is_string($url) && str_starts_with($url, 'https://'), 502);

        return redirect()->away($url);
    }

    public function consent(OnlineSession $session): View
    {
        $this->studentAccess($session);

        return view('online.consent', compact('session'));
    }

    private function studentAccess(OnlineSession $session): void
    {
        $student = auth()->user()->mahasiswa;
        abort_unless($student && auth()->user()->role === 'mahasiswa', 403);
        $kelas = $session->pertemuan->jadwalKuliah->kelas;
        abort_unless($student->krs()->where('status', 'approved')->where('tahun_akademik_id', $kelas->tahun_akademik_id)->whereHas('krsDetail', fn ($q) => $q->where('kelas_id', $kelas->id))->exists(), 403);
        $session->freezeRoster();
        $session->refresh();
        $existing = $session->participants()->where('mahasiswa_id', $student->id)->exists();
        $linked = OnlineEnrollment::query()->where('kelas_id', $kelas->id)->where('mahasiswa_id', $student->id)->where('starts_at', '<=', $session->starts_at)->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $session->starts_at))->exists();
        abort_unless(($session->roster_frozen ? $existing : $linked), 403);
        abort_unless($session->state === 'ready' && $session->pertemuan->status !== 'libur' && now()->between($session->starts_at->copy()->subMinutes(15), $session->ends_at), 422, 'Meeting belum siap, jadwal berubah, atau sesi telah selesai.');
    }

    public function join(OnlineLearningRequest $request, OnlineSession $session, ZoomService $zoom): RedirectResponse
    {
        $this->studentAccess($session);
        $student = $request->user()->mahasiswa;

        return Cache::lock('zoom.register.'.$session->id.'.'.$student->id, 60)->block(5, function () use ($student, $session, $zoom, $request) {
            $participant = OnlineParticipant::query()->firstOrCreate(['online_session_id' => $session->id, 'mahasiswa_id' => $student->id]);
            $participant->update(['accepted_at' => now()->timezone(config('app.timezone')), 'terms_version' => config('zoom.terms_version')]);
            if (! $participant->join_url) {
                try {
                    $data = $zoom->register($session->meeting_id, $request->user()->email, $request->user()->name, $student->nim);
                    if (empty($data['registrant_id']) || empty($data['join_url']) || ! str_starts_with($data['join_url'], 'https://')) {
                        throw new \RuntimeException;
                    }
                    $participant->update(['registrant_id' => $data['registrant_id'], 'join_url' => $data['join_url']]);
                } catch (\Throwable) {
                    $participant->update(['state' => 'Perlu Verifikasi']);

                    return back()->withErrors(['zoom' => 'Registrasi Zoom belum tersedia. Hubungi dosen; presensi tidak akan disimpulkan dari klik tautan.']);
                }
            }

            return redirect()->away($participant->join_url);
        });
    }

    public function correct(OnlineLearningRequest $request, OnlineParticipant $participant): RedirectResponse
    {
        $session = $participant->session;
        $this->authorizeClass($session->pertemuan->jadwalKuliah->kelas);
        $data = $request->validated();
        $session->getConnection()->transaction(function () use ($request, $participant, $session, $data) {
            OnlineSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $attendance = Presensi::query()->firstOrNew(['pertemuan_id' => $session->pertemuan_id, 'mahasiswa_id' => $participant->mahasiswa_id]);
            $audit = $attendance->online_audit ?? [];
            $audit[] = ['at' => now()->toIso8601String(), 'by' => $request->user()->id, 'from' => $attendance->status, 'to' => $data['status'], 'reason' => $data['reason']];
            $attendance->fill(['status' => $data['status'], 'method' => 'online', 'manual_override' => true, 'keterangan' => $data['reason'], 'online_audit' => $audit])->save();
        });

        return back()->with('success', 'Koreksi dan catatan dosen disimpan.');
    }

    public function verify(OnlineLearningRequest $request, OnlineParticipant $participant, ZoomService $zoom): RedirectResponse
    {
        $this->authorizeClass($participant->session->pertemuan->jadwalKuliah->kelas);
        $data = $request->validated();
        try {
            $registration = $zoom->api()->get('/meetings/'.$participant->session->meeting_id.'/registrants/'.rawurlencode($data['registrant_id']))->throw()->json();
        } catch (\Throwable) {
            return back()->withErrors(['zoom' => 'Registrasi tidak dapat diverifikasi melalui Zoom.']);
        }
        abort_unless(($registration['email'] ?? null) === $participant->mahasiswa->user->email, 422, 'Identitas registrasi berbeda. Jangan memetakan berdasarkan nama.');
        abort_if($participant->session->participants()->where('registrant_id', $data['registrant_id'])->where('id', '!=', $participant->id)->exists(), 422, 'Registrasi sudah dipakai peserta lain.');
        $audit = $participant->verification_audit ?? [];
        $audit[] = ['by' => $request->user()->id, 'at' => now()->toIso8601String(), 'reason' => $data['reason'], 'registrant_id' => $data['registrant_id']];
        $participant->update(['registrant_id' => $data['registrant_id'], 'state' => 'Menunggu Sinkronisasi', 'verification_audit' => $audit]);
        SyncOnlineSession::dispatch($participant->online_session_id);

        return back()->with('success', 'Identitas registrasi telah diperiksa melalui Zoom.');
    }

    public function resolve(OnlineLearningRequest $request, OnlineSession $session): RedirectResponse
    {
        $this->authorizeClass($session->pertemuan->jadwalKuliah->kelas);
        $data = $request->validated();
        abort_unless($session->participants()->where('mahasiswa_id', $data['mahasiswa_id'])->exists(), 422);
        $row = collect($session->unmatched_participants ?? [])->firstWhere('_identity_key', $data['identity_key']);
        abort_unless($row, 422, 'Data peserta sudah berubah; sinkronkan ulang.');
        $session->getConnection()->transaction(function () use ($session, $data, $request): void {
            $locked = OnlineSession::query()->lockForUpdate()->findOrFail($session->id);
            $mappings = $locked->identity_mappings ?? [];
            abort_if(isset($mappings[$data['identity_key']]), 422, 'Identitas telah diverifikasi.');
            $mappings[$data['identity_key']] = ['mahasiswa_id' => (int) $data['mahasiswa_id'], 'by' => $request->user()->id, 'at' => now()->toIso8601String(), 'reason' => $data['reason']];
            $locked->update(['identity_mappings' => $mappings, 'report_fingerprint' => null]);
        });
        SyncOnlineSession::dispatch($session->id);

        return back()->with('success', 'Verifikasi manual dicatat. Durasi akan dihitung kembali dari laporan Zoom.');
    }
}
