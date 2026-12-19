<?php

use App\Models\Fakultas;
use App\Models\Mahasiswa;
use App\Models\Notification;
use App\Models\PaymentHistory;
use App\Models\Prodi;
use App\Models\TahunAkademik;
use App\Models\User;
use App\Services\PaymentInitializationService;
use Database\Seeders\PaymentTypeSeeder;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(PaymentTypeSeeder::class);

    $this->tahunAktif = TahunAkademik::factory()->create([
        'tahun' => '2024/2025',
        'semester' => 'Ganjil',
        'is_active' => true,
    ]);

    // Fakultas A
    $this->fakultasA = Fakultas::create(['nama' => 'Fakultas Tarbiyah', 'kode' => 'FT']);
    $this->prodiA = Prodi::create(['nama' => 'Pendidikan Agama Islam', 'kode' => 'PAI', 'fakultas_id' => $this->fakultasA->id]);

    // Fakultas B
    $this->fakultasB = Fakultas::create(['nama' => 'Fakultas Syariah', 'kode' => 'FS']);
    $this->prodiB = Prodi::create(['nama' => 'Hukum Keluarga Islam', 'kode' => 'HKI', 'fakultas_id' => $this->fakultasB->id]);

    // Admin Fakultas A
    $this->adminFakultasA = User::factory()->create([
        'role' => 'admin_fakultas',
        'fakultas_id' => $this->fakultasA->id,
    ]);
    $this->adminFakultasA->assignRole('admin_fakultas');

    // Admin Fakultas B
    $this->adminFakultasB = User::factory()->create([
        'role' => 'admin_fakultas',
        'fakultas_id' => $this->fakultasB->id,
    ]);
    $this->adminFakultasB->assignRole('admin_fakultas');

    // Superadmin
    $this->superadmin = User::factory()->create([
        'role' => 'superadmin',
    ]);
    $this->superadmin->assignRole('superadmin');

    // Mahasiswa A (under Fakultas A)
    $this->userMhsA = User::factory()->create(['role' => 'mahasiswa']);
    $this->mahasiswaA = Mahasiswa::create([
        'user_id' => $this->userMhsA->id,
        'nim' => '202401001',
        'prodi_id' => $this->prodiA->id,
        'angkatan' => 2024,
        'status' => 'aktif',
    ]);

    // Mahasiswa B (under Fakultas B)
    $this->userMhsB = User::factory()->create(['role' => 'mahasiswa']);
    $this->mahasiswaB = Mahasiswa::create([
        'user_id' => $this->userMhsB->id,
        'nim' => '202402001',
        'prodi_id' => $this->prodiB->id,
        'angkatan' => 2024,
        'status' => 'aktif',
    ]);
});

test('initialization service generates registration and 8 semesters obligations without duplicates', function () {
    $service = app(PaymentInitializationService::class);

    $createdCount = $service->initializeStudentPayments($this->mahasiswaA);
    expect($createdCount)->toBe(9); // 1 registration + 8 semesters
    expect($this->mahasiswaA->payments()->count())->toBe(9);

    // Running again does not duplicate
    $createdAgain = $service->initializeStudentPayments($this->mahasiswaA);
    expect($createdAgain)->toBe(0);
    expect($this->mahasiswaA->payments()->count())->toBe(9);
});

test('mahasiswa can view their payments timeline and sees midtrans transfer buttons', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $response = $this->actingAs($this->userMhsA)->get(route('mahasiswa.payments.index'));
    $response->assertSuccessful();
    $response->assertSee('Daftar Tagihan', false);
    $response->assertSee('Pendaftaran Mahasiswa Baru');
    $response->assertSee('Pembayaran Kuliah Semester 1');
    $response->assertSee('Bayar Transfer melalui Midtrans');
    $response->assertSee('Bayar Sekarang');

    $payment = $this->mahasiswaA->payments()->first();
    $showResponse = $this->actingAs($this->userMhsA)->get(route('mahasiswa.payments.show', $payment->id));
    $showResponse->assertSuccessful();
    $showResponse->assertSee('Bayar Transfer melalui Midtrans');
});

test('mahasiswa can generate and stream receipt directly as pdf', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $payment = $this->mahasiswaA->payments()->first();
    $payment->update([
        'status' => 'paid',
        'paid_amount' => $payment->amount,
        'payment_date' => now(),
    ]);

    $response = $this->actingAs($this->userMhsA)->get(route('mahasiswa.payments.receipt', $payment->id));
    $response->assertSuccessful();
    $response->assertHeader('content-type', 'application/pdf');
});

