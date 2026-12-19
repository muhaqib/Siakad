<section class="card-saas overflow-hidden" aria-label="Sesi pertemuan {{ $session->pertemuan->pertemuan_ke }}">
    <div class="flex flex-col gap-4 border-b border-siakad-light p-5 xl:flex-row xl:items-center xl:justify-between">
        <div class="flex flex-col gap-1">
            <h3 class="font-semibold text-siakad-dark">Pertemuan {{ $session->pertemuan->pertemuan_ke }}</h3>
            <p class="text-sm text-siakad-secondary">{{ $session->starts_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}–{{ $session->ends_at->timezone('Asia/Jakarta')->format('H:i') }} WIB</p>
            <p class="text-xs text-siakad-secondary">{{ $session->stateLabel() }} · {{ $session->syncLabel() }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <form method="POST" action="{{ route('online.host', $session) }}">
                @csrf
                <button type="submit" @disabled($session->state !== 'ready' || !now()->between($session->starts_at->copy()->subMinutes(15), $session->ends_at)) class="btn-primary-saas min-h-[44px] rounded-lg px-4 py-2.5 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-50">Mulai Zoom (host)</button>
            </form>
            <form method="POST" action="{{ route('online.sync', $session) }}">@csrf<button type="submit" class="btn-ghost-saas min-h-[44px] rounded-lg px-4 py-2.5 text-sm font-medium">Sinkronkan ulang</button></form>
            @if($session->state !== 'cancelled')<form method="POST" action="{{ route('online.cancel', $session) }}" onsubmit="return confirm('Batalkan sesi kuliah online ini?')">@csrf<button type="submit" class="min-h-[44px] rounded-lg px-3 py-2.5 text-sm font-medium text-red-600 transition hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/20">Batalkan sesi</button></form>@endif
        </div>
    </div>

    @if($session->sync_state === 'short_session' || $session->state === 'creation_uncertain')
        <div role="alert" class="border-b border-amber-200 bg-amber-50 px-5 py-4 text-sm leading-relaxed text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
            {{ $session->sync_state === 'short_session' ? 'Sesi kurang dari 30 menit. Dosen perlu menangani presensi secara manual dengan alasan.' : 'Pembuatan meeting belum dapat dipastikan. Admin perlu memeriksa akun Zoom sebelum mencoba membuat meeting lain.' }}
        </div>
    @endif

    @if($session->unmatched_participants)
        <details open class="border-b border-siakad-light p-5">
            <summary class="cursor-pointer text-sm font-semibold text-amber-700 dark:text-amber-300">Perlu Verifikasi — {{ count($session->unmatched_participants) }} peserta belum cocok</summary>
            <div class="flex flex-col gap-3 pt-3">
                <p class="text-xs leading-relaxed text-siakad-secondary">Periksa identitas peserta secara langsung. Nama tampilan saja tidak cukup. Dasar verifikasi wajib dicatat.</p>
                @foreach($session->unmatched_participants as $unmatched)
                    <div class="flex flex-col gap-3 rounded-lg border border-siakad-light p-4">
                        <p class="text-sm text-siakad-dark">{{ $unmatched['name'] ?? 'Peserta tanpa nama' }} · {{ $unmatched['join_time'] ?? 'Waktu belum tersedia' }}</p>
                        @if(!empty($unmatched['_identity_key']))
                            <form method="POST" action="{{ route('online.resolve', $session) }}" class="grid grid-cols-1 items-end gap-3 lg:grid-cols-3">
                                @csrf
                                <input type="hidden" name="identity_key" value="{{ $unmatched['_identity_key'] }}">
                                <label class="flex flex-col gap-2 text-xs text-siakad-secondary">Mahasiswa yang telah diverifikasi<select name="mahasiswa_id" required class="input-saas min-w-0 w-full px-3 py-2.5 text-sm"><option value="">Pilih mahasiswa</option>@foreach($session->participants as $candidate)<option value="{{ $candidate->mahasiswa_id }}">{{ $candidate->mahasiswa->nim }} — {{ $candidate->mahasiswa->user->name }}</option>@endforeach</select></label>
                                <label class="flex flex-col gap-2 text-xs text-siakad-secondary">Dasar verifikasi<input name="reason" required minlength="5" maxlength="1000" placeholder="Bukti pemeriksaan identitas" class="input-saas min-w-0 w-full px-3 py-2.5 text-sm"></label>
                                <button type="submit" class="btn-ghost-saas min-h-[44px] rounded-lg px-4 py-2.5 text-sm font-medium">Catat verifikasi manual</button>
                            </form>
                        @else
                            <p class="text-xs text-siakad-secondary">Identitas sesi tidak tersedia. Gunakan koreksi presensi dengan alasan.</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </details>
    @endif

    <div class="overflow-x-auto">
        <table class="w-full min-w-[850px] text-left text-sm">
            <caption class="sr-only">Kehadiran peserta online pertemuan {{ $session->pertemuan->pertemuan_ke }}</caption>
            <thead class="border-b border-siakad-light bg-gray-50 text-xs uppercase tracking-wide text-siakad-secondary dark:bg-gray-800/50"><tr><th scope="col" class="px-5 py-3">Mahasiswa</th><th scope="col" class="px-4 py-3">Masuk / Keluar (WIB)</th><th scope="col" class="px-4 py-3">Durasi</th><th scope="col" class="px-4 py-3">Presensi</th><th scope="col" class="px-5 py-3">Tindakan</th></tr></thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                @forelse($session->participants as $participant)
                    @php($academicAttendance = $session->pertemuan->presensi->firstWhere('mahasiswa_id', $participant->mahasiswa_id))
                    <tr class="align-top transition hover:bg-gray-50 dark:hover:bg-gray-800/30">
                        <td class="px-5 py-4"><div class="flex flex-col gap-1"><p class="font-medium text-siakad-dark">{{ $participant->mahasiswa->user->name }}</p><p class="text-xs text-siakad-secondary">{{ $participant->mahasiswa->nim }}</p><span class="self-start rounded-full bg-siakad-primary/10 px-2 py-0.5 text-xs text-siakad-primary">Peserta Online</span></div></td>
                        <td class="px-4 py-4 text-siakad-secondary">{{ $participant->first_join_at?->timezone('Asia/Jakarta')->format('H:i:s') ?? '—' }} / {{ $participant->last_leave_at?->timezone('Asia/Jakarta')->format('H:i:s') ?? '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-4 font-medium text-siakad-dark">{{ intdiv($participant->duration_seconds, 60) }} menit {{ $participant->duration_seconds % 60 }} detik</td>
                        <td class="px-4 py-4"><div class="flex flex-col gap-1"><p class="font-medium text-siakad-dark">{{ $academicAttendance?->getStatusLabel() ?? 'Belum tercatat' }}</p><p class="text-xs text-siakad-secondary">{{ $participant->state }}</p></div></td>
                        <td class="w-72 px-5 py-4">
                            <details>
                                <summary class="cursor-pointer text-sm font-medium text-siakad-primary">Koreksi presensi</summary>
                                <form method="POST" action="{{ route('online.correct', $participant) }}" class="flex flex-col gap-3 pt-3">
                                    @csrf
                                    <label class="flex flex-col gap-1 text-xs text-siakad-secondary">Status presensi<select name="status" class="input-saas min-w-0 w-full px-3 py-2 text-sm">@foreach(['hadir' => 'Hadir Online', 'izin' => 'Izin', 'sakit' => 'Sakit', 'alpa' => 'Alpa'] as $value => $label)<option value="{{ $value }}" @selected($academicAttendance?->status === $value)>{{ $label }}</option>@endforeach</select></label>
                                    <label class="flex flex-col gap-1 text-xs text-siakad-secondary">Alasan / catatan kamera<textarea name="reason" required minlength="5" maxlength="1000" rows="2" placeholder="Tuliskan alasan koreksi atau catatan dosen" class="input-saas min-w-0 w-full px-3 py-2 text-sm"></textarea></label>
                                    <button type="submit" class="btn-primary-saas min-h-[44px] rounded-lg px-3 py-2 text-xs font-medium">Simpan koreksi</button>
                                </form>
                            </details>
                            <details class="pt-3">
                                <summary class="cursor-pointer text-xs text-siakad-secondary">Verifikasi registrasi Zoom</summary>
                                <form method="POST" action="{{ route('online.verify', $participant) }}" class="flex flex-col gap-3 pt-3">
                                    @csrf
                                    <label class="flex flex-col gap-1 text-xs text-siakad-secondary">Registrant ID<input name="registrant_id" required placeholder="ID registrasi dari Zoom" class="input-saas min-w-0 w-full px-3 py-2 text-sm"></label>
                                    <label class="flex flex-col gap-1 text-xs text-siakad-secondary">Dasar verifikasi<input name="reason" required minlength="5" maxlength="1000" placeholder="Bukti pemeriksaan identitas" class="input-saas min-w-0 w-full px-3 py-2 text-sm"></label>
                                    <button type="submit" class="btn-ghost-saas min-h-[44px] rounded-lg px-3 py-2 text-xs font-medium">Verifikasi melalui Zoom</button>
                                </form>
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-5 py-10 text-center text-sm text-siakad-secondary">Daftar peserta sesi akan ditetapkan saat kuliah dimulai. Mahasiswa yang masuk lebih awal akan tampil setelah menyetujui ketentuan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
