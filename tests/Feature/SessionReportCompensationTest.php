<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\KeuanganReport;
use App\Filament\Resources\SessionReportResource\Pages\EditSessionReport;
use App\Filament\Resources\SessionReportResource\Pages\ViewSessionReport;
use App\Filament\Widgets\SessionOverviewWidget;
use App\Livewire\SessionReportCompensationPanel;
use App\Models\Cabang;
use App\Models\ExpressEvent;
use App\Models\ExpressEventRecap;
use App\Models\ExpressEventRecapAllocation;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialPaymentMethod;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\PricingSetting;
use App\Models\Role;
use App\Models\SessionReport;
use App\Models\SessionReportCompensation;
use App\Models\SessionReportCompensationAuditLog;
use App\Models\SessionReportCompensationPayment;
use App\Models\SessionTransaction;
use App\Services\ExpressRekapService;
use App\Services\KeuanganService;
use App\Services\RekapPerbulanService;
use App\Services\SessionCompensationFinancialService;
use App\Services\SessionCompensationService;
use App\Services\SessionReportFinancialService;
use App\Services\SessionWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification as MailNotification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class SessionReportCompensationTest extends TestCase
{
    use RefreshDatabase;

    protected Perusahaan $perusahaan;

    protected Cabang $cabangSharingProfit;

    protected Cabang $cabangSelfRun;

    protected Cabang $cabangSewa;

    protected Cabang $cabangJanus;

    protected Cabang $cabangGolio;

    protected Karyawan $admin;

    protected Karyawan $superAdmin;

    protected Karyawan $supervisor;

    protected Karyawan $crew;

    protected Karyawan $otherCrew;

    protected FinancialPaymentMethod $transferMethod;

    protected FinancialPaymentMethod $cashMethod;

    protected function setUp(): void
    {
        parent::setUp();

        PricingSetting::firstOrCreate(
            ['is_active' => true],
            [
                'name' => 'Standard Pricing (Photomate)',
                'base_price' => 30000,
                'additional_session_price' => 15000,
                'effective_from' => now()->startOfYear(),
                'is_active' => true,
            ]
        );

        $this->perusahaan = Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);

        $this->cabangSharingProfit = Cabang::create([
            'cabang_id' => 'C0009',
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nama_cabang' => 'Express Sharing Profit',
        ]);
        $this->cabangSelfRun = Cabang::create([
            'cabang_id' => 'C0008',
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nama_cabang' => 'Express Self Run',
        ]);
        $this->cabangSewa = Cabang::create([
            'cabang_id' => 'C0007',
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nama_cabang' => 'Express Sewa',
        ]);
        $this->cabangJanus = Cabang::create([
            'cabang_id' => 'C0004',
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nama_cabang' => 'Newspaper Janus',
        ]);
        $this->cabangGolio = Cabang::create([
            'cabang_id' => 'C0003',
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nama_cabang' => 'Golio',
        ]);

        $roleAdmin = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $roleSuperAdmin = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R09']);
        $roleSupervisor = Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web'], ['role_id' => 'R08']);
        $roleCrew = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);

        $adminPerms = Permission::whereIn('name', [
            'view_session_compensation',
            'manage_session_compensation',
            'record_session_compensation_payment',
            'correct_session_compensation_payment',
            'view_keuangan_report',
            'export_keuangan_report',
            'print_keuangan_report',
            'view_financial_transactions',
        ])->get();
        $roleAdmin->syncPermissions($adminPerms);
        $roleSuperAdmin->syncPermissions($adminPerms);
        $roleSupervisor->givePermissionTo('view_session_compensation');

        $this->admin = $this->makeKaryawan('ADM01', 'Admin Operasional', $roleAdmin, 'admin@photomate.id', '920000000001');
        $this->superAdmin = $this->makeKaryawan('ADM02', 'Super Admin Utama', $roleSuperAdmin, 'superadmin@photomate.id', '920000000002');
        $this->supervisor = $this->makeKaryawan('SPV01', 'Supervisor Lapangan', $roleSupervisor, 'spv@photomate.id', '920000000003');
        $this->crew = $this->makeKaryawan('CRW01', 'Crew Satu', $roleCrew, 'crew1@photomate.id', '920000000004');
        $this->otherCrew = $this->makeKaryawan('CRW02', 'Crew Dua', $roleCrew, 'crew2@photomate.id', '920000000005');

        FinancialAccount::firstOrCreate(['name' => 'Photomate Express'], ['is_active' => true, 'sort_order' => 1]);
        $parentIncome = FinancialParentCategory::firstOrCreate(['name' => FinancialParentCategory::NAME_INCOME], ['is_active' => true]);
        FinancialCategory::firstOrCreate(
            ['name' => SessionReportFinancialService::CATEGORY_NAME, 'transaction_type' => FinancialCategory::TYPE_INCOME],
            ['parent_category_id' => $parentIncome->id, 'is_active' => true]
        );

        $this->transferMethod = FinancialPaymentMethod::firstOrCreate(['name' => 'Transfer'], ['is_active' => true]);
        $this->cashMethod = FinancialPaymentMethod::firstOrCreate(['name' => 'Cash'], ['is_active' => true]);
    }

    protected function makeKaryawan(string $id, string $name, Role $role, string $email, string $nik): Karyawan
    {
        $user = Karyawan::create([
            'karyawan_id' => $id,
            'role_id' => $role->role_id,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nik' => $nik,
            'nama_lengkap' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1993-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    protected function makeSharingProfitReport(array $overrides = [], int $sessionCount = 15, int $cashAmount = 305000, int $qrisAmount = 400000): SessionReport
    {
        $reportDate = $overrides['report_date'] ?? now()->toDateString();
        $status = $overrides['status'] ?? SessionReport::STATUS_APPROVED;

        $report = SessionReport::create(array_merge([
            'report_number' => 'SR-ESP-' . str_pad((string) (SessionReport::count() + 1), 3, '0', STR_PAD_LEFT),
            'report_date' => $reportDate,
            'event_date' => $reportDate,
            'event_note' => 'Event Sharing Profit Partner',
            'status' => $status,
            'cabang_id' => $this->cabangSharingProfit->cabang_id,
            'total_sessions' => $sessionCount * 2,
            'total_transactions' => $sessionCount,
            'total_cash_amount' => $cashAmount,
            'total_cash_sessions' => $cashAmount > 0 ? max(1, (int) floor($sessionCount / 2)) : 0,
            'total_cash_transactions' => $cashAmount > 0 ? max(1, (int) floor($sessionCount / 2)) : 0,
            'total_qris_amount' => $qrisAmount,
            'total_qris_sessions' => $qrisAmount > 0 ? max(1, $sessionCount - (int) floor($sessionCount / 2)) : 0,
            'total_qris_transactions' => $qrisAmount > 0 ? max(1, $sessionCount - (int) floor($sessionCount / 2)) : 0,
            'grand_total_amount' => $cashAmount + $qrisAmount,
            'bonus_amount' => 0,
            'validation_status' => 'VALID',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now()->subHours(2),
            'approved_by' => $status === SessionReport::STATUS_APPROVED ? $this->supervisor->karyawan_id : null,
            'approved_at' => $status === SessionReport::STATUS_APPROVED ? now()->subHour() : null,
        ], $overrides));

        $report->crews()->attach([$this->crew->karyawan_id]);

        if (! $report->usesManualSessionInput() && $report->transactions()->count() === 0) {
            if ($cashAmount > 0) {
                SessionTransaction::create([
                    'session_report_id' => $report->id,
                    'payment_method' => 'CASH',
                    'session_count' => max(1, (int) floor($sessionCount / 2)),
                    'amount' => $cashAmount,
                ]);
            }
            if ($qrisAmount > 0) {
                SessionTransaction::create([
                    'session_report_id' => $report->id,
                    'payment_method' => 'QRIS',
                    'session_count' => max(1, $sessionCount - (int) floor($sessionCount / 2)),
                    'amount' => $qrisAmount,
                ]);
            }
        }

        return $report->fresh(['cabang', 'crews', 'transactions']);
    }

    protected function findReportTransaction(SessionReport $report): ?FinancialTransaction
    {
        return FinancialTransaction::where('source_type', 'session_report')
            ->where(function ($q) use ($report): void {
                $q->where('source_id', (string) $report->id)
                    ->orWhere('source_id', 'like', $report->id . '-%');
            })
            ->first();
    }

    public function test_hanya_express_sharing_profit_yang_menampilkan_panel_ganti_rugi_tanpa_edit_kesepakatan(): void
    {
        $sharingReport = $this->makeSharingProfitReport();
        $draftSharingReport = $this->makeSharingProfitReport([
            'status' => SessionReport::STATUS_DRAFT,
            'event_note' => 'Draft Sharing Profit',
        ]);

        $otherReports = [
            'self_run' => $this->makeSharingProfitReport(['cabang_id' => $this->cabangSelfRun->cabang_id]),
            'sewa' => $this->makeSharingProfitReport(['cabang_id' => $this->cabangSewa->cabang_id]),
            'janus' => $this->makeSharingProfitReport([
                'cabang_id' => $this->cabangJanus->cabang_id,
                'manual_cash_amount' => 305000,
                'manual_qris_amount' => 400000,
            ]),
            'golio' => $this->makeSharingProfitReport([
                'cabang_id' => $this->cabangGolio->cabang_id,
                'manual_cash_amount' => 305000,
                'manual_qris_amount' => 400000,
            ]),
        ];

        $this->actingAs($this->admin);

        // Panel disederhanakan muncul di View & Edit Express Sharing Profit tanpa fitur Edit Kesepakatan
        Livewire::test(ViewSessionReport::class, ['record' => $sharingReport->getRouteKey()])
            ->assertSee('Pendapatan Event')
            ->assertSee('Pendapatan Booth')
            ->assertSee('Total Ganti Rugi')
            ->assertSee('Total Pendapatan')
            ->assertSee('Pembayaran Ganti Rugi')
            ->assertSee('Tambah Pembayaran')
            ->assertDontSee('Edit Kesepakatan')
            ->assertDontSee('Atur Kesepakatan')
            ->assertDontSee('Ketentuan Kerja Sama')
            ->assertDontSee('Evaluasi Realisasi Event');

        Livewire::test(EditSessionReport::class, ['record' => $draftSharingReport->getRouteKey()])
            ->assertSee('Pendapatan Event')
            ->assertSee('Pembayaran Ganti Rugi')
            ->assertDontSee('Edit Kesepakatan');

        // Cabang selain Express Sharing Profit tidak menampilkan panel & ditolak backend
        $service = app(SessionCompensationService::class);
        foreach ($otherReports as $otherReport) {
            Livewire::test(ViewSessionReport::class, ['record' => $otherReport->getRouteKey()])
                ->assertDontSee('Pembayaran Ganti Rugi');

            Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $otherReport->id])
                ->assertDontSee('Pembayaran Ganti Rugi');

            try {
                $service->recordPayment($otherReport, $this->admin, [
                    'amount' => 200000,
                    'payment_date' => now()->toDateString(),
                    'payment_method_id' => $this->transferMethod->id,
                    'paid_by' => 'Partner X',
                ]);
                $this->fail('Non-Express Sharing Profit harus ditolak saat mencatat ganti rugi.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Express Sharing Profit', $e->getMessage());
            }
        }
    }

    public function test_skenario_1_event_tanpa_ganti_rugi_menggunakan_pendapatan_booth_saja(): void
    {
        $report = $this->makeSharingProfitReport([
            'event_note' => 'Event Kampus Merdeka',
        ], sessionCount: 15, cashAmount: 305000, qrisAmount: 400000);

        $createdCount = app(SessionReportFinancialService::class)->record($report);
        $this->assertSame(1, $createdCount);

        $tx = $this->findReportTransaction($report);

        $this->assertSame(705000, $report->boothRevenue());
        $this->assertSame(0, $report->validCompensationAmount());
        $this->assertSame(705000, $report->totalEventRevenue());
        $this->assertNotNull($tx);
        $this->assertSame(705000, (int) $tx->amount);
        $this->assertStringNotContainsString('Termasuk Ganti Rugi', (string) $tx->description);

        $this->assertSame(1, FinancialTransaction::where('source_type', 'session_report')->count());
        $this->assertSame(0, FinancialTransaction::where('source_type', SessionCompensationFinancialService::SOURCE)->count());
        $this->assertDatabaseMissing('financial_categories', ['name' => SessionCompensationFinancialService::CATEGORY_NAME]);

        $this->actingAs($this->admin);
        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->assertSee('Rp 705.000')
            ->assertSee('Rp 0')
            ->assertSee('Belum ada pembayaran ganti rugi tercatat');
    }

    public function test_skenario_2_event_dengan_satu_pembayaran_ganti_rugi_menambah_pendapatan_event_secara_terpadu(): void
    {
        Storage::fake('public');

        // Event dengan 12 sesi tetap bisa mencatat ganti rugi berapa pun sesuai kesepakatan (tanpa target paten)
        $report = $this->makeSharingProfitReport([
            'event_note' => 'Wedding Fair Surabaya',
        ], sessionCount: 12, cashAmount: 305000, qrisAmount: 400000);

        app(SessionReportFinancialService::class)->record($report);
        $baseTx = $this->findReportTransaction($report);
        $this->assertNotNull($baseTx);
        $this->assertSame(705000, (int) $baseTx->amount);

        // 1. Admin menambah 1 pembayaran ganti rugi Rp 630.000 via UI Livewire lengkap dengan bukti
        $this->actingAs($this->admin);
        $evidence = UploadedFile::fake()->image('bukti-transfer-ganti-rugi.jpg');

        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->call('openPaymentForm')
            ->set('paymentData.payment_date', $report->report_date->format('Y-m-d'))
            ->set('paymentData.amount', 630000)
            ->set('paymentData.payment_method_id', $this->transferMethod->id)
            ->set('paymentData.paid_by', 'PT Pihak Kedua Jaya')
            ->set('paymentData.notes', 'Pelunasan ganti rugi sesuai kesepakatan event')
            ->set('paymentData.evidence_upload', $evidence)
            ->call('savePayment')
            ->assertHasNoErrors()
            ->assertDispatched('session-report-updated');

        $report->refresh();
        $this->assertSame(705000, $report->boothRevenue());
        $this->assertSame(630000, $report->validCompensationAmount());
        $this->assertSame(1335000, $report->totalEventRevenue());

        $payment = SessionReportCompensationPayment::where('session_report_id', $report->id)->firstOrFail();
        $this->assertSame(630000, (int) $payment->amount);
        $this->assertSame('valid', $payment->status);
        $this->assertSame('PT Pihak Kedua Jaya', $payment->paid_by);
        $this->assertSame($this->transferMethod->id, $payment->payment_method_id);
        $this->assertNotNull($payment->evidence_path);
        Storage::disk('public')->assertExists($payment->evidence_path);

        // Hanya ADA SATU transaksi pendapatan event di Transaksi Keuangan (update in-place, BUKAN transaksi terpisah)
        $activeTxs = FinancialTransaction::all();
        $this->assertCount(1, $activeTxs);
        $eventTx = $activeTxs->first();
        $this->assertSame($baseTx->id, $eventTx->id);
        $this->assertSame('session_report', $eventTx->source_type);
        $this->assertSame((string) $report->id, $eventTx->source_id);
        $this->assertSame(1335000, (int) $eventTx->amount);
        $this->assertNull($eventTx->payment_method_id);
        $this->assertSame(SessionReportFinancialService::CATEGORY_NAME, $eventTx->category->name);
        $this->assertSame('Photomate Express', $eventTx->account->name);
        $this->assertStringContainsString('Termasuk Ganti Rugi (Rp 630.000)', (string) $eventTx->description);
        $this->assertSame($eventTx->id, $payment->financial_transaction_id);

        // Tidak ada transaksi atau kategori Pendapatan Ganti Rugi terpisah
        $this->assertSame(0, FinancialTransaction::withTrashed()->where('source_type', SessionCompensationFinancialService::SOURCE)->count());
        $this->assertSame(1, SessionReportCompensationAuditLog::where('session_report_id', $report->id)->where('action', SessionReportCompensationAuditLog::ACTION_PAYMENT_RECORDED)->count());

        // Tampilan ringkasan Livewire memperlihatkan angka terpadu
        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->assertSee('Rp 705.000')
            ->assertSee('Rp 630.000')
            ->assertSee('Rp 1.335.000')
            ->assertSee('PT Pihak Kedua Jaya')
            ->assertSee('Transfer');

        // 2. Super Admin juga bisa menambah pembayaran pada event berbeda
        $reportSa = $this->makeSharingProfitReport([
            'report_date' => now()->subDay()->toDateString(),
            'event_note' => 'Expo 45 Sesi',
        ], sessionCount: 45, cashAmount: 500000, qrisAmount: 500000);
        app(SessionReportFinancialService::class)->record($reportSa);

        $this->actingAs($this->superAdmin);
        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $reportSa->id])
            ->call('openPaymentForm')
            ->set('paymentData.payment_date', now()->toDateString())
            ->set('paymentData.amount', 250000)
            ->set('paymentData.payment_method_id', $this->cashMethod->id)
            ->set('paymentData.paid_by', 'Panitia Expo')
            ->call('savePayment')
            ->assertHasNoErrors();

        $this->assertSame(1250000, $reportSa->fresh()->totalEventRevenue());
    }

    public function test_skenario_3_pembayaran_ganti_rugi_bertahap_terakumulasi_dalam_satu_pendapatan_event(): void
    {
        $report = $this->makeSharingProfitReport([
            'event_note' => 'Festival Musik Bertahap',
        ], sessionCount: 25, cashAmount: 305000, qrisAmount: 400000);

        app(SessionReportFinancialService::class)->record($report);
        $baseTx = $this->findReportTransaction($report);
        $this->assertNotNull($baseTx);

        $service = app(SessionCompensationService::class);

        // Tahap 1: Rp 300.000
        $p1 = $service->recordPayment($report, $this->admin, [
            'amount' => 300000,
            'payment_date' => $report->report_date->format('Y-m-d'),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Event Organizer A',
            'notes' => 'Termin 1',
            'idempotency_key' => 'termin-1-key',
        ]);

        // Retry dengan idempotency_key yang sama ditolak agar tidak terjadi duplikasi
        try {
            $service->recordPayment($report->fresh(), $this->admin, [
                'amount' => 300000,
                'payment_date' => $report->report_date->format('Y-m-d'),
                'payment_method_id' => $this->transferMethod->id,
                'paid_by' => 'Event Organizer A',
                'notes' => 'Termin 1',
                'idempotency_key' => 'termin-1-key',
            ]);
            $this->fail('Pengiriman ulang dengan idempotency_key yang sama harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('ganda', strtolower($e->getMessage()));
        }

        $this->assertSame(1005000, (int) $baseTx->fresh()->amount);

        // Tahap 2: Rp 330.000
        $p2 = $service->recordPayment($report->fresh(), $this->superAdmin, [
            'amount' => 330000,
            'payment_date' => $report->report_date->copy()->addDay()->format('Y-m-d'),
            'payment_method_id' => $this->cashMethod->id,
            'paid_by' => 'Event Organizer A',
            'notes' => 'Termin 2 pelunasan',
        ]);

        $this->assertNotSame($p1->id, $p2->id);

        $report->refresh();
        $this->assertSame(630000, $report->validCompensationAmount());
        $this->assertSame(1335000, $report->totalEventRevenue());

        // Tetap hanya 1 transaksi pendapatan event
        $txs = FinancialTransaction::all();
        $this->assertCount(1, $txs);
        $eventTx = $txs->first();
        $this->assertSame($baseTx->id, $eventTx->id);
        $this->assertSame(1335000, (int) $eventTx->amount);
        $this->assertStringContainsString('Termasuk Ganti Rugi (Rp 630.000)', (string) $eventTx->description);
        $this->assertSame($eventTx->id, $p1->fresh()->financial_transaction_id);
        $this->assertSame($eventTx->id, $p2->fresh()->financial_transaction_id);

        $summary = $service->eventRevenueSummary($report);
        $this->assertSame(705000, $summary['booth_revenue']);
        $this->assertSame(630000, $summary['total_compensation']);
        $this->assertSame(1335000, $summary['total_event_revenue']);
        $this->assertSame(2, $summary['valid_payment_count']);
    }

    public function test_skenario_4_koreksi_dan_void_pembayaran_menjaga_audit_dan_sinkron_ke_pendapatan_event(): void
    {
        $report = $this->makeSharingProfitReport([
            'event_note' => 'Event Koreksi Pembayaran',
        ], sessionCount: 20, cashAmount: 305000, qrisAmount: 400000);

        app(SessionReportFinancialService::class)->record($report);
        $baseTx = $this->findReportTransaction($report);
        $this->assertNotNull($baseTx);

        $service = app(SessionCompensationService::class);

        $p1 = $service->recordPayment($report, $this->admin, [
            'amount' => 300000,
            'payment_date' => $report->report_date->format('Y-m-d'),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Mitra ABC',
            'notes' => 'Transfer awal',
        ]);
        $p2 = $service->recordPayment($report->fresh(), $this->admin, [
            'amount' => 330000,
            'payment_date' => $report->report_date->format('Y-m-d'),
            'payment_method_id' => $this->cashMethod->id,
            'paid_by' => 'Mitra ABC',
            'notes' => 'Input ganda tidak sengaja',
        ]);

        $this->assertSame(1335000, (int) $baseTx->fresh()->amount);

        // 1. Koreksi nominal p1 via UI Livewire (300.000 -> 250.000)
        $this->actingAs($this->admin);
        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->call('openEditPayment', $p1->id)
            ->set('paymentData.amount', 250000)
            ->set('paymentData.correction_reason', 'Diskon kesepakatan final')
            ->call('savePayment')
            ->assertHasNoErrors();

        $this->assertSame(250000, (int) $p1->fresh()->amount);
        $this->assertSame(580000, $report->fresh()->validCompensationAmount());
        $this->assertSame(1285000, (int) $baseTx->fresh()->amount);

        // 2. Void p2 via UI Livewire -> riwayat tetap tersimpan sebagai Dibatalkan
        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->call('openEditPayment', $p2->id)
            ->set('paymentData.status', SessionReportCompensationPayment::STATUS_VOID)
            ->set('paymentData.void_reason', 'Salah input nominal ganda')
            ->call('savePayment')
            ->assertHasNoErrors();

        $p2->refresh();
        $this->assertSame(SessionReportCompensationPayment::STATUS_VOID, $p2->status);
        $this->assertSame('Salah input nominal ganda', $p2->void_reason);
        $this->assertSame(250000, $report->fresh()->validCompensationAmount());
        $this->assertSame(955000, (int) $baseTx->fresh()->amount);
        $this->assertStringContainsString('Termasuk Ganti Rugi (Rp 250.000)', (string) $baseTx->fresh()->description);

        // Force-delete permanen ditolak model agar jejak histori tidak hilang
        try {
            $p2->forceDelete();
            $this->fail('Force delete pembayaran ganti rugi harus ditolak.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('histori', strtolower($e->getMessage()));
        }

        // 3. Void p1 -> total ganti rugi menjadi 0, transaksi kembali ke Booth saja (Rp 705.000)
        $service->correctPayment($p1->fresh(), $this->superAdmin, [
            'status' => SessionReportCompensationPayment::STATUS_VOID,
            'void_reason' => 'Pembayaran dibatalkan pihak kedua',
            'correction_reason' => 'Cancel invoice event',
        ]);

        $this->assertSame(0, $report->fresh()->validCompensationAmount());
        $this->assertSame(705000, $report->fresh()->totalEventRevenue());
        $this->assertSame(705000, (int) $baseTx->fresh()->amount);
        $this->assertStringNotContainsString('Termasuk Ganti Rugi', (string) $baseTx->fresh()->description);

        // Audit log mencatat seluruh aksi secara lengkap
        $actions = SessionReportCompensationAuditLog::where('session_report_id', $report->id)->pluck('action')->all();
        $this->assertContains(SessionReportCompensationAuditLog::ACTION_PAYMENT_RECORDED, $actions);
        $this->assertContains(SessionReportCompensationAuditLog::ACTION_PAYMENT_CORRECTED, $actions);
        $this->assertContains(SessionReportCompensationAuditLog::ACTION_PAYMENT_VOIDED, $actions);
    }

    public function test_skenario_5_banyak_transaksi_sesi_dan_upgrade_metode_tunggal_serta_detail_rekap(): void
    {
        // Case A: Satu rekap Express Sharing Profit dengan beberapa transaksi sesi Cash + QRIS = Rp 705.000
        $report = SessionReport::create([
            'report_number' => 'SR-ESP-MULTI',
            'report_date' => now()->toDateString(),
            'event_date' => now()->toDateString(),
            'event_note' => 'Multi Session Booth Event',
            'status' => SessionReport::STATUS_APPROVED,
            'cabang_id' => $this->cabangSharingProfit->cabang_id,
            'total_sessions' => 24,
            'total_transactions' => 18,
            'total_cash_amount' => 305000,
            'total_cash_sessions' => 10,
            'total_cash_transactions' => 8,
            'total_qris_amount' => 400000,
            'total_qris_sessions' => 14,
            'total_qris_transactions' => 10,
            'grand_total_amount' => 705000,
            'bonus_amount' => 0,
            'validation_status' => 'VALID',
            'submitted_by' => $this->crew->karyawan_id,
            'approved_by' => $this->supervisor->karyawan_id,
            'approved_at' => now(),
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        SessionTransaction::create(['session_report_id' => $report->id, 'payment_method' => 'CASH', 'session_count' => 5, 'amount' => 150000]);
        SessionTransaction::create(['session_report_id' => $report->id, 'payment_method' => 'CASH', 'session_count' => 5, 'amount' => 155000]);
        SessionTransaction::create(['session_report_id' => $report->id, 'payment_method' => 'QRIS', 'session_count' => 7, 'amount' => 200000]);
        SessionTransaction::create(['session_report_id' => $report->id, 'payment_method' => 'QRIS', 'session_count' => 7, 'amount' => 200000]);

        app(SessionReportFinancialService::class)->record($report->fresh());
        $eventTx = $this->findReportTransaction($report);
        $this->assertNotNull($eventTx);

        app(SessionCompensationService::class)->recordPayment($report->fresh(), $this->admin, [
            'amount' => 630000,
            'payment_date' => $report->report_date->format('Y-m-d'),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Partner Multi',
        ]);

        $eventTx->refresh();
        $this->assertSame(1335000, (int) $eventTx->amount);
        $this->assertCount(1, FinancialTransaction::where('source_id', (string) $report->id)->get());

        // Modal rincian ExpressRekapService harus memuat Tunai (305k), QRIS (400k), dan Ganti Rugi (630k) => total 1.335.000
        $rekapService = app(ExpressRekapService::class);
        $this->assertTrue($rekapService->isConsolidated($eventTx));
        $detail = $rekapService->detailRows($eventTx);
        $this->assertSame(1335000, $detail['total']);
        $this->assertSame(1335000, (int) collect($detail['rows'])->sum('amount'));
        $labels = collect($detail['rows'])->pluck('method')->implode(' | ');
        $this->assertStringContainsString('Tunai', $labels);
        $this->assertStringContainsString('QRIS', $labels);
        $this->assertStringContainsString('Ganti Rugi', $labels);

        // Case B: Event awalnya hanya QRIS (source_id = "{id}-QRIS"), saat ditambah ganti rugi otomatis upgrade in-place menjadi konsolidasi
        $qrisOnlyReport = $this->makeSharingProfitReport([
            'event_note' => 'QRIS Only Upgraded',
        ], sessionCount: 15, cashAmount: 0, qrisAmount: 450000);

        app(SessionReportFinancialService::class)->record($qrisOnlyReport);
        $singleMethodTx = $this->findReportTransaction($qrisOnlyReport);
        $this->assertNotNull($singleMethodTx);
        $this->assertSame($qrisOnlyReport->id . '-QRIS', $singleMethodTx->source_id);
        $this->assertSame(450000, (int) $singleMethodTx->amount);

        app(SessionCompensationService::class)->recordPayment($qrisOnlyReport->fresh(), $this->admin, [
            'amount' => 200000,
            'payment_date' => $qrisOnlyReport->report_date->format('Y-m-d'),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Mitra QRIS Only',
        ]);

        $singleMethodTx->refresh();
        $this->assertSame((string) $qrisOnlyReport->id, $singleMethodTx->source_id);
        $this->assertNull($singleMethodTx->payment_method_id);
        $this->assertSame(650000, (int) $singleMethodTx->amount);
        $this->assertSame(1, FinancialTransaction::where('source_id', 'like', $qrisOnlyReport->id . '%')->count());

        // Case C: Pembayaran ganti rugi dicatat saat report masih WAITING_APPROVAL, baru masuk transaksi keuangan saat Approved
        MailNotification::fake();
        $pendingReport = $this->makeSharingProfitReport([
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
            'event_note' => 'Event Pre Approval',
        ], sessionCount: 10, cashAmount: 200000, qrisAmount: 300000);

        $prePayment = app(SessionCompensationService::class)->recordPayment($pendingReport, $this->admin, [
            'amount' => 150000,
            'payment_date' => $pendingReport->report_date->format('Y-m-d'),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Mitra Pre-Approval',
        ]);
        $this->assertNull($prePayment->financial_transaction_id);
        $this->assertSame(0, FinancialTransaction::where('source_id', (string) $pendingReport->id)->count());

        app(SessionWorkflowService::class)->approve($pendingReport, $this->supervisor);
        $approvedTx = FinancialTransaction::where('source_type', 'session_report')
            ->where('source_id', (string) $pendingReport->id)
            ->first();
        $this->assertNotNull($approvedTx);
        $this->assertSame(650000, (int) $approvedTx->amount);
        $this->assertStringContainsString('Termasuk Ganti Rugi (Rp 150.000)', (string) $approvedTx->description);
        $this->assertSame($approvedTx->id, $prePayment->fresh()->financial_transaction_id);

        // Case D: Pendapatan Booth Rp 0 namun ada ganti rugi Rp 500.000 pada event Approved tetap menghasilkan 1 transaksi event
        $zeroBoothReport = $this->makeSharingProfitReport([
            'event_note' => 'Zero Booth Compensated',
        ], sessionCount: 0, cashAmount: 0, qrisAmount: 0);
        $this->assertSame(0, app(SessionReportFinancialService::class)->record($zeroBoothReport));

        app(SessionCompensationService::class)->recordPayment($zeroBoothReport->fresh(), $this->admin, [
            'amount' => 500000,
            'payment_date' => $zeroBoothReport->report_date->format('Y-m-d'),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Mitra Zero Booth',
        ]);

        $zeroBoothTx = FinancialTransaction::where('source_type', 'session_report')
            ->where('source_id', (string) $zeroBoothReport->id)
            ->first();
        $this->assertNotNull($zeroBoothTx);
        $this->assertSame(500000, (int) $zeroBoothTx->amount);
    }

    public function test_skenario_6_sinkronisasi_lengkap_ke_jurnal_umum_export_pdf_laba_rugi_rekap_perbulan_dashboard_dan_express_event(): void
    {
        $reportDate = now()->startOfMonth()->addDays(4);

        $report = $this->makeSharingProfitReport([
            'report_date' => $reportDate->toDateString(),
            'event_date' => $reportDate->toDateString(),
            'event_note' => 'Grand Wedding Surabaya',
        ], sessionCount: 15, cashAmount: 305000, qrisAmount: 400000);

        app(SessionReportFinancialService::class)->record($report);

        // Hubungkan ke ExpressEvent sebelum pembayaran ganti rugi
        $expressEvent = ExpressEvent::create([
            'event_name' => 'Grand Wedding Surabaya',
            'operational_type' => ExpressEvent::TYPE_SHARING_PROFIT,
            'start_date' => $reportDate->toDateString(),
            'end_date' => $reportDate->toDateString(),
            'reconciliation_status' => ExpressEvent::RECON_FULLY_ALLOCATED,
            'hpp_status' => ExpressEvent::HPP_PENDING,
        ]);
        $recap = ExpressEventRecap::create([
            'express_event_id' => $expressEvent->id,
            'session_report_id' => $report->id,
            'status' => ExpressEventRecap::STATUS_ACTIVE,
        ]);
        ExpressEventRecapAllocation::create([
            'express_event_recap_id' => $recap->id,
            'allocated_sessions' => 15,
            'allocated_sheets' => 30,
            'allocated_revenue' => 705000,
        ]);

        // Admin menambahkan pembayaran ganti rugi Rp 630.000
        app(SessionCompensationService::class)->recordPayment($report->fresh(), $this->admin, [
            'amount' => 630000,
            'payment_date' => $reportDate->toDateString(),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Wedding Organizer Surabaya',
            'notes' => 'Kompensasi minimum partner',
        ]);

        // 1. Transaksi Keuangan: hanya 1 transaksi Rp 1.335.000
        $this->assertSame(1, FinancialTransaction::count());
        $eventTx = FinancialTransaction::firstOrFail();
        $this->assertSame(1335000, (int) $eventTx->amount);
        $this->assertStringContainsString('Termasuk Ganti Rugi (Rp 630.000)', (string) $eventTx->description);

        // 2. Jurnal Umum (KeuanganService + KeuanganReport Livewire + Export CSV)
        $keuanganService = app(KeuanganService::class);
        $summary = $keuanganService->summary($reportDate->copy()->startOfMonth(), $reportDate->copy()->endOfMonth());
        $this->assertSame(1335000, $summary['income']);
        $this->assertSame(0, $summary['expense']);
        $this->assertSame(1335000, $summary['balance']);

        $this->actingAs($this->superAdmin);
        $livewireReport = Livewire::test(KeuanganReport::class)
            ->set('data.periode', KeuanganService::PRESET_THIS_MONTH);

        $reportData = $livewireReport->instance()->reportData();
        $this->assertSame(1335000, $reportData['summary']['income']);

        $csvCall = $livewireReport->callAction('export');
        $csvCall->assertFileDownloaded();
        $rawDownload = (string) ($csvCall->effects['download']['content'] ?? '');
        $decodedCsv = base64_decode($rawDownload, true);
        $csvContent = ($decodedCsv !== false && str_contains($decodedCsv, 'Tanggal,Jenis,Akun'))
            ? $decodedCsv
            : $rawDownload;
        $this->assertStringContainsString('Rp 1.335.000', $csvContent);
        $this->assertStringContainsString('Termasuk Ganti Rugi', $csvContent);
        $this->assertStringNotContainsString(SessionCompensationFinancialService::CATEGORY_NAME, $csvContent);

        // 3. Laporan Laba Rugi (service & PDF controller)
        $labaRugi = $keuanganService->labaRugiReport($reportDate->copy()->startOfMonth(), $reportDate->copy()->endOfMonth());
        $this->assertSame(1335000, $labaRugi['pendapatan']['total']);
        $this->assertSame(1335000, $labaRugi['ringkasan']['laba_rugi']);
        $this->assertSame(1335000, $labaRugi['pendapatan']['rows']['Express'] ?? 0);
        $this->assertArrayNotHasKey(SessionCompensationFinancialService::CATEGORY_NAME, $labaRugi['pendapatan']['rows']);

        $pdfDetail = $this->get(route('keuangan.laporan.cetak', [
            'format' => 'detail',
            'periode' => KeuanganService::PRESET_THIS_MONTH,
        ]));
        $pdfDetail->assertOk();

        $pdfLabaRugi = $this->get(route('keuangan.laporan.cetak', [
            'format' => 'laba_rugi',
            'periode' => KeuanganService::PRESET_THIS_MONTH,
        ]));
        $pdfLabaRugi->assertOk();

        // 4. Rekap Perbulan
        $rekapData = app(RekapPerbulanService::class)->getReportData((int) $reportDate->year, (int) $reportDate->month);
        $expressBoothIncome = (int) $rekapData['booth_table']['rows'][RekapPerbulanService::BOOTH_EXPRESS]['income'];
        $this->assertSame(1335000, $expressBoothIncome);

        $expressEventRow = collect($rekapData['express_events_data']['events'])
            ->firstWhere('id', $expressEvent->id);
        $this->assertNotNull($expressEventRow);
        $this->assertSame(1335000, (int) $expressEventRow['revenue']);

        // 5. ExpressEvent HPP & Revenue ter-rekonsiliasi otomatis menjadi 1.335.000 (tidak 705.000 lagi)
        $this->assertSame(1335000, (int) $expressEvent->fresh()->effective_revenue);
        $this->assertSame(1335000, (int) $recap->fresh()->source_revenue);
        $this->assertSame(1335000, (int) $recap->fresh()->event_allocated_revenue);

        // 6. Dashboard & SessionOverviewWidget tetap sehat dan menampilkan total terpadu
        Livewire::test(Dashboard::class)
            ->assertOk()
            ->assertSee('1.335.000');

        Livewire::test(SessionOverviewWidget::class)
            ->assertOk()
            ->assertSee('1.335.000');

        // 7. Menghapus SessionReport membersihkan transaksi terpadu di Transaksi Keuangan
        $report->delete();
        $this->assertSame(0, FinancialTransaction::count());
    }

    public function test_otorisasi_dan_validasi_ganti_rugi_per_role(): void
    {
        $report = $this->makeSharingProfitReport();
        $service = app(SessionCompensationService::class);
        $payment = $service->recordPayment($report, $this->admin, [
            'amount' => 250000,
            'payment_date' => $report->report_date->format('Y-m-d'),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Partner Resmi',
        ]);

        // 1. Supervisor & Crew yang ditugaskan hanya read-only di panel dan ditolak backend
        foreach ([$this->supervisor, $this->crew] as $readOnlyUser) {
            $this->actingAs($readOnlyUser);

            Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
                ->assertSee('Rp 250.000')
                ->assertDontSee('Tambah Pembayaran')
                ->assertDontSee('Koreksi')
                ->call('openPaymentForm')
                ->assertNotified('Akses ditolak')
                ->call('openEditPayment', $payment->id)
                ->assertNotified('Akses ditolak');

            try {
                $service->recordPayment($report->fresh(), $readOnlyUser, [
                    'amount' => 100000,
                    'payment_date' => now()->toDateString(),
                    'payment_method_id' => $this->cashMethod->id,
                    'paid_by' => 'Test',
                ]);
                $this->fail('User non-Admin tidak boleh mencatat pembayaran.');
            } catch (AuthorizationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }

            try {
                $service->correctPayment($payment->fresh(), $readOnlyUser, [
                    'amount' => 100000,
                    'correction_reason' => 'Unauthorized',
                ]);
                $this->fail('User non-Admin tidak boleh mengoreksi pembayaran.');
            } catch (AuthorizationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // 2. Crew lain yang tidak ditugaskan ditolak total
        $this->actingAs($this->otherCrew);
        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->assertDontSee('Pembayaran Ganti Rugi');

        try {
            $service->recordPayment($report->fresh(), $this->otherCrew, [
                'amount' => 100000,
                'payment_date' => now()->toDateString(),
                'payment_method_id' => $this->cashMethod->id,
                'paid_by' => 'Test',
            ]);
            $this->fail('Crew yang tidak ditugaskan harus ditolak.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // 3. Validasi input nominal <= 0 & alasan pembatalan kosong
        $this->expectException(ValidationException::class);
        $service->recordPayment($report->fresh(), $this->admin, [
            'amount' => 0,
            'payment_date' => now()->toDateString(),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Partner Resmi',
        ]);
    }

    public function test_migrasi_data_ganti_rugi_lama_bersifat_idempoten_dan_tanpa_duplikasi(): void
    {
        $eventDate = now()->startOfMonth()->addDays(6);

        $report = $this->makeSharingProfitReport([
            'report_date' => $eventDate->toDateString(),
            'event_date' => $eventDate->toDateString(),
            'event_note' => 'Legacy Event Migration',
        ], sessionCount: 15, cashAmount: 300000, qrisAmount: 450000);

        $expressEvent = ExpressEvent::create([
            'event_name' => 'Legacy Event Migration',
            'operational_type' => ExpressEvent::TYPE_SHARING_PROFIT,
            'start_date' => $eventDate->toDateString(),
            'end_date' => $eventDate->toDateString(),
            'reconciliation_status' => ExpressEvent::RECON_FULLY_ALLOCATED,
            'hpp_status' => ExpressEvent::HPP_PENDING,
        ]);
        $recap = ExpressEventRecap::create([
            'express_event_id' => $expressEvent->id,
            'session_report_id' => $report->id,
            'status' => ExpressEventRecap::STATUS_ACTIVE,
        ]);
        ExpressEventRecapAllocation::create([
            'express_event_recap_id' => $recap->id,
            'allocated_sessions' => 15,
            'allocated_sheets' => 30,
            'allocated_revenue' => 750000,
        ]);

        // Simulasikan data lama: parent compensation + payments + 1 transaksi booth + 2 transaksi Pendapatan Ganti Rugi terpisah
        $expressAccount = FinancialAccount::where('name', 'Photomate Express')->firstOrFail();
        $parentIncome = FinancialParentCategory::where('name', FinancialParentCategory::NAME_INCOME)->firstOrFail();
        $boothCat = FinancialCategory::where('name', SessionReportFinancialService::CATEGORY_NAME)->firstOrFail();
        $legacyCompCat = FinancialCategory::create([
            'name' => SessionCompensationFinancialService::CATEGORY_NAME,
            'transaction_type' => FinancialCategory::TYPE_INCOME,
            'parent_category_id' => $parentIncome->id,
            'is_active' => true,
        ]);

        $oldEventTx = FinancialTransaction::create([
            'transaction_date' => $eventDate->toDateString(),
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'account_id' => $expressAccount->id,
            'parent_category_id' => $parentIncome->id,
            'category_id' => $boothCat->id,
            'payment_method_id' => null,
            'cabang_id' => $this->cabangSharingProfit->cabang_id,
            'description' => 'Rekap Sesi #Legacy Event Migration (Express Sharing Profit)',
            'amount' => 750000,
            'source_type' => 'session_report',
            'source_id' => (string) $report->id,
            'recorded_by' => $this->supervisor->karyawan_id,
            'submitted_by' => $this->crew->karyawan_id,
        ]);

        $compensation = SessionReportCompensation::create([
            'session_report_id' => $report->id,
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 40,
            'agreed_compensation_amount' => 500000,
            'created_by' => $this->admin->karyawan_id,
        ]);

        $legacyTx1 = FinancialTransaction::create([
            'transaction_date' => $eventDate->toDateString(),
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'account_id' => $expressAccount->id,
            'parent_category_id' => $parentIncome->id,
            'category_id' => $legacyCompCat->id,
            'payment_method_id' => $this->transferMethod->id,
            'cabang_id' => $this->cabangSharingProfit->cabang_id,
            'description' => 'Ganti Rugi Event Legacy Termin 1',
            'amount' => 200000,
            'source_type' => SessionCompensationFinancialService::SOURCE,
            'source_id' => '901',
            'recorded_by' => $this->admin->karyawan_id,
        ]);

        $legacyTx2 = FinancialTransaction::create([
            'transaction_date' => $eventDate->toDateString(),
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'account_id' => $expressAccount->id,
            'parent_category_id' => $parentIncome->id,
            'category_id' => $legacyCompCat->id,
            'payment_method_id' => $this->cashMethod->id,
            'cabang_id' => $this->cabangSharingProfit->cabang_id,
            'description' => 'Ganti Rugi Event Legacy Termin 2',
            'amount' => 300000,
            'source_type' => SessionCompensationFinancialService::SOURCE,
            'source_id' => '902',
            'recorded_by' => $this->admin->karyawan_id,
        ]);

        $pay1 = SessionReportCompensationPayment::create([
            'compensation_id' => $compensation->id,
            'session_report_id' => $report->id,
            'payment_date' => $eventDate->toDateString(),
            'amount' => 200000,
            'payment_method_id' => $this->transferMethod->id,
            'payment_method_name' => 'Transfer',
            'paid_by' => 'Partner Legacy',
            'status' => SessionReportCompensationPayment::STATUS_VALID,
            'financial_transaction_id' => $legacyTx1->id,
            'recorded_by' => $this->admin->karyawan_id,
        ]);

        $pay2 = SessionReportCompensationPayment::create([
            'compensation_id' => $compensation->id,
            'session_report_id' => $report->id,
            'payment_date' => $eventDate->toDateString(),
            'amount' => 300000,
            'payment_method_id' => $this->cashMethod->id,
            'payment_method_name' => 'Cash',
            'paid_by' => 'Partner Legacy',
            'status' => SessionReportCompensationPayment::STATUS_VALID,
            'financial_transaction_id' => $legacyTx2->id,
            'recorded_by' => $this->admin->karyawan_id,
        ]);

        $payVoid = SessionReportCompensationPayment::create([
            'compensation_id' => $compensation->id,
            'session_report_id' => $report->id,
            'payment_date' => $eventDate->toDateString(),
            'amount' => 100000,
            'payment_method_id' => $this->cashMethod->id,
            'payment_method_name' => 'Cash',
            'paid_by' => 'Partner Legacy',
            'status' => SessionReportCompensationPayment::STATUS_VOID,
            'void_reason' => 'Sudah dibatalkan sebelum migrasi',
            'recorded_by' => $this->admin->karyawan_id,
        ]);

        SessionReportCompensationAuditLog::create([
            'compensation_id' => $compensation->id,
            'session_report_id' => $report->id,
            'payment_id' => $pay1->id,
            'action' => SessionReportCompensationAuditLog::ACTION_PAYMENT_RECORDED,
            'user_id' => $this->admin->karyawan_id,
            'note' => 'Legacy log entry',
        ]);

        // Sebelum migrasi ada 3 transaksi aktif (750k + 200k + 300k = 1.250k) dengan source_type terpisah
        $this->assertSame(3, FinancialTransaction::count());

        // Jalankan file migrasi resmi
        $migration = require database_path('migrations/2026_12_02_000000_merge_session_compensation_into_event_revenue.php');
        $migration->up();

        // Verifikasi hasil migrasi pertama
        $this->assertSame(1, FinancialTransaction::count());
        $unifiedTx = FinancialTransaction::firstOrFail();
        $this->assertSame($oldEventTx->id, $unifiedTx->id);
        $this->assertSame('session_report', $unifiedTx->source_type);
        $this->assertSame(1250000, (int) $unifiedTx->amount);
        $this->assertStringContainsString('Termasuk Ganti Rugi (Rp 500.000)', (string) $unifiedTx->description);

        $this->assertSoftDeleted('financial_transactions', ['id' => $legacyTx1->id]);
        $this->assertSoftDeleted('financial_transactions', ['id' => $legacyTx2->id]);

        // Pembayaran & log histori tetap utuh dan terhubung ke transaksi terpadu
        $this->assertSame($unifiedTx->id, $pay1->fresh()->financial_transaction_id);
        $this->assertSame($unifiedTx->id, $pay2->fresh()->financial_transaction_id);
        $this->assertSame(SessionReportCompensationPayment::STATUS_VOID, $payVoid->fresh()->status);
        $this->assertSame(1, SessionReportCompensationAuditLog::where('session_report_id', $report->id)->where('note', 'Legacy log entry')->count());

        // ExpressEvent & Jurnal Umum & Laba Rugi sinkron ke 1.250.000 tanpa double counting
        $this->assertSame(1250000, (int) $expressEvent->fresh()->effective_revenue);
        $summary = app(KeuanganService::class)->summary($eventDate->copy()->startOfMonth(), $eventDate->copy()->endOfMonth());
        $this->assertSame(1250000, $summary['income']);

        // Jalankan migrasi kedua kali untuk memastikan idempoten penuh (tidak menggandakan transaksi/alokasi)
        $migration->up();
        $secondRunStats = app(SessionCompensationFinancialService::class)->migrateLegacyCompensationTransactions();
        $this->assertSame(0, $secondRunStats['legacy_transactions_archived']);
        $this->assertSame(1, FinancialTransaction::count());
        $this->assertSame($unifiedTx->id, FinancialTransaction::firstOrFail()->id);
        $this->assertSame(1250000, (int) FinancialTransaction::firstOrFail()->amount);
        $this->assertSame(1250000, (int) $expressEvent->fresh()->effective_revenue);
    }
}