test('admin fakultas can only view payments of their own faculty', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);
    $service->initializeStudentPayments($this->mahasiswaB);

    $paymentA = $this->mahasiswaA->payments()->first();
    $paymentB = $this->mahasiswaB->payments()->first();

    // Admin A accessing payment of Mahasiswa A -> OK
    $responseA = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.show', $paymentA->id));
    $responseA->assertSuccessful();

    // Admin A accessing payment of Mahasiswa B -> 403 Forbidden
    $responseB = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.show', $paymentB->id));
    $responseB->assertStatus(403);
});

test('superadmin can view payments of all faculties', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);
    $service->initializeStudentPayments($this->mahasiswaB);

    $paymentA = $this->mahasiswaA->payments()->first();
    $paymentB = $this->mahasiswaB->payments()->first();

    $responseA = $this->actingAs($this->superadmin)->get(route('admin.payments.show', $paymentA->id));
    $responseA->assertSuccessful();

    $responseB = $this->actingAs($this->superadmin)->get(route('admin.payments.show', $paymentB->id));
    $responseB->assertSuccessful();
});

test('admin can confirm payment, creating history, activity log, and notification', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $payment = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('code', 'semester_1'))->first();

    $response = $this->actingAs($this->adminFakultasA)->post(route('admin.payments.confirm', $payment->id), [
        'payment_date' => '2024-09-01',
        'payment_method' => 'Transfer',
        'paid_amount' => 1200000,
        'notes' => 'Lunas via transfer BSI No. Ref 987654321',
    ]);

    $response->assertSessionHas('success');

    $payment->refresh();
    expect($payment->status)->toBe('paid');
    expect((float) $payment->paid_amount)->toBe(1200000.0);
    expect($payment->payment_method)->toBe('Transfer');
    expect($payment->confirmed_by)->toBe($this->adminFakultasA->id);

    // Assert PaymentHistory exists
    $history = PaymentHistory::where('student_payment_id', $payment->id)
        ->where('action', 'confirmed')
        ->first();
    expect($history)->not->toBeNull();
    expect($history->new_status)->toBe('paid');

    // Assert Notification sent to Mahasiswa
    $notification = Notification::where('user_id', $this->userMhsA->id)
        ->where('type', Notification::TYPE_PAYMENT_CONFIRMED)
        ->first();
    expect($notification)->not->toBeNull();
    expect($notification->title)->toBe('Pembayaran Berhasil Dikonfirmasi');
});

test('admin can cancel confirmed payment', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $payment = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('code', 'semester_1'))->first();

    // Confirm first
    $this->actingAs($this->adminFakultasA)->post(route('admin.payments.confirm', $payment->id), [
        'payment_date' => '2024-09-01',
        'payment_method' => 'Tunai',
        'paid_amount' => 1500000,
        'notes' => 'Lunas',
    ]);

    expect($payment->fresh()->isPaid())->toBeTrue();

    // Now Cancel
    $cancelResponse = $this->actingAs($this->adminFakultasA)->post(route('admin.payments.cancel', $payment->id), [
        'reason' => 'Salah input nominal',
    ]);

    $cancelResponse->assertSessionHas('success');

    $payment->refresh();
    expect($payment->status)->toBe('unpaid');
    expect((float) $payment->paid_amount)->toBe(0.0);
    expect($payment->confirmed_at)->toBeNull();

    // Check cancellation history
    $cancelHistory = PaymentHistory::where('student_payment_id', $payment->id)
        ->where('action', 'cancelled')
        ->first();
    expect($cancelHistory)->not->toBeNull();
});

test('admin can delete transaction cleanly resetting payment and removing history', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $payment = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('code', 'semester_1'))->first();

    // Confirm first
    $this->actingAs($this->adminFakultasA)->post(route('admin.payments.confirm', $payment->id), [
        'payment_date' => '2024-09-01',
        'payment_method' => 'Tunai',
        'paid_amount' => 1500000,
        'notes' => 'Lunas',
    ]);

    expect($payment->fresh()->isPaid())->toBeTrue();
    expect($payment->histories()->count())->toBeGreaterThan(0);

    // Now Delete Transaction
    $deleteResponse = $this->actingAs($this->adminFakultasA)->post(route('admin.payments.cancel', $payment->id), [
        'action_type' => 'delete',
        'reason' => 'Salah input transaksi',
    ]);

    $deleteResponse->assertSessionHas('success');

    $payment->refresh();
    expect($payment->status)->toBe('unpaid');
    expect((float) $payment->paid_amount)->toBe(0.0);
    expect($payment->confirmed_at)->toBeNull();
    expect($payment->payment_method)->toBeNull();
    expect($payment->payment_date)->toBeNull();

    // Previous histories deleted
    expect($payment->histories()->count())->toBe(0);
});

