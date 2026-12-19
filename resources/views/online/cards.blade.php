@if($onlineSessions->isNotEmpty())
    <section class="card-saas mb-6 overflow-hidden" aria-labelledby="online-classes-title">
        <div class="flex flex-col gap-3 border-b border-siakad-light px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-siakad-primary/10 text-siakad-primary">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m15 10 5-3v10l-5-3M5 7h8a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2Z" /></svg>
                </span>
                <div class="flex flex-col gap-0.5">
                    <h2 id="online-classes-title" class="font-semibold text-siakad-dark">Perkuliahan Online</h2>
                    <p class="text-xs text-siakad-secondary">Masuk Zoom langsung dari SIAKAD sesuai jadwal kelas Anda.</p>
                </div>
            </div>
            <span class="self-start rounded-full bg-siakad-primary/10 px-3 py-1 text-xs font-medium text-siakad-primary">{{ $onlineSessions->count() }} sesi kuliah</span>
        </div>

        <div class="grid grid-cols-1 gap-4 p-4 sm:p-5 xl:grid-cols-2">
            @foreach($onlineSessions as $onlineSession)
                @php
                    $participant = $onlineSession->participants->firstWhere('mahasiswa_id', $mahasiswa->id);
                    $kelasOnline = $onlineSession->pertemuan->jadwalKuliah->kelas;
                    $opensAt = $onlineSession->starts_at->copy()->subMinutes(15);
                    $isCancelled = $onlineSession->state === 'cancelled' || $onlineSession->pertemuan->status === 'libur';
                    $hasEnded = now()->gt($onlineSession->ends_at);
                    $canJoin = !$isCancelled && $onlineSession->state === 'ready' && now()->between($opensAt, $onlineSession->ends_at);
                    $attendance = $onlineSession->pertemuan->presensi->first();
                @endphp
                <article class="flex flex-col gap-4 rounded-xl border border-siakad-light p-4 sm:p-5" data-online-session="{{ $onlineSession->id }}">
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex min-w-0 flex-col gap-1">
                            <p class="text-xs font-medium text-siakad-secondary">{{ $kelasOnline->mataKuliah->kode_mk }} · Kelas {{ $kelasOnline->nama_kelas }}</p>
                            <h3 class="font-semibold text-siakad-dark">{{ $kelasOnline->mataKuliah->nama_mk }}</h3>
                            <p class="text-sm text-siakad-secondary">{{ $kelasOnline->dosen->user->name }}</p>
                        </div>
                        <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-medium {{ $canJoin ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300' }}">
                            {{ $isCancelled ? 'Dibatalkan' : ($hasEnded ? 'Selesai' : ($canJoin ? 'Akses dibuka' : 'Terjadwal')) }}
                        </span>
                    </div>
                    <div class="flex flex-col gap-1 rounded-lg bg-gray-50 px-3 py-2.5 text-sm dark:bg-gray-800/50">
                        <p class="font-medium text-siakad-dark">{{ $onlineSession->starts_at->timezone('Asia/Jakarta')->translatedFormat('l, d F Y') }}</p>
                        <p class="text-siakad-secondary">{{ $onlineSession->starts_at->timezone('Asia/Jakarta')->format('H:i') }}–{{ $onlineSession->ends_at->timezone('Asia/Jakarta')->format('H:i') }} WIB · Pertemuan {{ $onlineSession->pertemuan->pertemuan_ke }}</p>
                    </div>
                    <dl class="grid grid-cols-2 gap-4 text-sm">
                        <div class="flex flex-col gap-1"><dt class="text-xs text-siakad-secondary">Durasi tercatat</dt><dd class="font-semibold text-siakad-dark">{{ intdiv($participant?->duration_seconds ?? 0, 60) }} menit <span class="text-xs font-normal text-siakad-secondary">/ min. 30 menit</span></dd></div>
                        <div class="flex flex-col gap-1"><dt class="text-xs text-siakad-secondary">Presensi</dt><dd class="font-semibold text-siakad-dark">{{ $attendance?->getStatusLabel() ?? 'Belum tercatat' }}</dd></div>
                    </dl>
                    <div class="flex flex-col gap-1 text-xs text-siakad-secondary">
                        <p>{{ $isCancelled ? 'Sesi dibatalkan. Tidak ada akses Zoom untuk pertemuan ini.' : $onlineSession->stateLabel() }} · {{ $participant?->state ?? 'Belum masuk' }}</p>
                        @if(!$isCancelled && ($hasEnded || in_array($onlineSession->sync_state, ['error', 'verification', 'short_session', 'host_conflict'])))
                            <p>{{ $onlineSession->syncLabel() }}</p>
                        @endif
                    </div>
                    <div class="flex flex-col gap-2 border-t border-siakad-light pt-4">
                        @if($canJoin)
                            <a href="{{ route('online.consent', $onlineSession) }}" class="btn-primary-saas inline-flex min-h-[44px] items-center justify-center gap-2 rounded-lg px-4 py-2.5 text-sm font-medium">Ikuti Kuliah Online <span aria-hidden="true">→</span></a>
                            <p class="text-center text-xs text-siakad-secondary">Baca ketentuan, lalu masuk menggunakan tautan pribadi Anda.</p>
                        @else
                            <button type="button" disabled class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-gray-100 px-4 py-2.5 text-sm font-medium text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                                {{ $isCancelled ? 'Sesi dibatalkan' : ($hasEnded ? 'Sesi selesai' : 'Akses Zoom belum tersedia') }}
                            </button>
                            <p class="text-xs leading-relaxed text-siakad-secondary">
                                @if(!$isCancelled && !$hasEnded)
                                    Akses dibuka {{ $opensAt->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB, 15 menit sebelum kuliah.
                                    @if($onlineSession->state !== 'ready') Meeting belum siap. Silakan periksa kembali atau hubungi dosen. @endif
                                @elseif($hasEnded && !$isCancelled)
                                    Hasil kehadiran diperbarui setelah sinkronisasi Zoom selesai.
                                @endif
                            </p>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    </section>
@endif
