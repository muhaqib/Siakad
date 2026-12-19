<?php

namespace App\Http\Controllers\Mahasiswa;

use App\Http\Controllers\Controller;
use App\Models\Kelas;
use App\Models\Krs;
use App\Models\OnlineEnrollment;
use App\Models\OnlineSession;
use App\Models\TahunAkademik;
use App\Services\AkademikCalculationService;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    protected AkademikCalculationService $calculationService;

    public function __construct(AkademikCalculationService $calculationService)
    {
        $this->calculationService = $calculationService;
    }

    public function index()
    {
        $user = Auth::user();
        $mahasiswa = $user->mahasiswa;

        if (! $mahasiswa) {
            abort(403, 'Unauthorized');
        }

        $mahasiswa->load(['prodi.fakultas', 'dosenPa.user']);

        // Calculate IPK
        $ipkData = $this->calculationService->calculateIPK($mahasiswa);

        // Get IPS History for chart
        $ipsHistory = $this->calculationService->getIPSHistory($mahasiswa);

        // Current semester IPS = last semester with actual grades (IPS > 0)
        $activeTA = TahunAkademik::where('is_active', true)->first();
        $semestersWithGrades = $ipsHistory->filter(fn ($s) => $s['ips'] > 0);
        $lastSemesterWithGrades = $semestersWithGrades->last();
        $currentIps = $lastSemesterWithGrades ? ['ips' => $lastSemesterWithGrades['ips'], 'total_sks' => $lastSemesterWithGrades['total_sks']] : null;

        // Max SKS for next semester based on last IPS
        $lastIps = $lastSemesterWithGrades['ips'] ?? 0;
        $maxSks = $this->calculationService->getMaxSKS($lastIps);

        // SKS per semester for chart
        $sksHistory = $ipsHistory->map(fn ($s) => [
            'semester' => $s['tahun_akademik'],
            'sks' => $s['total_sks'],
        ]);

        // Get current KRS status
        $currentKrs = Krs::where('mahasiswa_id', $mahasiswa->id)
            ->where('tahun_akademik_id', $activeTA?->id)
            ->first();

        // Grade distribution
        $gradeDistribution = $this->calculationService->getGradeDistribution($mahasiswa);

        // Greeting based on time
        $hour = now()->hour;
        if ($hour < 11) {
            $greeting = 'Selamat Pagi';
        } elseif ($hour < 15) {
            $greeting = 'Selamat Siang';
        } elseif ($hour < 18) {
            $greeting = 'Selamat Sore';
        } else {
            $greeting = 'Selamat Malam';
        }

        // Get today's classes from approved KRS
        $hariIni = now()->locale('id')->isoFormat('dddd');
        $hariSearch = ($hariIni === 'Minggu') ? ['Ahad', 'Minggu'] : [$hariIni];
        $jadwalHariIni = collect();

        if ($activeTA) {
            $kelasList = Kelas::whereHas('krsDetail', function ($q) use ($mahasiswa, $activeTA) {
                $q->whereHas('krs', fn ($q2) => $q2
                    ->where('mahasiswa_id', $mahasiswa->id)
                    ->where('tahun_akademik_id', $activeTA->id)
                    ->where('status', 'approved')
                );
            })->with(['mataKuliah', 'dosen.user', 'jadwal'])->get();

            foreach ($kelasList as $kelas) {
                foreach ($kelas->jadwal as $jadwal) {
                    if (in_array($jadwal->hari, $hariSearch)) {
                        $jadwalHariIni->push([
                            'kelas' => $kelas,
                            'jadwal' => $jadwal,
                        ]);
                    }
                }
            }

            $jadwalHariIni = $jadwalHariIni->sortBy(fn ($j) => $j['jadwal']->jam_mulai)->values();
        }

        $onlineEnrollments = OnlineEnrollment::query()->where('mahasiswa_id', $mahasiswa->id)->get()->keyBy('kelas_id');
        $onlineSessions = OnlineSession::query()
            ->where('ends_at', '>=', now()->subDays(2))->where('starts_at', '<=', now()->addDays(30))
            ->whereHas('pertemuan.jadwalKuliah.kelas', function ($q) use ($mahasiswa) {
                $q->whereHas('krsDetail.krs', fn ($q) => $q->where('mahasiswa_id', $mahasiswa->id)->whereColumn('krs.tahun_akademik_id', 'kelas.tahun_akademik_id')->where('status', 'approved'));
            })
            ->with(['pertemuan.presensi' => fn ($q) => $q->where('mahasiswa_id', $mahasiswa->id), 'pertemuan.jadwalKuliah.kelas.mataKuliah', 'pertemuan.jadwalKuliah.kelas.dosen.user', 'participants' => fn ($q) => $q->where('mahasiswa_id', $mahasiswa->id)])
            ->orderBy('starts_at')->get()->filter(function ($session) use ($onlineEnrollments) {
                if ($session->roster_frozen) {
                    return $session->participants->isNotEmpty();
                }
                $enrollment = $onlineEnrollments->get($session->pertemuan->jadwalKuliah->kelas_id);

                return $enrollment && $enrollment->starts_at->lte($session->starts_at) && (! $enrollment->ends_at || $enrollment->ends_at->gt($session->starts_at));
            });

        return view('mahasiswa.dashboard.index', compact('onlineSessions',
            'user', 'mahasiswa', 'ipkData', 'ipsHistory', 'currentIps',
            'maxSks', 'sksHistory', 'currentKrs', 'gradeDistribution',
            'greeting', 'activeTA', 'jadwalHariIni', 'hariIni'
        ));
    }
}