test('admin payments index displays student list and student detail displays all bills with sequential status', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    // Dashboard shows KPIs and charts
    $dashboardResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.dashboard'));
    $dashboardResponse->assertSuccessful();
    $dashboardResponse->assertSee('Dashboard Pembayaran Mahasiswa');
    $dashboardResponse->assertSee('Penyelesaian Pembayaran Semester Ini');
    $dashboardResponse->assertSee('Tren Pembayaran Mingguan');

    // Payments index shows Mahasiswa list and Detail Tagihan link
    $indexResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.index'));
    $indexResponse->assertSuccessful();
    $indexResponse->assertSee($this->mahasiswaA->nim);
    $indexResponse->assertSee($this->userMhsA->name);
    $indexResponse->assertSee('Detail Tagihan');

    // Clicking student opens student detail page showing all bills in sequential order
    $studentDetailResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.student', $this->mahasiswaA->id));
    $studentDetailResponse->assertSuccessful();
    $studentDetailResponse->assertSee('Daftar Tagihan Mahasiswa');
    $studentDetailResponse->assertSee('KASIR PEMBAYARAN TUNAI');
    $studentDetailResponse->assertSee('Terkunci');
});

test('admin cannot confirm semester 1 when registration is unpaid without dispensation notes', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $paymentSem1 = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('code', 'semester_1'))->first();

    $response = $this->actingAs($this->adminFakultasA)->post(route('admin.payments.confirm', $paymentSem1->id), [
        'payment_date' => '2024-09-01',
        'payment_method' => 'Transfer',
        'paid_amount' => 1500000,
        'notes' => '', // No notes provided
    ]);

    $response->assertSessionHas('error');
    expect(session('error'))->toContain('Pembayaran mahasiswa harus berurutan');
    expect($paymentSem1->fresh()->isPaid())->toBeFalse();
});

test('admin can confirm semester 1 out of order when dispensation notes is written', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $paymentSem1 = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('code', 'semester_1'))->first();

    $response = $this->actingAs($this->adminFakultasA)->post(route('admin.payments.confirm', $paymentSem1->id), [
        'payment_date' => '2024-09-01',
        'payment_method' => 'Transfer',
        'paid_amount' => 1500000,
        'notes' => 'Dispensasi Dekan No. 05/FT/2024 untuk mendahulukan Semester 1',
    ]);

    $response->assertSessionHas('success');
    expect($paymentSem1->fresh()->isPaid())->toBeTrue();
    expect($paymentSem1->fresh()->notes)->toContain('Dispensasi Dekan');
});

test('admin can execute partial payments and multiple installments reducing remaining balance', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    // Registration payment is the first in order (amount = 1.925.000)
    $paymentReg = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('code', 'registration'))->first();
    expect((float) $paymentReg->amount)->toBe(1925000.0);
    expect((float) $paymentReg->paid_amount)->toBe(0.0);
    expect($paymentReg->remaining_amount)->toBe(1925000.0);

    // Installment 1: Pay 925.000
    $res1 = $this->actingAs($this->adminFakultasA)->post(route('admin.payments.confirm', $paymentReg->id), [
        'payment_date' => '2024-09-01',
        'payment_method' => 'Tunai',
        'pay_amount' => 925000,
        'notes' => 'Cicilan pendaftaran ke-1',
    ]);
    $res1->assertSessionHas('success');

    $paymentReg->refresh();
    expect($paymentReg->status)->toBe('partial');
    expect($paymentReg->isPartial())->toBeTrue();
    expect($paymentReg->isPaid())->toBeFalse();
    expect((float) $paymentReg->paid_amount)->toBe(925000.0);
    expect($paymentReg->remaining_amount)->toBe(1000000.0);

    // Installment 2: Pay remaining 1.000.000
    $res2 = $this->actingAs($this->adminFakultasA)->post(route('admin.payments.confirm', $paymentReg->id), [
        'payment_date' => '2024-09-02',
        'payment_method' => 'Transfer',
        'pay_amount' => 1000000,
        'notes' => 'Pelunasan sisa pendaftaran',
    ]);
    $res2->assertSessionHas('success');

    $paymentReg->refresh();
    expect($paymentReg->status)->toBe('paid');
    expect($paymentReg->isPaid())->toBeTrue();
    expect($paymentReg->isPartial())->toBeFalse();
    expect((float) $paymentReg->paid_amount)->toBe(1925000.0);
    expect($paymentReg->remaining_amount)->toBe(0.0);

    // Assert 2 payment transaction histories plus 1 initial creation history
    expect($paymentReg->histories()->whereIn('action', ['partial_payment', 'confirmed'])->count())->toBe(2);
    expect($paymentReg->histories()->count())->toBe(3);
});

