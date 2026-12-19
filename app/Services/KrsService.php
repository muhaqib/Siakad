<?php

namespace App\Services;

use App\Exceptions\KrsException;
use App\Models\Kelas;
use App\Models\Krs;
use App\Models\KrsDetail;
use App\Models\Mahasiswa;
use Illuminate\Support\Facades\DB;

class KrsService
{
    protected AkademikService $akademikService;

    protected AkademikCalculationService $calculationService;

    protected PaymentAccessService $paymentAccessService;

    public function __construct(
        AkademikService $akademikService,
        AkademikCalculationService $calculationService,
        PaymentAccessService $paymentAccessService
    ) {
        $this->akademikService = $akademikService;
        $this->calculationService = $calculationService;
        $this->paymentAccessService = $paymentAccessService;
    }

    public function getActiveKrsOrNew(Mahasiswa $mahasiswa)
    {
        // Check payment obligation first
        $paymentAccess = $this->paymentAccessService->checkKrsAccess($mahasiswa);
        if (! $paymentAccess['allowed']) {
            throw KrsException::paymentRequired($paymentAccess['semester'], $paymentAccess['unpaid_payment']);
        }

        // Use cached Tahun Akademik from AkademikService
        $tahunAktif = $this->akademikService->getActiveTahun();
        if (! $tahunAktif) {
            throw KrsException::noActiveSemester();
        }

        return Krs::firstOrCreate(
            [
                'mahasiswa_id' => $mahasiswa->id,
                'tahun_akademik_id' => $tahunAktif->id,
            ],
            ['status' => 'draft']
        );
    }

    /**
     * Calculate max SKS based on last semester's IPS
     */
    public function getMaxSksForMahasiswa(Mahasiswa $mahasiswa): int
    {
        // Get IPS history to find last semester's IPS
        $ipsHistory = $this->calculationService->getIPSHistory($mahasiswa);

        // Filter only semesters with actual grades (IPS > 0)
        $semestersWithGrades = $ipsHistory->filter(fn ($s) => $s['ips'] > 0);

        if ($semestersWithGrades->isEmpty()) {
            // New student (semester 1) - use default max SKS
            return config('siakad.maks_sks.default', 24);
        }

        // Get the last semester's IPS
        $lastSemester = $semestersWithGrades->last();
        $lastIps = $lastSemester['ips'] ?? 0;

        // Calculate max SKS based on IPS using rules from config
        return $this->calculationService->getMaxSKS($lastIps);
    }

    /** @param array<int, int|string> $kelasIds */
    public function syncKelas(Krs $krs, array $kelasIds): void
    {
        DB::transaction(function () use ($krs, $kelasIds) {
            $krs = Krs::query()->lockForUpdate()->findOrFail($krs->id);
            if ($krs->status !== 'draft') {
                throw KrsException::locked();
            }

            $krs->krsDetail()->whereNotIn('kelas_id', $kelasIds)->delete();
            $existingIds = $krs->krsDetail()->pluck('kelas_id')->all();
            foreach ($kelasIds as $kelasId) {
                if (! in_array((int) $kelasId, $existingIds, true)) {
                    $krs->unsetRelation('krsDetail');
                    $this->addKelas($krs, (int) $kelasId);
                }
            }
        });
    }

    public function addKelas(Krs $krs, $kelasId)
    {
        $paymentAccess = $this->paymentAccessService->checkKrsAccess($krs->mahasiswa);
        if (! $paymentAccess['allowed']) {
            throw KrsException::paymentRequired($paymentAccess['semester'], $paymentAccess['unpaid_payment']);
        }

        return DB::transaction(function () use ($krs, $kelasId) {
            if ($krs->status !== 'draft') {
                throw KrsException::alreadySubmitted();
            }

            $kelas = Kelas::with('mataKuliah')->lockForUpdate()->findOrFail($kelasId);
            $semester = $this->paymentAccessService->determineStudentSemester($krs->mahasiswa);
            if ($kelas->tahun_akademik_id !== $krs->tahun_akademik_id
                || $kelas->mataKuliah->prodi_id !== $krs->mahasiswa->prodi_id
                || (int) $kelas->mataKuliah->semester !== $semester) {
                throw new KrsException('Kelas tidak sesuai dengan program studi, semester, atau tahun akademik Anda.');
            }

            // 1. Cek Kapasitas
            $terisi = KrsDetail::where('kelas_id', $kelasId)->count();
            if ($terisi >= $kelas->kapasitas) {
                throw KrsException::classFull($kelas->nama_kelas, $kelas->kapasitas);
            }

            // 2. Cek apakah mata kuliah sudah diambil di KRS ini (beda kelas)
            $mkTaken = $krs->krsDetail()->whereHas('kelas', function ($q) use ($kelas) {
                $q->where('mata_kuliah_id', $kelas->mata_kuliah_id);
            })->exists();

            if ($mkTaken) {
                throw KrsException::courseAlreadyTaken($kelas->mataKuliah->nama_mk);
            }

            // 3. Cek Batas SKS berdasarkan IPS semester lalu
            $sksSaatIni = $krs->krsDetail()->with('kelas.mataKuliah')->get()->sum(fn ($detail) => $detail->kelas->mataKuliah->sks);
            $sksBaru = $kelas->mataKuliah->sks;

            // Get mahasiswa from KRS and calculate max SKS based on IPS
            $mahasiswa = $krs->mahasiswa;
            $maxSks = $this->getMaxSksForMahasiswa($mahasiswa);

            if (($sksSaatIni + $sksBaru) > $maxSks) {
                throw KrsException::sksLimitExceeded($sksSaatIni, $sksBaru, $maxSks);
            }

            // Add
            return KrsDetail::create([
                'krs_id' => $krs->id,
                'kelas_id' => $kelasId,
            ]);
        });
    }

    public function removeKelas(Krs $krs, $detailId)
    {
        $paymentAccess = $this->paymentAccessService->checkKrsAccess($krs->mahasiswa);
        if (! $paymentAccess['allowed']) {
            throw KrsException::paymentRequired($paymentAccess['semester'], $paymentAccess['unpaid_payment']);
        }

        if ($krs->status !== 'draft') {
            throw KrsException::locked();
        }

        $detail = $krs->krsDetail()->findOrFail($detailId);
        $detail->delete();
    }

    public function submitKrs(Krs $krs)
    {
        $paymentAccess = $this->paymentAccessService->checkKrsAccess($krs->mahasiswa);
        if (! $paymentAccess['allowed']) {
            throw KrsException::paymentRequired($paymentAccess['semester'], $paymentAccess['unpaid_payment']);
        }

        if ($krs->status !== 'draft') {
            throw KrsException::alreadySubmitted();
        }

        if ($krs->krsDetail()->count() === 0) {
            throw KrsException::emptyKrs();
        }
        $krs->update(['status' => 'pending']);
    }

    public function approveKrs(Krs $krs)
    {
        if ($krs->status !== 'pending') {
            throw KrsException::invalidStatus($krs->status, 'pending');
        }
        $krs->update(['status' => 'approved']);
    }

    public function rejectKrs(Krs $krs)
    {
        if ($krs->status !== 'pending') {
            throw KrsException::invalidStatus($krs->status, 'pending');
        }
        $krs->update(['status' => 'rejected']);
    }
}
