<x-app-layout>
    <x-slot name="header">Perkuliahan Online</x-slot>

    <div class="mx-auto flex max-w-3xl flex-col gap-5">
        <a href="{{ route('mahasiswa.dashboard') }}" class="inline-flex items-center gap-2 self-start text-sm text-siakad-secondary transition hover:text-siakad-primary"><span aria-hidden="true">←</span> Kembali ke Dashboard</a>

        <section class="card-saas overflow-hidden" aria-labelledby="online-terms-title" x-data="{ accepted: false }">
            <div class="flex items-center gap-4 border-b border-siakad-light p-5 sm:p-6">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-siakad-primary/10 text-siakad-primary">
                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m9 12 2 2 4-4m-3 12s9-4 9-11V5l-9-3-9 3v6c0 7 9 11 9 11Z" /></svg>
                </span>
                <div class="flex flex-col gap-1">
                    <h1 id="online-terms-title" class="text-lg font-semibold text-siakad-dark">Sebelum Masuk Zoom</h1>
                    <p class="text-sm text-siakad-secondary">Baca dan setujui ketentuan perkuliahan online berikut.</p>
                </div>
            </div>

            <div class="flex flex-col gap-5 p-5 sm:p-6">
                <div class="flex flex-col gap-1 rounded-xl bg-gray-50 p-4 dark:bg-gray-800/50">
                    <p class="font-semibold text-siakad-dark">{{ $session->pertemuan->jadwalKuliah->kelas->mataKuliah->nama_mk }} · Kelas {{ $session->pertemuan->jadwalKuliah->kelas->nama_kelas }}</p>
                    <p class="text-sm text-siakad-secondary">{{ $session->starts_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}–{{ $session->ends_at->timezone('Asia/Jakarta')->format('H:i') }} WIB</p>
                </div>

                @if($errors->any())
                    <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300">{{ $errors->first() }}</div>
                @endif

                <ul class="flex list-disc flex-col gap-3 pl-5 text-sm leading-relaxed text-siakad-dark">
                    <li>Wajib menyalakan kamera selama kuliah, kecuali mendapat izin dosen. Pemeriksaan kamera dilakukan oleh dosen.</li>
                    <li>Gunakan identitas sendiri dan ikuti perkuliahan dengan tertib.</li>
                    <li>Total kehadiran minimal <strong>30 menit</strong> agar tercatat <strong>Hadir Online</strong>.</li>
                    <li>Membuka tautan saja tidak dihitung hadir.</li>
                    <li>Jika koneksi terputus, masuk kembali; durasi kehadiran akan dijumlahkan.</li>
                </ul>

                <form method="POST" action="{{ route('online.join', $session) }}" class="flex flex-col gap-5">
                    @csrf
                    <label for="online-accepted" class="flex cursor-pointer items-start gap-3 rounded-xl border border-siakad-light p-4 text-sm leading-relaxed text-siakad-dark">
                        <input id="online-accepted" type="checkbox" name="accepted" value="1" required x-model="accepted" class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300 text-siakad-primary focus:ring-siakad-primary dark:border-gray-600 dark:bg-gray-800">
                        <span>Saya telah membaca dan menyetujui ketentuan perkuliahan online.</span>
                    </label>
                    <div class="flex flex-col gap-3 border-t border-siakad-light pt-5 sm:flex-row sm:items-center sm:justify-between">
                        <p class="text-xs text-siakad-secondary">Versi ketentuan {{ config('zoom.terms_version') }}</p>
                        <button type="submit" disabled :disabled="!accepted" class="btn-primary-saas inline-flex min-h-[44px] items-center justify-center gap-2 rounded-lg px-5 py-2.5 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-50">Setuju dan Masuk Zoom <span aria-hidden="true">→</span></button>
                    </div>
                </form>
                <p class="text-xs leading-relaxed text-siakad-secondary">Anda akan diarahkan ke Zoom menggunakan tautan pribadi. Jangan bagikan tautan tersebut kepada mahasiswa lain.</p>
            </div>
        </section>
    </div>
</x-app-layout>