test('admin can access printable receipt for partial and fully paid payments', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $paymentReg = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('code', 'registration'))->first();

    // Partial pay
    $this->actingAs($this->adminFakultasA)->post(route('admin.payments.confirm', $paymentReg->id), [
        'payment_date' => '2024-09-01',
        'payment_method' => 'Tunai',
        'pay_amount' => 150000,
    ]);

    $receiptResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.receipt', $paymentReg->id));
    $receiptResponse->assertSuccessful();
    $receiptResponse->assertHeader('content-type', 'application/pdf');
});

test('payment search finds students beyond the first page and retains the query across tabs', function (): void {
    foreach (range('a', 'o') as $letter) {
        $student = User::factory()->create(['role' => 'mahasiswa', 'name' => "Student {$letter}", 'email' => "{$letter}@example.test"]);
        Mahasiswa::factory()->create([
            'user_id' => $student->id,
            'nim' => '11111111'.$letter,
            'prodi_id' => $this->prodiA->id,
        ]);
    }
    $this->userMhsA->update(['name' => 'Aulia Nur', 'email' => 'aulia@example.test']);

    $this->actingAs($this->adminFakultasA)->get(route('admin.payments.index'))
        ->assertSuccessful()
        ->assertDontSee($this->mahasiswaA->nim);

    foreach (['aulia@example.test', 'Aulia   Nur', '0'] as $search) {
        $this->get(route('admin.payments.index', ['search' => $search]))
            ->assertSuccessful()
            ->assertSee(route('admin.payments.index', ['search' => $search, 'status' => 'paid']))
            ->assertViewHas('mahasiswaList', fn ($students): bool => $students->pluck('id')->all() === [$this->mahasiswaA->id]);
    }
});

test('admin can search mahasiswa by nim and name on payments index', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    // Search by NIM
    $nimSearchResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.index', ['search' => $this->mahasiswaA->nim]));
    $nimSearchResponse->assertSuccessful();
    $nimSearchResponse->assertSee($this->mahasiswaA->nim);
    $nimSearchResponse->assertSee($this->userMhsA->name);

    // Search by Name
    $nameSearchResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.index', ['search' => substr($this->userMhsA->name, 0, 5)]));
    $nameSearchResponse->assertSuccessful();
    $nameSearchResponse->assertSee($this->mahasiswaA->nim);

    // Search non-existent
    $emptySearchResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.index', ['search' => 'NONEXISTENT999']));
    $emptySearchResponse->assertSuccessful();
    $emptySearchResponse->assertDontSee($this->mahasiswaA->nim);
    $emptySearchResponse->assertSee('Tidak ada data mahasiswa yang sesuai kriteria pencarian');
});

