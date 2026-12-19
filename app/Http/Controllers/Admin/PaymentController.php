<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Fakultas;
use App\Models\Mahasiswa;
use App\Models\PaymentHistory;
use App\Models\Prodi;
use App\Models\StudentPayment;
use App\Models\TahunAkademik;
use App\Services\ActivityLogService;
use App\Services\PaymentAccessService;
use App\Services\PaymentInitializationService;
use App\Services\PaymentService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymentService $paymentService,
        protected PaymentAccessService $paymentAccessService,
        protected PaymentInitializationService $initializationService,
        protected ActivityLogService $activityLogService
    ) {}

    public function index(Request $request)
    {
        $user = Auth::user();
        $fakultasId = $user->isSuperAdmin() ? $request->get('fakultas_id') : $user->fakultas_id;
        $tahunAktif = TahunAkademik::where('is_active', true)->first();

        // 1. Base query untuk cakupan akademik (Fakultas, Prodi, Angkatan)
        $baseQuery = Mahasiswa::query();

        if ($fakultasId) {
            $baseQuery->whereHas('prodi', fn ($q) => $q->where('fakultas_id', $fakultasId));
        }

        if ($prodiId = $request->get('prodi_id')) {
            $baseQuery->where('prodi_id', $prodiId);
        }

        if ($angkatan = $request->get('angkatan')) {
            $baseQuery->where('angkatan', $angkatan);
        }

        // 2. Hitung statistik status & kelompokkan ID berdasarkan semester yang sedang berjalan
        // Dihitung SEBELUM search agar badge counter di tab nav selalu menampilkan total yang benar
        $allStudents = (clone $baseQuery)->with(['payments.paymentType'])->get();

        $statusStats = [
            'all' => $allStudents->count(),
            'debt' => 0,
            'partial' => 0,
            'paid' => 0,
        ];

        $debtStudentIds = [];
        $partialStudentIds = [];
        $paidStudentIds = [];

        foreach ($allStudents as $m) {
            if ($m->payments->isEmpty()) {
                $this->initializationService->initializeStudentPayments($m, $tahunAktif);
                $m->load('payments.paymentType');
            }

            $activeSemester = $this->paymentAccessService->determineStudentSemester($m, $tahunAktif);

            $semPayments = $m->payments->filter(function ($p) use ($activeSemester) {
                if (! $p->paymentType) {
                    return false;
                }
                if ($p->paymentType->category === 'semester' && (int) $p->paymentType->semester === (int) $activeSemester) {
                    return true;
                }
                if ((int) $activeSemester === 1 && in_array($p->paymentType->category, ['registration', 'registrasi'])) {
                    return true;
                }

                return false;
            });

            $kewajibanSem = (float) $semPayments->sum('amount');
            $dibayarSem = (float) $semPayments->sum('paid_amount');
            $tunggakanSem = max(0, $kewajibanSem - $dibayarSem);

            if ($kewajibanSem > 0 && $tunggakanSem <= 0) {
                $statusStats['paid']++;
                $paidStudentIds[] = $m->id;
            } elseif ($dibayarSem > 0 && $tunggakanSem > 0) {
                $statusStats['partial']++;
                $partialStudentIds[] = $m->id;
                $statusStats['debt']++;
                $debtStudentIds[] = $m->id;
            } else {
                $statusStats['debt']++;
                $debtStudentIds[] = $m->id;
            }
        }

        // 3. Query untuk daftar mahasiswa yang ditampilkan
        $query = clone $baseQuery;

        // Filter berdasarkan status semester berjalan
        $status = $request->get('status');
        if ($status === 'unpaid' || $status === 'debt') {
            $query->whereIn('id', $debtStudentIds);
        } elseif ($status === 'partial') {
            $query->whereIn('id', $partialStudentIds);
        } elseif ($status === 'paid') {
            $query->whereIn('id', $paidStudentIds);
        }

        // Search: NIM, Nama Mahasiswa, Email (hanya memfilter data pada tab yang aktif)
        if ($request->filled('search')) {
            $search = $request->string('search')->squish();

            $query->where(function ($q) use ($search) {
                $q->where('nim', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $mahasiswaList = $query->with([
            'user',
            'prodi.fakultas',
            'payments.paymentType',
        ])
            ->orderBy('nim', 'asc')
            ->paginate(15)
            ->withQueryString();

        // Calculate summary and semester data for each student
        $mahasiswaList->getCollection()->transform(function ($m) use ($tahunAktif) {
            if ($m->payments->isEmpty()) {
                $this->initializationService->initializeStudentPayments($m, $tahunAktif);
                $m->load('payments.paymentType');
            }

            $activeSemester = $this->paymentAccessService->determineStudentSemester($m, $tahunAktif);
            $semesterIniPayments = $m->payments->filter(function ($p) use ($activeSemester) {
                if (! $p->paymentType) {
                    return false;
                }
                if ($p->paymentType->category === 'semester' && (int) $p->paymentType->semester === (int) $activeSemester) {
                    return true;
                }
                if ((int) $activeSemester === 1 && in_array($p->paymentType->category, ['registration', 'registrasi'])) {
                    return true;
                }

                return false;
            });

            $kewajibanSem = (float) $semesterIniPayments->sum('amount');
            $dibayarSem = (float) $semesterIniPayments->sum('paid_amount');
            $tunggakanSem = max(0, $kewajibanSem - $dibayarSem);
            $persenLunasSem = $kewajibanSem > 0 ? min(100, (int) round(($dibayarSem / $kewajibanSem) * 100)) : 0;

            $totalKewajiban = (float) $m->payments->sum('amount');
            $totalDibayar = (float) $m->payments->sum('paid_amount');
            $sisaTunggakan = max(0, $totalKewajiban - $totalDibayar);
            $persenLunas = $totalKewajiban > 0 ? min(100, (int) round(($totalDibayar / $totalKewajiban) * 100)) : 0;

            if ($kewajibanSem > 0 && $tunggakanSem <= 0) {
                $semesterStatus = 'paid';
            } elseif ($dibayarSem > 0 && $tunggakanSem > 0) {
                $semesterStatus = 'partial';
            } else {
                $semesterStatus = 'unpaid';
            }

            $m->active_semester = $activeSemester;
            $m->kewajiban_semester_ini = $kewajibanSem;
            $m->dibayar_semester_ini = $dibayarSem;
            $m->tunggakan_semester_ini = $tunggakanSem;
            $m->persen_lunas_semester_ini = $persenLunasSem;
            $m->semester_status = $semesterStatus;

            $m->total_kewajiban = $totalKewajiban;
            $m->total_dibayar = $totalDibayar;
            $m->sisa_tunggakan = $sisaTunggakan;
            $m->persen_lunas = $persenLunas;
            $m->next_payment = $this->paymentAccessService->getNextPaymentToPay($m);

            return $m;
        });

        // Option lists for filter
        $fakultasList = $user->isSuperAdmin() ? Fakultas::orderBy('nama')->get() : collect();
        $prodiQuery = Prodi::query();
        if ($fakultasId) {
            $prodiQuery->where('fakultas_id', $fakultasId);
        }
        $prodiList = $prodiQuery->orderBy('nama')->get();
        $angkatanList = Mahasiswa::distinct()->whereNotNull('angkatan')->pluck('angkatan')->sort()->reverse();

        return view('admin.payments.index', compact(
            'mahasiswaList',
            'fakultasList',
            'prodiList',
            'angkatanList',
            'user',
            'statusStats',
            'tahunAktif'
        ));
    }

    public function studentPayments(Mahasiswa $mahasiswa)
    {
        $user = Auth::user();
        $this->paymentService->authorizeStudentAccess($mahasiswa, $user);

        // Auto-initialize if empty
        if ($mahasiswa->payments()->count() === 0) {
            $this->initializationService->initializeStudentPayments($mahasiswa);
        }

        $mahasiswa->load([
            'user',
            'prodi.fakultas',
            'dosenPa.user',
        ]);

        $payments = $this->paymentAccessService->getOrderedPayments($mahasiswa);
        $payments->loadMissing([
            'paymentType',
            'tahunAkademik',
            'confirmedBy',
            'histories.performer',
        ]);

        // Attach sequence prerequisite and check info
        $payments->each(function ($p) {
            $unpaidPrereq = $this->paymentAccessService->getUnpaidPrerequisite($p);
            $check = $this->paymentAccessService->canExecutePayment($p);
            $p->unpaid_prereq = $unpaidPrereq;
            $p->is_ready = ($unpaidPrereq === null && ! $p->isPaid());
            $p->execution_check = $check;
        });

        $activeSemester = $this->paymentAccessService->determineStudentSemester($mahasiswa);
        $krsAccess = $this->paymentAccessService->checkKrsAccess($mahasiswa, $activeSemester);

        // Note: KRS access is now determined dynamically by PaymentAccessService
        // based on the minimum payment threshold. is_krs_unlocked is for admin dispensation only.

        $totalKewajiban = (float) $payments->sum('amount');
        $totalDibayar = (float) $payments->sum('paid_amount');
        $sisaTunggakan = max(0, $totalKewajiban - $totalDibayar);
        $persenLunas = $totalKewajiban > 0 ? min(100, (int) round(($totalDibayar / $totalKewajiban) * 100)) : 0;

        // Tunggakan semester berjalan mahasiswa ini
        $semesterIniPayments = $payments->filter(function ($p) use ($activeSemester) {
            if (! $p->paymentType) {
                return false;
            }
            if ($p->paymentType->category === 'semester' && (int) $p->paymentType->semester === (int) $activeSemester) {
                return true;
            }
            if ((int) $activeSemester === 1 && $p->paymentType->category === 'registration') {
                return true;
            }

            return false;
        });
        $tunggakanSemesterIni = (float) $semesterIniPayments->sum('remaining_amount');

        $recentTransactions = $this->paymentService->getTransactionHistory($mahasiswa);

        return view('admin.payments.student', compact(
            'mahasiswa',
            'payments',
            'recentTransactions',
            'activeSemester',
            'krsAccess',
            'totalKewajiban',
            'totalDibayar',
            'sisaTunggakan',
            'tunggakanSemesterIni',
            'persenLunas',
            'user'
        ));
    }

    /**
     * Buka / Kunci Akses KRS untuk Mahasiswa (Dispensasi Pembayaran).
     */
    public function toggleKrsLock(Mahasiswa $mahasiswa): RedirectResponse
    {
        $user = Auth::user();
        $this->paymentService->authorizeStudentAccess($mahasiswa, $user);

        $activeSemester = $this->paymentAccessService->determineStudentSemester($mahasiswa);
        $krsAccess = $this->paymentAccessService->checkKrsAccess($mahasiswa, $activeSemester);
        $isCurrentlyOpen = (bool) ($mahasiswa->is_krs_unlocked || ($krsAccess['allowed'] ?? false));

        $newStatus = ! $isCurrentlyOpen;
        $mahasiswa->update(['is_krs_unlocked' => $newStatus]);

        $statusText = $newStatus ? 'DIBUKA (Dispensasi Pembayaran Aktif)' : 'DIKUNCI KEMBALI';
        $msg = "Akses KRS untuk mahasiswa {$mahasiswa->user->name} ({$mahasiswa->nim}) berhasil {$statusText}.";

        $this->activityLogService->log(
            action: ($newStatus ? 'Buka Kunci KRS' : 'Kunci Akses KRS')." mahasiswa {$mahasiswa->user->name} ({$mahasiswa->nim})",
            model: $mahasiswa,
            changes: [
                'is_krs_unlocked' => $newStatus,
                'admin' => $user->name,
            ]
        );

        return redirect()->back()->with('success', $msg);
    }

    /**
     * Proses Pembayaran Tunai (Cash) Mahasiswa oleh Kasir Admin.
     */
    public function cashPay(Request $request, Mahasiswa $mahasiswa): RedirectResponse
    {
        $user = Auth::user();
        $this->paymentService->authorizeStudentAccess($mahasiswa, $user);

        $mahasiswaId = $mahasiswa->id;

        $validated = $request->validate([
            'payment_date' => 'required|date',
            'payment_method' => 'nullable|in:Tunai,Transfer',
            'notes' => 'nullable|string|max:500',
            'reference_number' => 'nullable|string|max:100',
            'bills' => 'required|array|min:1',
            'bills.*.id' => [
                'required',
                Rule::exists('student_payments', 'id')->where('mahasiswa_id', $mahasiswaId),
            ],
            'bills.*.amount' => 'required|numeric|min:0',
        ]);

        $bills = collect($validated['bills'])->filter(fn ($b) => (float) ($b['amount'] ?? 0) > 0);

        if ($bills->isEmpty()) {
            return redirect()->back()->with('error', 'Pilih minimal satu tagihan dengan nominal pembayaran lebih dari Rp 0.');
        }

        $paymentMethod = $validated['payment_method'] ?? 'Tunai';

        try {
            DB::beginTransaction();

            $totalPaid = 0;
            $processedCount = 0;

            $prefix = $paymentMethod === 'Transfer' ? 'TRF-' : 'CASH-';
            $transactionRef = ! empty($validated['reference_number'] ?? null)
                ? $validated['reference_number']
                : ($prefix.now()->format('Ymd').'-'.strtoupper(Str::random(6)));

            foreach ($bills as $billItem) {
                $payment = StudentPayment::where('id', $billItem['id'])
                    ->where('mahasiswa_id', $mahasiswa->id)
                    ->firstOrFail();

                if ($payment->isPaid()) {
                    continue;
                }

                $payAmount = min((float) $billItem['amount'], (float) $payment->remaining_amount);

                if ($payAmount <= 0) {
                    continue;
                }

                $defaultNote = $paymentMethod === 'Transfer'
                    ? 'Transfer'
                    : 'Tunai';

                $payNotes = ! empty($validated['notes'] ?? null)
                    ? $validated['notes']
                    : $defaultNote;

                $this->paymentService->confirmPayment($payment, [
                    'payment_date' => $validated['payment_date'],
                    'payment_method' => $paymentMethod,
                    'pay_amount' => $payAmount,
                    'reference_number' => $transactionRef,
                    'notes' => $payNotes,
                ], $user);

                $totalPaid += $payAmount;
                $processedCount++;
            }

            DB::commit();

            $formattedTotal = number_format($totalPaid, 0, ',', '.');
            $methodLabel = $paymentMethod === 'Transfer' ? 'transfer' : 'tunai';

            return redirect()->back()
                ->with('success', "Pembayaran {$methodLabel} sebesar Rp {$formattedTotal} untuk {$processedCount} tagihan berhasil diproses.")
                ->with('last_transaction_ref', $transactionRef);
        } catch (\Exception $e) {
            DB::rollBack();

            return redirect()->back()->with('error', 'Gagal memproses pembayaran: '.$e->getMessage());
        }
    }

    public function show(StudentPayment $payment)
    {
        $user = Auth::user();
        $this->paymentService->authorizePaymentAccess($payment, $user);

        $payment->load([
            'mahasiswa.user',
            'mahasiswa.prodi.fakultas',
            'paymentType',
            'tahunAkademik',
            'confirmedBy',
            'histories.performer',
        ]);

        $unpaidPrereq = $this->paymentAccessService->getUnpaidPrerequisite($payment);
        $check = $this->paymentAccessService->canExecutePayment($payment);

        return view('admin.payments.show', compact('payment', 'user', 'unpaidPrereq', 'check'));
    }

    public function confirm(Request $request, StudentPayment $payment)
    {
        $user = Auth::user();
        $this->paymentService->authorizePaymentAccess($payment, $user);

        $validated = $request->validate([
            'payment_date' => 'required|date',
            'payment_method' => 'required|in:Tunai,Transfer,Lainnya,QRIS,Virtual Account',
            'paid_amount' => 'nullable|numeric|min:0',
            'pay_amount' => 'nullable|numeric|min:1',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        try {
            $updated = $this->paymentService->confirmPayment($payment, $validated, $user);

            if ($updated->isPaid()) {
                $msg = "Pembayaran {$payment->paymentType->name} mahasiswa {$payment->mahasiswa->nim} berhasil dikonfirmasi lunas.";
            } else {
                $sisaFormatted = number_format($updated->remaining_amount, 0, ',', '.');
                $msg = "Setoran cicilan {$payment->paymentType->name} mahasiswa {$payment->mahasiswa->nim} berhasil diproses. Sisa tagihan: Rp {$sisaFormatted}.";
            }

            return redirect()->back()->with('success', $msg);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function receipt(StudentPayment $payment)
    {
        $user = Auth::user();
        $this->paymentService->authorizePaymentAccess($payment, $user);

        if ((float) $payment->paid_amount <= 0 && $payment->status === 'unpaid') {
            return redirect()->back()->with('error', 'Kwitansi hanya dapat dicetak untuk pembayaran yang telah memiliki transaksi setoran.');
        }

        $payment->load([
            'mahasiswa.user',
            'mahasiswa.prodi.fakultas',
            'paymentType',
            'tahunAkademik',
            'confirmedBy',
            'histories.performer',
        ]);

        $mahasiswa = $payment->mahasiswa;
        $receiptData = $this->paymentService->getReceiptData($mahasiswa, $payment, request('ref'));
        $receiptData['user'] = $user;

        $pdf = Pdf::loadView('admin.payments.receipt', $receiptData)->setPaper('a4', 'portrait');

        $filename = 'Kwitansi_'.str_replace('/', '_', $receiptData['nomorBukti'] ?? $payment->invoice_number).'.pdf';

        if (request()->has('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    public function transactionReceipt(string $reference)
    {
        $user = Auth::user();

        $history = PaymentHistory::where('reference_number', $reference)
            ->with(['payment.mahasiswa.user', 'payment.mahasiswa.prodi.fakultas'])
            ->first();

        if (! $history) {
            $payment = StudentPayment::where('invoice_number', $reference)
                ->orWhere('midtrans_order_id', $reference)
                ->with(['mahasiswa.user', 'mahasiswa.prodi.fakultas'])
                ->first();

            if (! $payment) {
                abort(404, 'Transaksi pembayaran tidak ditemukan.');
            }

            return $this->receipt($payment);
        }

        $payment = $history->payment;
        $this->paymentService->authorizePaymentAccess($payment, $user);
        $mahasiswa = $payment->mahasiswa;

        $receiptData = $this->paymentService->getReceiptData($mahasiswa, null, $reference);
        $receiptData['user'] = $user;

        $pdf = Pdf::loadView('admin.payments.receipt', $receiptData)->setPaper('a4', 'portrait');
        $filename = 'Kwitansi_'.str_replace('/', '_', $reference).'.pdf';

        if (request()->has('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    public function cancel(Request $request, StudentPayment $payment)
    {
        $user = Auth::user();
        $this->paymentService->authorizePaymentAccess($payment, $user);

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
            'action_type' => 'nullable|in:cancel,delete',
        ]);

        $reason = ! empty($validated['reason']) ? $validated['reason'] : null;
        $isDelete = ($validated['action_type'] ?? 'cancel') === 'delete';

        try {
            $this->paymentService->cancelPayment($payment, $reason, $user, $isDelete);

            $msg = $isDelete
                ? 'Transaksi pembayaran berhasil dihapus dan tagihan telah direset menjadi belum bayar.'
                : 'Konfirmasi pembayaran berhasil dibatalkan dan status dikembalikan ke belum bayar.';

            return redirect()->back()->with('success', $msg);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function history(StudentPayment $payment)
    {
        $user = Auth::user();
        $this->paymentService->authorizePaymentAccess($payment, $user);

        $payment->load([
            'mahasiswa.user',
            'mahasiswa.prodi.fakultas',
            'paymentType',
            'histories.performer',
        ]);

        return view('admin.payments.history', compact('payment', 'user'));
    }

    public function bulkGenerate(Request $request)
    {
        $user = Auth::user();
        $fakultasId = $user->isSuperAdmin() ? $request->get('fakultas_id') : $user->fakultas_id;

        $filters = [
            'fakultas_id' => $fakultasId,
            'prodi_id' => $request->get('prodi_id'),
            'angkatan' => $request->get('angkatan'),
        ];

        try {
            $totalCreated = $this->paymentService->bulkGeneratePayments($filters);

            return redirect()->back()->with('success', "Berhasil membuat {$totalCreated} tagihan pembayaran baru.");
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gagal membuat tagihan: '.$e->getMessage());
        }
    }

    public function export(Request $request)
    {
        $user = Auth::user();
        $fakultasId = $user->isSuperAdmin() ? $request->get('fakultas_id') : $user->fakultas_id;

        $query = StudentPayment::with([
            'mahasiswa.user',
            'mahasiswa.prodi.fakultas',
            'paymentType',
            'confirmedBy',
        ]);

        if ($fakultasId) {
            $query->forFakultas($fakultasId);
        }

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        if ($prodiId = $request->get('prodi_id')) {
            $query->whereHas('mahasiswa', fn ($q) => $q->where('prodi_id', $prodiId));
        }

        if ($angkatan = $request->get('angkatan')) {
            $query->whereHas('mahasiswa', fn ($q) => $q->where('angkatan', $angkatan));
        }

        if ($semester = $request->get('semester')) {
            $query->whereHas('paymentType', fn ($q) => $q->where('semester', $semester));
        }

        if ($paymentTypeId = $request->get('payment_type_id')) {
            $query->where('payment_type_id', $paymentTypeId);
        }

        $payments = $query->orderBy('created_at', 'desc')->get();

        // Check if format is CSV
        if ($request->get('format') === 'csv') {
            $filename = 'laporan-pembayaran-'.date('YmdHis').'.csv';
            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ];

            $callback = function () use ($payments) {
                $file = fopen('php://output', 'w');
                fputcsv($file, ['No', 'Invoice', 'NIM', 'Nama Mahasiswa', 'Prodi', 'Fakultas', 'Jenis Pembayaran', 'Semester', 'Tagihan', 'Dibayar', 'Status', 'Tgl Bayar', 'Metode', 'Konfirmasi Oleh']);

                foreach ($payments as $index => $p) {
                    fputcsv($file, [
                        $index + 1,
                        $p->invoice_number,
                        $p->mahasiswa->nim ?? '-',
                        $p->mahasiswa->user->name ?? '-',
                        $p->mahasiswa->prodi->nama ?? '-',
                        $p->mahasiswa->prodi->fakultas->nama ?? '-',
                        $p->paymentType->name ?? '-',
                        $p->paymentType->semester ?? '-',
                        $p->amount,
                        $p->paid_amount,
                        strtoupper($p->status),
                        $p->payment_date ? $p->payment_date->format('d/m/Y') : '-',
                        $p->payment_method ?? '-',
                        $p->confirmedBy->name ?? '-',
                    ]);
                }

                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        }

        // PDF: only show records that have been paid (paid_amount > 0), sorted by payment_date desc
        $payments = (clone $query)
            ->where('paid_amount', '>', 0)
            ->orderBy('payment_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();

        // Logo Base64 for DomPDF rendering
        $logoPath = public_path('kwitansi_logo.png');
        if (! file_exists($logoPath)) {
            $logoPath = public_path('logo.PNG');
        }
        $logoBase64 = file_exists($logoPath)
            ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath))
            : null;

        $pdf = Pdf::loadView('admin.payments.export', compact('payments', 'user', 'logoBase64'))
            ->setPaper('a4', 'portrait');

        $filename = 'Riwayat-Pembayaran-'.date('Ymd').'.pdf';

        return $pdf->stream($filename);
    }

    /**
     * Generate printable semester invoice PDF with monthly installment breakdown.
     * Semester payment is divided into 6 monthly installments.
     */
    public function semesterInvoice(Mahasiswa $mahasiswa, ?int $semester = null)
    {
        $user = Auth::user();
        $this->paymentService->authorizeStudentAccess($mahasiswa, $user);

        if (! $semester || $semester <= 0) {
            $semester = $this->paymentAccessService->determineStudentSemester($mahasiswa);
        }

        $mahasiswa->load(['user', 'prodi.fakultas']);

        // Auto-initialize if empty
        if ($mahasiswa->payments()->count() === 0) {
            $this->initializationService->initializeStudentPayments($mahasiswa);
        }

        // Find the semester payment
        $payment = StudentPayment::with(['paymentType', 'tahunAkademik'])
            ->where('mahasiswa_id', $mahasiswa->id)
            ->whereHas('paymentType', function ($q) use ($semester) {
                $q->where('category', 'semester')
                    ->where('semester', $semester);
            })
            ->first();

        if (! $payment) {
            $paymentType = PaymentType::where('category', 'semester')
                ->where('semester', $semester)
                ->first();

            if ($paymentType) {
                $tahunAkademik = TahunAkademik::where('is_active', true)->first();
                $year = date('Y');
                $nim = preg_replace('/[^A-Za-z0-9]/', '', $mahasiswa->nim);
                $invoiceNumber = "INV/{$year}/{$nim}/".strtoupper($paymentType->code);

                $payment = StudentPayment::create([
                    'mahasiswa_id' => $mahasiswa->id,
                    'payment_type_id' => $paymentType->id,
                    'tahun_akademik_id' => $tahunAkademik?->id,
                    'invoice_number' => $invoiceNumber,
                    'amount' => $paymentType->default_amount,
                    'paid_amount' => 0,
                    'status' => 'unpaid',
                    'notes' => "Kewajiban {$paymentType->name}",
                ]);
                $payment->load(['paymentType', 'tahunAkademik']);
            } else {
                return redirect()->back()->with('error', "Tagihan pembayaran Semester {$semester} tidak ditemukan untuk mahasiswa ini.");
            }
        }

        $totalTagihan = (float) $payment->amount;
        $totalDibayar = (float) $payment->paid_amount;
        $sisaKekurangan = max(0, $totalTagihan - $totalDibayar);

        // Determine semester months (6 months per semester)
        // Ganjil: September - Februari, Genap: Maret - Agustus
        $isGanjil = ($semester % 2 !== 0);
        $jumlahBulan = 6;
        $tagihanPerBulan = ceil($totalTagihan / $jumlahBulan);

        // Determine the starting year based on TahunAkademik or current year
        $tahunAkademikModel = $payment->tahunAkademik ?? TahunAkademik::where('is_active', true)->first();
        $tahunStr = $tahunAkademikModel?->tahun ?? date('Y').'/'.((int) date('Y') + 1);
        $parts = explode('/', $tahunStr);
        $startYear = (int) $parts[0];

        $bulanGanjil = [
            ['num' => 9, 'year' => $startYear],     // September
            ['num' => 10, 'year' => $startYear],    // Oktober
            ['num' => 11, 'year' => $startYear],    // November
            ['num' => 12, 'year' => $startYear],    // Desember
            ['num' => 1, 'year' => $startYear + 1], // Januari
            ['num' => 2, 'year' => $startYear + 1], // Februari
        ];

        $bulanGenap = [
            ['num' => 3, 'year' => $startYear + 1], // Maret
            ['num' => 4, 'year' => $startYear + 1], // April
            ['num' => 5, 'year' => $startYear + 1], // Mei
            ['num' => 6, 'year' => $startYear + 1], // Juni
            ['num' => 7, 'year' => $startYear + 1], // Juli
            ['num' => 8, 'year' => $startYear + 1], // Agustus
        ];

        $bulanList = $isGanjil ? $bulanGanjil : $bulanGenap;

        $namaBulan = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        // Build monthly breakdown
        $runningPaid = $totalDibayar;
        $monthlyBreakdown = [];

        foreach ($bulanList as $index => $bulan) {
            $monthLabel = $namaBulan[$bulan['num']].' '.$bulan['year'];

            // Last month gets the remainder to ensure total matches exactly
            $monthlyTagihan = ($index === $jumlahBulan - 1)
                ? $totalTagihan - ($tagihanPerBulan * ($jumlahBulan - 1))
                : $tagihanPerBulan;

            // Calculate how much of this month has been paid
            if ($runningPaid >= $monthlyTagihan) {
                $monthlyDibayar = $monthlyTagihan;
                $runningPaid -= $monthlyTagihan;
                $lunas = true;
            } elseif ($runningPaid > 0) {
                $monthlyDibayar = $runningPaid;
                $runningPaid = 0;
                $lunas = false;
            } else {
                $monthlyDibayar = 0;
                $lunas = false;
            }

            $monthlyBreakdown[] = [
                'label' => $monthLabel,
                'tagihan' => $monthlyTagihan,
                'dibayar' => $monthlyDibayar,
                'kekurangan' => max(0, $monthlyTagihan - $monthlyDibayar),
                'lunas' => $lunas,
            ];
        }

        $statusPembayaran = $payment->isPaid() ? 'LUNAS' : ($totalDibayar > 0 ? 'CICILAN' : 'BELUM BAYAR');

        // Logo Base64
        $logoPath = public_path('kwitansi_logo.png');
        if (! file_exists($logoPath)) {
            $logoPath = public_path('logo.PNG');
        }
        $logoBase64 = file_exists($logoPath)
            ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath))
            : null;

        $tahunAkademik = $tahunAkademikModel
            ? $tahunAkademikModel->tahun.' '.$tahunAkademikModel->semester
            : '-';

        $tanggalCetak = now()->translatedFormat('d F Y');

        $terbilang = $totalDibayar > 0 ? $this->terbilang((int) $totalDibayar) : '-';
        $semesterNumber = $semester;
        $adminName = $user->name;

        $pdf = Pdf::loadView('admin.payments.invoice-semester', compact(
            'mahasiswa',
            'payment',
            'semesterNumber',
            'totalTagihan',
            'totalDibayar',
            'sisaKekurangan',
            'statusPembayaran',
            'monthlyBreakdown',
            'jumlahBulan',
            'tagihanPerBulan',
            'terbilang',
            'logoBase64',
            'tahunAkademik',
            'tanggalCetak',
            'adminName'
        ))->setPaper('a4', 'portrait');

        $filename = 'Tagihan_Semester_'.$semester.'_'.$mahasiswa->nim.'.pdf';

        if (request()->has('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    /**
     * Konversi angka nominal ke terbilang bahasa Indonesia.
     */
    private function terbilang(int $angka): string
    {
        $angka = abs($angka);
        $baca = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];
        $hasil = '';

        if ($angka < 12) {
            $hasil = ' '.$baca[$angka];
        } elseif ($angka < 20) {
            $hasil = $this->terbilang($angka - 10).' Belas';
        } elseif ($angka < 100) {
            $hasil = $this->terbilang((int) ($angka / 10)).' Puluh '.$this->terbilang($angka % 10);
        } elseif ($angka < 200) {
            $hasil = ' Seratus '.$this->terbilang($angka - 100);
        } elseif ($angka < 1000) {
            $hasil = $this->terbilang((int) ($angka / 100)).' Ratus '.$this->terbilang($angka % 100);
        } elseif ($angka < 2000) {
            $hasil = ' Seribu '.$this->terbilang($angka - 1000);
        } elseif ($angka < 1000000) {
            $hasil = $this->terbilang((int) ($angka / 1000)).' Ribu '.$this->terbilang($angka % 1000);
        } elseif ($angka < 1000000000) {
            $hasil = $this->terbilang((int) ($angka / 1000000)).' Juta '.$this->terbilang($angka % 1000000);
        } elseif ($angka < 1000000000000) {
            $hasil = $this->terbilang((int) ($angka / 1000000000)).' Miliar '.$this->terbilang((int) fmod($angka, 1000000000));
        } else {
            $hasil = 'Angka terlalu besar';
        }

        return trim($hasil);
    }
}
