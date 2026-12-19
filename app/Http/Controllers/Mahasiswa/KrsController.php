<?php

namespace App\Http\Controllers\Mahasiswa;

use App\Exceptions\KrsException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mahasiswa\StoreKrsRequest;
use App\Models\Kelas;
use App\Services\KrsService;
use App\Services\PaymentAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class KrsController extends Controller
{
    protected $krsService;

    protected PaymentAccessService $paymentAccessService;

    public function __construct(
        KrsService $krsService,
        PaymentAccessService $paymentAccessService
    ) {
        $this->krsService = $krsService;
        $this->paymentAccessService = $paymentAccessService;
    }

    public function index()
    {
        $mahasiswa = Auth::user()->mahasiswa;
        if (! $mahasiswa) {
            abort(403, 'Unauthorized');
        }

        // Check if student's payment is completed
        $paymentAccess = $this->paymentAccessService->checkKrsAccess($mahasiswa);
        if (! $paymentAccess['allowed']) {
            return view('mahasiswa.krs.index', [
                'isLocked' => true,
                'paymentAccess' => $paymentAccess,
                'unpaidPayment' => $paymentAccess['unpaid_payment'],
                'targetSemester' => $paymentAccess['semester'],
                'krs' => null,
                'availableKelas' => collect(),
            ]);
        }

        $krs = $this->krsService->getActiveKrsOrNew($mahasiswa);

        $krs->load(['krsDetail.kelas.mataKuliah', 'krsDetail.kelas.dosen.user', 'tahunAkademik']);
        $targetSemester = $paymentAccess['semester'];
        $availableKelas = Kelas::with(['mataKuliah', 'dosen.user'])
            ->withCount('krsDetail')
            ->where('tahun_akademik_id', $krs->tahun_akademik_id)
            ->whereHas('mataKuliah', fn ($query) => $query
                ->where('prodi_id', $mahasiswa->prodi_id)
                ->where('semester', $targetSemester))
            ->get();

        return view('mahasiswa.krs.index', [
            'isLocked' => false,
            'targetSemester' => $targetSemester,
            'mahasiswa' => $mahasiswa,
            'krs' => $krs,
            'availableKelas' => $availableKelas,
        ]);
    }

    public function store(StoreKrsRequest $request): RedirectResponse
    {
        $mahasiswa = Auth::user()->mahasiswa;

        try {
            $krs = $this->krsService->getActiveKrsOrNew($mahasiswa);
            if ($request->has('kelas_id')) {
                $this->krsService->addKelas($krs, $request->integer('kelas_id'));

                return back()->with('success', 'Kelas berhasil diambil');
            }

            $this->krsService->syncKelas($krs, $request->validated('kelas_ids', []));

            return back()->with('success', 'Pilihan KRS berhasil disimpan. Silakan ajukan KRS.');
        } catch (KrsException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }
    }

    public function destroy($detailId)
    {
        $mahasiswa = Auth::user()->mahasiswa;
        $krs = $this->krsService->getActiveKrsOrNew($mahasiswa);

        try {
            $this->krsService->removeKelas($krs, $detailId);

            return redirect()->back()->with('success', 'Kelas dibatalkan');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function submit()
    {
        $mahasiswa = Auth::user()->mahasiswa;
        $krs = $this->krsService->getActiveKrsOrNew($mahasiswa);

        try {
            $this->krsService->submitKrs($krs);

            return redirect()->back()->with('success', 'KRS berhasil diajukan');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function revise()
    {
        $mahasiswa = Auth::user()->mahasiswa;
        $krs = $this->krsService->getActiveKrsOrNew($mahasiswa);

        if ($krs->status !== 'rejected') {
            return redirect()->back()->with('error', 'Hanya KRS yang ditolak yang dapat direvisi');
        }

        $krs->update(['status' => 'draft', 'catatan' => null]);

        return redirect()->back()->with('success', 'KRS berhasil direset ke draft. Silakan edit dan ajukan kembali.');
    }
}
