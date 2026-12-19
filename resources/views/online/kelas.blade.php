<x-app-layout>
    <x-slot name="header">Peserta Online</x-slot>

    <div class="flex flex-col gap-6">
        <a href="{{ auth()->user()->isAdmin() ? route('admin.kelas.index') : route('dosen.presensi.kelas', $kelas) }}" class="inline-flex items-center gap-2 self-start text-sm text-siakad-secondary transition hover:text-siakad-primary"><span aria-hidden="true">←</span> Kembali ke {{ auth()->user()->isAdmin() ? 'Data Kelas' : 'Presensi Kelas' }}</a>

        <div class="card-saas flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-4">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-siakad-primary/10 text-siakad-primary">
                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m15 10 5-3v10l-5-3M5 7h8a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2Z" /></svg>
                </span>
                <div class="flex flex-col gap-1">
                    <h1 class="text-xl font-bold text-siakad-dark">{{ $kelas->mataKuliah->nama_mk }}</h1>
                    <p class="text-sm text-siakad-secondary">{{ $kelas->mataKuliah->kode_mk }} · Kelas {{ $kelas->nama_kelas }} · {{ $kelas->dosen->user->name }}</p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs font-medium">
                <span class="rounded-full bg-siakad-primary/10 px-3 py-1.5 text-siakad-primary">{{ $enrollments->filter(fn ($item) => !$item->ends_at || $item->ends_at->isFuture())->count() }} peserta online</span>
                <span class="rounded-full bg-gray-100 px-3 py-1.5 text-gray-600 dark:bg-gray-800 dark:text-gray-300">{{ $sessions->count() }} sesi Zoom</span>
            </div>
        </div>

        @if($errors->any())
            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300">
                <p class="font-semibold">Periksa kembali data berikut:</p>
                <ul class="flex list-disc flex-col gap-1 pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        <div class="rounded-xl border border-siakad-light bg-siakad-primary/5 p-4 text-sm leading-relaxed text-siakad-secondary">
            <p class="font-semibold text-siakad-dark">Bagaimana mahasiswa mendapatkan link?</p>
            <p>Setelah ditautkan dan sesi dijadwalkan, mahasiswa membuka <strong>Dashboard → Perkuliahan Online → Ikuti Kuliah Online</strong>. Tombol tersedia mulai 15 menit sebelum kuliah ketika meeting siap. Setelah menyetujui ketentuan, mahasiswa diarahkan ke tautan Zoom pribadi.</p>
        </div>

        <div class="grid grid-cols-1 items-start gap-6 {{ auth()->user()->isAdmin() ? 'lg:grid-cols-3' : '' }}">
            @if(auth()->user()->isAdmin())
                <section class="card-saas overflow-hidden" x-data="{ search: '' }" aria-labelledby="online-enrollment-title">
                    <div class="flex flex-col gap-1 border-b border-siakad-light px-5 py-4">
                        <h2 id="online-enrollment-title" class="font-semibold text-siakad-dark">Kelola Peserta Online</h2>
                        <p class="text-xs leading-relaxed text-siakad-secondary">Pilih peserta kelas. Penautan berlaku untuk pertemuan berikutnya pada kelas dan semester ini.</p>
                    </div>
                    <form method="POST" action="{{ route('online.enroll', $kelas) }}" class="flex flex-col gap-4 p-5">
                        @csrf
                        <div class="flex flex-col gap-2">
                            <x-input-label for="online-student-search" value="Cari mahasiswa" />
                            <input id="online-student-search" type="search" x-model="search" placeholder="Nama atau NIM..." class="input-saas min-w-0 w-full px-3 py-2.5 text-sm">
                        </div>
                        <fieldset class="max-h-64 overflow-y-auto rounded-lg border border-siakad-light">
                            <legend class="sr-only">Pilih mahasiswa dari peserta kelas yang sah</legend>
                            <div class="flex flex-col divide-y divide-gray-100 dark:divide-gray-800">
                                @forelse($students as $student)
                                    <label x-show="{{ Illuminate\Support\Js::from(strtolower($student->user->name.' '.$student->nim)) }}.includes(search.toLowerCase())" class="flex cursor-pointer items-center gap-3 p-3 transition hover:bg-gray-50 dark:hover:bg-gray-800/50">
                                        <input type="checkbox" name="mahasiswa_ids[]" value="{{ $student->id }}" @checked(in_array($student->id, old('mahasiswa_ids', []))) class="h-4 w-4 rounded border-gray-300 text-siakad-primary focus:ring-siakad-primary dark:border-gray-600 dark:bg-gray-800">
                                        <span class="flex min-w-0 flex-col gap-0.5"><span class="text-sm font-medium text-siakad-dark">{{ $student->user->name }}</span><span class="text-xs text-siakad-secondary">{{ $student->nim }}</span></span>
                                    </label>
                                @empty
                                    <p class="p-4 text-sm text-siakad-secondary">Belum ada peserta dengan KRS disetujui di kelas ini.</p>
                                @endforelse
                            </div>
                        </fieldset>
                        <div class="flex flex-col gap-2"><x-input-label for="online-enrollment-start" value="Mulai berlaku (WIB)" /><input id="online-enrollment-start" type="datetime-local" name="starts_at" value="{{ old('starts_at') }}" required class="input-saas min-w-0 w-full px-3 py-2.5 text-sm"></div>
                        <div class="flex flex-col gap-2"><x-input-label for="online-enrollment-end" value="Akhir berlaku (opsional, WIB)" /><input id="online-enrollment-end" type="datetime-local" name="ends_at" value="{{ old('ends_at') }}" class="input-saas min-w-0 w-full px-3 py-2.5 text-sm"></div>
                        <button type="submit" class="btn-primary-saas min-h-[44px] rounded-lg px-4 py-2.5 text-sm font-medium">Simpan Peserta Online</button>
                    </form>
                    @if($enrollments->isNotEmpty())
                        <div class="flex flex-col gap-3 border-t border-siakad-light p-5">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-siakad-secondary">Daftar Penautan</h3>
                            @foreach($enrollments as $enrollment)
                                <div class="flex flex-col gap-2 rounded-lg border border-siakad-light p-3">
                                    <p class="text-sm font-medium text-siakad-dark">{{ $enrollment->mahasiswa->user->name }}</p>
                                    <p class="text-xs leading-relaxed text-siakad-secondary">{{ $enrollment->starts_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} — {{ $enrollment->ends_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') ?? 'Tanpa batas akhir' }} WIB</p>
                                    @if(!$enrollment->ends_at || $enrollment->ends_at->isFuture())
                                        <form method="POST" action="{{ route('online.end', $enrollment) }}" onsubmit="return confirm('Akhiri penautan online untuk pertemuan berikutnya?')">@csrf<button type="submit" class="rounded-lg px-2 py-1 text-xs font-medium text-red-600 transition hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/20">Akhiri penautan</button></form>
                                    @else
                                        <span class="text-xs text-siakad-secondary">Penautan berakhir</span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif

            <section class="card-saas overflow-hidden {{ auth()->user()->isAdmin() ? 'lg:col-span-2' : '' }}" aria-labelledby="online-schedule-title">
                <div class="flex flex-col gap-1 border-b border-siakad-light px-5 py-4">
                    <h2 id="online-schedule-title" class="font-semibold text-siakad-dark">Jadwal Kuliah Online</h2>
                    <p class="text-xs leading-relaxed text-siakad-secondary">Siapkan Zoom dari pertemuan akademik yang sudah dibuat. Semua waktu menggunakan WIB.</p>
                </div>
                <div class="flex flex-col divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse($meetings as $meeting)
                        @php($existingSession = $sessions->firstWhere('pertemuan_id', $meeting->id))
                        <details class="group px-5 py-4" @if($meetings->count() === 1) open @endif>
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-3">
                                <span class="flex items-center gap-3"><span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-siakad-primary/10 text-sm font-bold text-siakad-primary">{{ $meeting->pertemuan_ke }}</span><span class="flex flex-col gap-0.5"><span class="text-sm font-medium text-siakad-dark">Pertemuan {{ $meeting->pertemuan_ke }}</span><span class="text-xs text-siakad-secondary">{{ $meeting->tanggal->format('d/m/Y') }} · {{ $existingSession?->stateLabel() ?? 'Belum dijadwalkan online' }}</span></span></span>
                                <span class="text-xs font-medium text-siakad-primary">Atur jadwal <span aria-hidden="true">⌄</span></span>
                            </summary>
                            <form method="POST" action="{{ route('online.session', $meeting) }}" class="flex flex-col gap-4 pt-4">
                                @csrf
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div class="flex flex-col gap-2"><x-input-label for="session-start-{{ $meeting->id }}" value="Mulai kuliah (WIB)" /><input id="session-start-{{ $meeting->id }}" type="datetime-local" name="starts_at" required value="{{ $existingSession ? $existingSession->starts_at->timezone('Asia/Jakarta')->format('Y-m-d\TH:i') : $meeting->tanggal->format('Y-m-d').'T'.$meeting->jadwalKuliah->jam_mulai->format('H:i') }}" class="input-saas min-w-0 w-full px-3 py-2.5 text-sm"></div>
                                    <div class="flex flex-col gap-2"><x-input-label for="session-end-{{ $meeting->id }}" value="Selesai kuliah (WIB)" /><input id="session-end-{{ $meeting->id }}" type="datetime-local" name="ends_at" required value="{{ $existingSession ? $existingSession->ends_at->timezone('Asia/Jakarta')->format('Y-m-d\TH:i') : $meeting->tanggal->format('Y-m-d').'T'.$meeting->jadwalKuliah->jam_selesai->format('H:i') }}" class="input-saas min-w-0 w-full px-3 py-2.5 text-sm"></div>
                                </div>
                                <button type="submit" class="btn-primary-saas min-h-[44px] self-start rounded-lg px-4 py-2.5 text-sm font-medium">{{ $existingSession ? 'Perbarui Jadwal Zoom' : 'Siapkan Zoom' }}</button>
                            </form>
                        </details>
                    @empty
                        <div class="flex flex-col items-center gap-3 px-5 py-10 text-center">
                            <p class="text-sm font-medium text-siakad-dark">Belum ada pertemuan kuliah</p>
                            <p class="max-w-sm text-sm text-siakad-secondary">Dosen perlu membuat pertemuan melalui halaman Presensi Kelas sebelum menjadwalkan Zoom.</p>
                            @if(auth()->user()->role === 'dosen')<a href="{{ route('dosen.presensi.pertemuan.create', $kelas) }}" class="btn-primary-saas rounded-lg px-4 py-2.5 text-sm font-medium">Buat Pertemuan</a>@endif
                        </div>
                    @endforelse
                </div>
                <p class="border-t border-siakad-light px-5 py-4 text-xs leading-relaxed text-siakad-secondary">Host tetap perlu memulai Zoom. Sesi kurang dari 30 menit memerlukan penanganan dosen dan tidak menghasilkan Alpa otomatis.</p>
            </section>
        </div>

        <div class="flex flex-col gap-4">
            <h2 class="text-lg font-semibold text-siakad-dark">Sesi dan Kehadiran</h2>
            @forelse($sessions as $session)
                @include('online.session')
            @empty
                <div class="card-saas flex flex-col items-center gap-2 p-8 text-center"><p class="font-medium text-siakad-dark">Belum ada sesi Zoom</p><p class="text-sm text-siakad-secondary">Pilih pertemuan pada Jadwal Kuliah Online, lalu tekan Siapkan Zoom.</p></div>
            @endforelse
        </div>
    </div>
</x-app-layout>