test('dashboard accurately counts partial payments and shows weekly trend with cash, transfer, and va midtrans', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA);

    $regPayment = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('category', 'registration'))->first();
    $sem1Payment = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('category', 'semester')->where('semester', 1))->first();
    $sem2Payment = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('category', 'semester')->where('semester', 2))->first();

    // 1. Bayar Tunai Cash Registrasi (Full)
    $regPayment->update([
        'status' => 'paid',
        'paid_amount' => $regPayment->amount,
        'payment_method' => 'Tunai',
        'payment_date' => now()->toDateString(),
        'confirmed_at' => now(),
        'confirmed_by' => $this->adminFakultasA->id,
    ]);
    PaymentHistory::create([
        'student_payment_id' => $regPayment->id,
        'action' => 'confirmed',
        'old_status' => 'unpaid',
        'new_status' => 'paid',
        'amount' => $regPayment->amount,
        'performed_by' => $this->adminFakultasA->id,
    ]);

    // 2. Bayar Semester 1 (Cicilan / Partial Transfer Bank)
    $sem1Payment->update([
        'status' => 'partial',
        'paid_amount' => 500000,
        'payment_method' => 'Transfer',
        'payment_date' => now()->toDateString(),
        'confirmed_at' => now(),
        'confirmed_by' => $this->adminFakultasA->id,
    ]);
    PaymentHistory::create([
        'student_payment_id' => $sem1Payment->id,
        'action' => 'partial_payment',
        'old_status' => 'unpaid',
        'new_status' => 'partial',
        'amount' => 500000,
        'performed_by' => $this->adminFakultasA->id,
    ]);

    // 3. Bayar Semester 2 (Midtrans VA Settlement)
    $sem2Payment->update([
        'status' => 'paid',
        'paid_amount' => $sem2Payment->amount,
        'payment_method' => 'Virtual Account BCA (Midtrans)',
        'midtrans_order_id' => 'ORDER-TEST-VA-123',
        'midtrans_payment_type' => 'bca_va',
        'payment_date' => now()->toDateString(),
        'confirmed_at' => now(),
    ]);
    PaymentHistory::create([
        'student_payment_id' => $sem2Payment->id,
        'action' => 'midtrans_settlement',
        'old_status' => 'unpaid',
        'new_status' => 'paid',
        'amount' => $sem2Payment->amount,
        'reference_number' => 'ORDER-TEST-VA-123',
        'notes' => 'Notifikasi Midtrans: SETTLEMENT | Metode: bca_va',
    ]);

    // Akses Dashboard
    $dashboardResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.dashboard'));
    $dashboardResponse->assertSuccessful();

    // Pastikan label channel di weekly chart terlihat
    $dashboardResponse->assertSee('Cash (Tunai)');
    $dashboardResponse->assertSee('Transfer Bank');
    $dashboardResponse->assertSee('VA / Midtrans');
    $dashboardResponse->assertSee('Total Sudah Lunas / Terbayar');

    // Nominal lunas harus mencakup pembayaran registrasi, cicilan semester 1, dan pelunasan semester 2
    $expectedTotalNominal = (float) $regPayment->amount + 500000 + (float) $sem2Payment->amount;
    $dashboardResponse->assertSee('Rp '.number_format($expectedTotalNominal, 0, ',', '.'));

    // Ekspor PDF dengan query parameter
    $exportResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.export', [
        'prodi_id' => $this->prodiA->id,
        'angkatan' => 2024,
    ]));
    $exportResponse->assertSuccessful();
    $exportResponse->assertHeader('content-type', 'application/pdf');

    // Ekspor CSV dengan query parameter
    $exportCsvResponse = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.export', [
        'prodi_id' => $this->prodiA->id,
        'format' => 'csv',
    ]));
    $exportCsvResponse->assertSuccessful();
    $exportCsvResponse->assertHeader('content-type', 'text/csv; charset=UTF-8');
});

test('admin payments index displays and filters data for active semester', function () {
    $service = app(PaymentInitializationService::class);
    $service->initializeStudentPayments($this->mahasiswaA, $this->tahunAktif);
    $service->initializeStudentPayments($this->mahasiswaB, $this->tahunAktif);

    // Mahasiswa A pays active semester obligations (Registration + Semester 1)
    // Note: Future semesters (2-8) remain unpaid
    $mhsAReg = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('category', 'registration'))->first();
    $mhsASem1 = $this->mahasiswaA->payments()->whereHas('paymentType', fn ($q) => $q->where('semester', 1))->first();

    $mhsAReg->update(['status' => 'paid', 'paid_amount' => $mhsAReg->amount]);
    $mhsASem1->update(['status' => 'paid', 'paid_amount' => $mhsASem1->amount]);

    // Admin Fakultas A views payments index
    $response = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.index'));
    $response->assertSuccessful();

    // Check header and active semester indicator
    $response->assertSee('Daftar Pembayaran Mahasiswa');
    $response->assertSee('Semester Berjalan');
    $response->assertSee('Tagihan Semester Ini');
    $response->assertSee('Dibayar Semester Ini');
    $response->assertSee('Tunggakan Semester Ini');
    $response->assertSee('Lunas Semester Ini');

    // Mahasiswa A should be counted as paid for semester ini
    // Tab "Lunas Semester Ini"
    $responsePaid = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.index', ['status' => 'paid']));
    $responsePaid->assertSuccessful();
    $responsePaid->assertSee($this->mahasiswaA->nim);

    // Filter "debt" should NOT include Mahasiswa A because their active semester is fully paid
    $responseDebt = $this->actingAs($this->adminFakultasA)->get(route('admin.payments.index', ['status' => 'debt']));
    $responseDebt->assertSuccessful();
    $responseDebt->assertDontSee($this->mahasiswaA->nim);
});
