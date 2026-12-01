<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\SessionReportResource\Pages\EditSessionReport;
use App\Filament\Resources\SessionReportResource\Pages\ViewSessionReport;
use App\Filament\Widgets\SessionOverviewWidget;
use App\Livewire\SessionReportCompensationPanel;
use App\Models\Cabang;
use App\Models\ExpressEvent;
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
use App\Services\ExpressEventSyncService;
use App\Services\KeuanganService;
use App\Services\PricingService;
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

    protected function makeSharingProfitReport(array $overrides = [], int $sessionCount = 15, int $cashAmount = 300000, int $qrisAmount = 450000): SessionReport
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
            'total_cash_sessions' => $sessionCount,
            'total_cash_transactions' => (int) floor($sessionCount / 2),
            'total_qris_amount' => $qrisAmount,
            'total_qris_sessions' => $sessionCount,
            'total_qris_transactions' => $sessionCount - (int) floor($sessionCount / 2),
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
                    'session_count' => max(1, $sessionCount),
                    'amount' => $cashAmount,
                ]);
            }
            if ($qrisAmount > 0) {
                SessionTransaction::create([
                    'session_report_id' => $report->id,
                    'payment_method' => 'QRIS',
                    'session_count' => max(1, $sessionCount),
                    'amount' => $qrisAmount,
                ]);
            }
        }

        return $report->fresh(['cabang', 'crews', 'transactions']);
    }

    public function test_hanya_express_sharing_profit_yang_menampilkan_informasi_ganti_rugi(): void
    {
        $sharingReport = $this->makeSharingProfitReport();

        $otherReports = [
            'self_run' => $this->makeSharingProfitReport(['cabang_id' => $this->cabangSelfRun->cabang_id]),
            'sewa' => $this->makeSharingProfitReport(['cabang_id' => $this->cabangSewa->cabang_id]),
            'janus' => $this->makeSharingProfitReport(['cabang_id' => $this->cabangJanus->cabang_id, 'event_note' => null, 'event_date' => null]),
            'golio' => $this->makeSharingProfitReport(['cabang_id' => $this->cabangGolio->cabang_id, 'event_note' => null, 'event_date' => null]),
        ];

        $this->actingAs($this->admin);

        // Express Sharing Profit shows the section on View & Livewire component
        $this->get(ViewSessionReport::getUrl(['record' => $sharingReport]))
            ->assertOk()
            ->assertSee('Informasi Ganti Rugi');

        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $sharingReport->id])
            ->assertSee('Informasi Ganti Rugi')
            ->assertSee('Atur Kesepakatan');

        // Also appears on EditSessionReport when DRAFT
        $draftSharing = $this->makeSharingProfitReport(['status' => SessionReport::STATUS_DRAFT]);
        $this->get(EditSessionReport::getUrl(['record' => $draftSharing]))
            ->assertOk()
            ->assertSee('Informasi Ganti Rugi');

        // Other branches MUST NOT display the section and MUST fail backend guard
        foreach ($otherReports as $branchKey => $otherReport) {
            $this->get(ViewSessionReport::getUrl(['record' => $otherReport]))
                ->assertOk()
                ->assertDontSee('Informasi Ganti Rugi');

            Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $otherReport->id])
                ->assertDontSee('Informasi Ganti Rugi')
                ->call('openAgreementForm')
                ->assertNotified('Fitur tidak tersedia');

            $draftOther = $this->makeSharingProfitReport([
                'cabang_id' => $otherReport->cabang_id,
                'status' => SessionReport::STATUS_DRAFT,
                'event_note' => null,
                'event_date' => null,
            ]);
            if (in_array($branchKey, ['self_run', 'sewa'], true)) {
                $draftOther->refresh();
            }
            $this->get(EditSessionReport::getUrl(['record' => $draftOther]))
                ->assertOk()
                ->assertDontSee('Informasi Ganti Rugi');

            try {
                app(SessionCompensationService::class)->saveAgreement($otherReport, $this->admin, [
                    'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
                    'agreed_compensation_amount' => 500000,
                ]);
                $this->fail("Cabang {$branchKey} seharusnya ditolak.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Express Sharing Profit', $e->getMessage());
            }
        }
    }

    public function test_skenario_1_dan_2_target_minimum_20_sesi_dan_40_sesi_fleksibel_tanpa_aturan_permanen(): void
    {
        $service = app(SessionCompensationService::class);
        $this->actingAs($this->admin);

        // Fresh report must have NO hardcoded default targets (neither 40 sessions nor 1.500.000)
        $freshReport = $this->makeSharingProfitReport([], sessionCount: 25, cashAmount: 400000, qrisAmount: 400000);
        $defaultEval = $service->evaluateReportPerformance($freshReport);
        $this->assertNull($defaultEval['min_sessions']);
        $this->assertNull($defaultEval['min_revenue']);
        $this->assertSame('Tidak Ada Target', $defaultEval['session_status_label']);
        $this->assertSame('Tidak Ada Target', $defaultEval['revenue_status_label']);
        $this->assertSame('Tidak Ada Kewajiban', $defaultEval['payment_status_label']);

        // Skenario 1: Event A dengan target minimum 20 sesi (realisasi 25 sesi -> Memenuhi Target)
        $compA = $service->saveAgreement($freshReport, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_NONE,
            'min_sessions' => 20,
            'min_revenue' => null,
            'agreement_notes' => 'Minimal 20 sesi, tercapai.',
        ]);
        $evalA = $service->evaluateReportPerformance($freshReport, $compA);
        $this->assertSame(20, $evalA['min_sessions']);
        $this->assertSame(25, $evalA['actual_sessions']);
        $this->assertSame('Memenuhi Target', $evalA['session_status_label']);
        $this->assertSame('Tidak Ada Target', $evalA['revenue_status_label']);

        // Skenario 2: Event B dengan target minimum 40 sesi (realisasi 25 sesi -> Tidak Memenuhi Target)
        $reportB = $this->makeSharingProfitReport([], sessionCount: 25, cashAmount: 500000, qrisAmount: 500000);
        $compB = $service->saveAgreement($reportB, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 40,
            'min_revenue' => null,
            'agreed_compensation_amount' => 750000,
            'agreement_notes' => 'Minimal 40 sesi, apabila tidak tercapai kompensasi Rp750.000.',
        ]);
        $evalB = $service->evaluateReportPerformance($reportB, $compB);
        $this->assertSame(40, $evalB['min_sessions']);
        $this->assertSame(25, $evalB['actual_sessions']);
        $this->assertSame('Tidak Memenuhi Target', $evalB['session_status_label']);
        // Nominal ganti rugi tetap manual 750.000, bukan hasil kalkulasi selisih sesi!
        $this->assertSame(750000, $evalB['agreed_compensation_amount']);
        $this->assertSame('Belum Dibayar', $evalB['payment_status_label']);
    }

    public function test_skenario_3_4_5_6_7_kombinasi_target_omzet_sesi_dan_tanpa_kewajiban(): void
    {
        $service = app(SessionCompensationService::class);
        $this->actingAs($this->superAdmin);

        // Skenario 3 & 5: Target minimum omzet saja (Rp1.500.000, realisasi Rp1.100.000 -> Tidak Memenuhi Target)
        $reportC = $this->makeSharingProfitReport([], sessionCount: 22, cashAmount: 600000, qrisAmount: 500000);
        $compC = $service->saveAgreement($reportC, $this->superAdmin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => null,
            'min_revenue' => 1500000,
            'agreed_compensation_amount' => 400000,
            'agreement_notes' => 'Minimal omzet Rp1.500.000, ganti rugi disepakati Rp400.000.',
        ]);
        $evalC = $service->evaluateReportPerformance($reportC, $compC);
        $this->assertNull($evalC['min_sessions']);
        $this->assertSame('Tidak Ada Target', $evalC['session_status_label']);
        $this->assertSame(1500000, $evalC['min_revenue']);
        $this->assertSame(1100000, $evalC['actual_revenue']);
        $this->assertSame('Tidak Memenuhi Target', $evalC['revenue_status_label']);
        $this->assertSame(400000, $evalC['total_obligation']);

        // Skenario 4: Hanya target sesi (target 30, realisasi 30 -> Memenuhi Target)
        $reportSesiOnly = $this->makeSharingProfitReport([], sessionCount: 30, cashAmount: 500000, qrisAmount: 500000);
        $compSesiOnly = $service->saveAgreement($reportSesiOnly, $this->superAdmin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_NONE,
            'min_sessions' => 30,
            'min_revenue' => null,
        ]);
        $evalSesiOnly = $service->evaluateReportPerformance($reportSesiOnly, $compSesiOnly);
        $this->assertSame('Memenuhi Target', $evalSesiOnly['session_status_label']);
        $this->assertSame('Tidak Ada Target', $evalSesiOnly['revenue_status_label']);

        // Kedua target diisi bersamaan (target sesi 20, target omzet 1.000.000; realisasi 25 sesi & 1.600.000)
        $reportBoth = $this->makeSharingProfitReport([], sessionCount: 25, cashAmount: 800000, qrisAmount: 800000);
        $compBoth = $service->saveAgreement($reportBoth, $this->superAdmin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_NONE,
            'min_sessions' => 20,
            'min_revenue' => 1000000,
        ]);
        $evalBoth = $service->evaluateReportPerformance($reportBoth, $compBoth);
        $this->assertSame('Memenuhi Target', $evalBoth['session_status_label']);
        $this->assertSame('Memenuhi Target', $evalBoth['revenue_status_label']);

        // Skenario 6: Event tanpa target minimum (keduanya kosong), tetap bisa ada kewajiban ganti rugi manual
        $reportNoTarget = $this->makeSharingProfitReport([], sessionCount: 10, cashAmount: 200000, qrisAmount: 200000);
        $compNoTarget = $service->saveAgreement($reportNoTarget, $this->superAdmin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => null,
            'min_revenue' => null,
            'agreed_compensation_amount' => 350000,
            'agreement_notes' => 'Kesepakatan khusus penggantian kerusakan alat.',
        ]);
        $evalNoTarget = $service->evaluateReportPerformance($reportNoTarget, $compNoTarget);
        $this->assertNull($evalNoTarget['min_sessions']);
        $this->assertNull($evalNoTarget['min_revenue']);
        $this->assertSame('Tidak Ada Target', $evalNoTarget['session_status_label']);
        $this->assertSame('Tidak Ada Target', $evalNoTarget['revenue_status_label']);
        $this->assertSame(350000, $evalNoTarget['total_obligation']);

        // Skenario 7: Event tanpa kewajiban ganti rugi -> Tidak Ada Kewajiban, tidak bisa catat pembayaran
        $reportNoOblig = $this->makeSharingProfitReport([], sessionCount: 18);
        $service->saveAgreement($reportNoOblig, $this->superAdmin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_NONE,
            'min_sessions' => 20,
            'agreement_notes' => 'Dibebaskan dari ganti rugi oleh manajemen.',
        ]);

        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $reportNoOblig->id])
            ->assertSee('Tidak Ada Kewajiban')
            ->assertDontSee('Catat Pembayaran Ganti Rugi');

        $this->expectException(ValidationException::class);
        $service->recordPayment($reportNoOblig, $this->superAdmin, [
            'amount' => 100000,
            'payment_date' => now()->toDateString(),
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Panitia Event',
        ]);
    }

    public function test_skenario_8_pembayaran_penuh_via_livewire_dan_bukti_pembayaran(): void
    {
        Storage::fake('public');
        $this->actingAs($this->admin);

        $report = $this->makeSharingProfitReport();

        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->call('openAgreementForm')
            ->fillForm([
                'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
                'min_sessions' => 20,
                'agreed_compensation_amount' => 500000,
                'agreement_notes' => 'Target 20 sesi, kompensasi Rp500.000.',
            ], 'agreementForm')
            ->call('saveAgreement')
            ->assertHasNoFormErrors([], 'agreementForm')
            ->assertSee('Belum Dibayar')
            ->call('openPaymentForm')
            ->fillForm([
                'amount' => 500000,
                'payment_date' => '2026-11-30',
                'payment_method_id' => $this->transferMethod->id,
                'paid_by' => 'Event Organizer Nusantara',
                'notes' => 'Pelunasan penuh via transfer BCA',
                'evidence_upload' => UploadedFile::fake()->image('bukti-transfer.png'),
            ], 'paymentForm')
            ->call('savePayment')
            ->assertHasNoFormErrors([], 'paymentForm')
            ->assertSee('Lunas')
            ->assertSee('Event Organizer Nusantara')
            ->assertSee('Rp 500.000');

        $payment = SessionReportCompensationPayment::firstOrFail();
        $this->assertSame(500000, $payment->amount);
        $this->assertSame($this->admin->karyawan_id, $payment->recorded_by);
        $this->assertNotNull($payment->evidence_path);
        Storage::disk('public')->assertExists($payment->evidence_path);

        $summary = app(SessionCompensationService::class)->evaluateReportPerformance($report->fresh());
        $this->assertSame(500000, $summary['total_obligation']);
        $this->assertSame(500000, $summary['total_paid']);
        $this->assertSame(0, $summary['remaining_amount']);
        $this->assertSame('Lunas', $summary['payment_status_label']);
    }

    public function test_skenario_9_pembayaran_bertahap_tersimpan_sebagai_record_terpisah(): void
    {
        $this->actingAs($this->admin);
        $service = app(SessionCompensationService::class);
        $report = $this->makeSharingProfitReport();

        $service->saveAgreement($report, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 25,
            'agreed_compensation_amount' => 500000,
        ]);

        // Pembayaran 1: Rp200.000 -> Sebagian Dibayar, Sisa Rp300.000
        $p1 = $service->recordPayment($report, $this->admin, [
            'amount' => 200000,
            'payment_date' => '2026-11-28',
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Bpk. Hendra (Pihak Kedua)',
            'notes' => 'Termin 1',
        ]);
        $eval1 = $service->evaluateReportPerformance($report->fresh());
        $this->assertSame(200000, $eval1['total_paid']);
        $this->assertSame(300000, $eval1['remaining_amount']);
        $this->assertSame('Sebagian Dibayar', $eval1['payment_status_label']);

        // Pembayaran 2: Rp150.000 -> Sebagian Dibayar, Sisa Rp150.000
        $p2 = $service->recordPayment($report, $this->admin, [
            'amount' => 150000,
            'payment_date' => '2026-11-29',
            'payment_method_id' => $this->cashMethod->id,
            'paid_by' => 'Bpk. Hendra (Pihak Kedua)',
            'notes' => 'Termin 2',
        ]);
        $eval2 = $service->evaluateReportPerformance($report->fresh());
        $this->assertSame(350000, $eval2['total_paid']);
        $this->assertSame(150000, $eval2['remaining_amount']);
        $this->assertSame('Sebagian Dibayar', $eval2['payment_status_label']);

        // Pembayaran 3: Rp150.000 -> Lunas, Sisa Rp0
        $p3 = $service->recordPayment($report, $this->superAdmin, [
            'amount' => 150000,
            'payment_date' => '2026-11-30',
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Bpk. Hendra (Pihak Kedua)',
            'notes' => 'Termin 3 pelunasan',
        ]);
        $eval3 = $service->evaluateReportPerformance($report->fresh());
        $this->assertSame(500000, $eval3['total_paid']);
        $this->assertSame(0, $eval3['remaining_amount']);
        $this->assertSame('Lunas', $eval3['payment_status_label']);

        // All 3 records remain separate in database (never overwritten)
        $this->assertCount(3, SessionReportCompensationPayment::where('session_report_id', $report->id)->get());
        $this->assertSame(200000, $p1->fresh()->amount);
        $this->assertSame(150000, $p2->fresh()->amount);
        $this->assertSame(150000, $p3->fresh()->amount);
    }

    public function test_skenario_10_perubahan_nominal_kewajiban_setelah_pembayaran_menghitung_ulang_dan_deteksi_kelebihan(): void
    {
        $this->actingAs($this->admin);
        $service = app(SessionCompensationService::class);
        $report = $this->makeSharingProfitReport();

        $service->saveAgreement($report, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 25,
            'agreed_compensation_amount' => 500000,
        ]);

        $payment = $service->recordPayment($report, $this->admin, [
            'amount' => 400000,
            'payment_date' => '2026-11-29',
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'PT Partner Event',
        ]);

        // Admin changes obligation upward to Rp600.000 -> payment history stays, remaining = Rp200.000, status = Sebagian Dibayar
        $service->saveAgreement($report, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 30,
            'agreed_compensation_amount' => 600000,
        ]);

        $this->assertDatabaseHas('session_report_compensation_payments', ['id' => $payment->id, 'amount' => 400000]);
        $evalUp = $service->evaluateReportPerformance($report->fresh());
        $this->assertSame(600000, $evalUp['total_obligation']);
        $this->assertSame(400000, $evalUp['total_paid']);
        $this->assertSame(200000, $evalUp['remaining_amount']);
        $this->assertFalse($evalUp['has_overpayment']);
        $this->assertSame('Sebagian Dibayar', $evalUp['payment_status_label']);

        // Admin changes obligation downward to Rp300.000 -> payment history stays, overpayment Rp100.000 detected!
        $service->saveAgreement($report, $this->superAdmin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 20,
            'agreed_compensation_amount' => 300000,
        ]);

        $this->assertDatabaseHas('session_report_compensation_payments', ['id' => $payment->id, 'amount' => 400000]);
        $evalDown = $service->evaluateReportPerformance($report->fresh());
        $this->assertSame(300000, $evalDown['total_obligation']);
        $this->assertSame(400000, $evalDown['total_paid']);
        $this->assertSame(0, $evalDown['remaining_amount']);
        $this->assertTrue($evalDown['has_overpayment']);
        $this->assertSame(100000, $evalDown['overpayment_amount']);

        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->assertSee('Kelebihan Pembayaran Terdeteksi')
            ->assertSee('Rp 100.000');
    }

    public function test_skenario_11_dan_12_karyawan_dan_supervisor_hanya_read_only_dan_ditolak_di_backend(): void
    {
        $service = app(SessionCompensationService::class);
        $report = $this->makeSharingProfitReport();

        $this->actingAs($this->admin);
        $service->saveAgreement($report, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 20,
            'agreed_compensation_amount' => 500000,
            'agreement_notes' => 'Kesepakatan resmi.',
        ]);
        $payment = $service->recordPayment($report, $this->admin, [
            'amount' => 200000,
            'payment_date' => '2026-11-30',
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Pihak Kedua',
        ]);

        // Skenario 11 (Karyawan own report) & Skenario 12 (Supervisor)
        foreach ([$this->crew, $this->supervisor] as $readOnlyUser) {
            $this->actingAs($readOnlyUser);

            // Can view read-only
            Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
                ->assertSee('Informasi Ganti Rugi')
                ->assertSee('Sebagian Dibayar')
                ->assertSee('Kesepakatan resmi.')
                ->assertDontSee('Atur Kesepakatan')
                ->assertDontSee('Edit Kesepakatan')
                ->assertDontSee('Catat Pembayaran Ganti Rugi')
                ->assertDontSee('Koreksi')
                ->call('openAgreementForm')
                ->assertSet('showAgreementForm', false)
                ->assertNotified('Akses ditolak')
                ->call('openPaymentForm')
                ->assertSet('showPaymentForm', false)
                ->assertNotified('Akses ditolak')
                ->call('openEditPayment', $payment->id)
                ->assertSet('showPaymentForm', false)
                ->assertNotified('Akses ditolak');

            // Backend Service MUST reject all mutations with AuthorizationException
            try {
                $service->saveAgreement($report, $readOnlyUser, [
                    'obligation_status' => SessionReportCompensation::OBLIGATION_NONE,
                ]);
                $this->fail('User non-admin seharusnya ditolak saat saveAgreement.');
            } catch (AuthorizationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }

            try {
                $service->recordPayment($report, $readOnlyUser, [
                    'amount' => 100000,
                    'payment_date' => '2026-11-30',
                    'payment_method_id' => $this->transferMethod->id,
                    'paid_by' => 'Hack',
                ]);
                $this->fail('User non-admin seharusnya ditolak saat recordPayment.');
            } catch (AuthorizationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }

            try {
                $service->correctPayment($payment, $readOnlyUser, [
                    'amount' => 10000,
                ]);
                $this->fail('User non-admin seharusnya ditolak saat correctPayment.');
            } catch (AuthorizationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // Karyawan lain (bukan crew bertugas) tidak bisa melihat laporan ini
        $this->actingAs($this->otherCrew);
        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->assertDontSee('Informasi Ganti Rugi');
    }

    public function test_skenario_13_admin_dan_superadmin_koreksi_pembayaran_dengan_audit_log_dan_tanpa_hapus_permanen(): void
    {
        $service = app(SessionCompensationService::class);
        $report = $this->makeSharingProfitReport();

        $this->actingAs($this->admin);
        $service->saveAgreement($report, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 20,
            'agreed_compensation_amount' => 500000,
        ]);

        $payment = $service->recordPayment($report, $this->admin, [
            'amount' => 200000,
            'payment_date' => '2026-11-29',
            'payment_method_id' => $this->cashMethod->id,
            'paid_by' => 'Pak Joko',
            'notes' => 'Salah input metode',
        ]);

        // Superadmin corrects the payment
        $this->actingAs($this->superAdmin);
        $corrected = $service->correctPayment($payment, $this->superAdmin, [
            'amount' => 250000,
            'payment_date' => '2026-11-30',
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'PT Partner Jaya (Pak Joko)',
            'notes' => 'Dikoreksi sesuai mutasi transfer',
            'correction_reason' => 'Nominal transfer sebenarnya Rp250.000',
        ]);

        $this->assertSame(250000, $corrected->amount);
        $this->assertSame('Transfer', $corrected->payment_method_name);
        $this->assertSame($this->superAdmin->karyawan_id, $corrected->updated_by);

        // Audit log records before/after, admin, and timestamp
        $correctionLog = SessionReportCompensationAuditLog::where('payment_id', $payment->id)
            ->where('action', SessionReportCompensationAuditLog::ACTION_PAYMENT_CORRECTED)
            ->firstOrFail();

        $this->assertSame($this->superAdmin->karyawan_id, $correctionLog->user_id);
        $this->assertNotNull($correctionLog->created_at);
        $this->assertSame(200000, $correctionLog->old_data['amount']);
        $this->assertSame('Cash', $correctionLog->old_data['payment_method_name']);
        $this->assertSame(250000, $correctionLog->new_data['amount']);
        $this->assertSame('Transfer', $correctionLog->new_data['payment_method_name']);

        // Financial transaction updated to match corrected amount (no duplicate transaction!)
        $this->assertSame(1, FinancialTransaction::where('source_type', SessionCompensationFinancialService::SOURCE)->count());
        $this->assertSame(250000, $corrected->financialTransaction->amount);

        // Voiding keeps payment record & soft-deletes financial transaction; forceDelete is blocked
        $voided = $service->correctPayment($corrected, $this->superAdmin, [
            'status' => SessionReportCompensationPayment::STATUS_VOID,
            'void_reason' => 'Transaksi gagal kliring',
        ]);
        $this->assertTrue($voided->isVoid());
        $this->assertDatabaseHas('session_report_compensation_payments', ['id' => $voided->id, 'status' => 'void']);
        $this->assertSoftDeleted('financial_transactions', ['id' => $voided->financial_transaction_id]);

        $summaryAfterVoid = $service->evaluateReportPerformance($report->fresh());
        $this->assertSame(0, $summaryAfterVoid['total_paid']);
        $this->assertSame(500000, $summaryAfterVoid['remaining_amount']);
        $this->assertSame('Belum Dibayar', $summaryAfterVoid['payment_status_label']);

        $this->expectException(RuntimeException::class);
        $voided->forceDelete();
    }

    public function test_skenario_14_validasi_nominal_negatif_kelebihan_pembayaran_dan_anti_duplikasi(): void
    {
        $this->actingAs($this->admin);
        $service = app(SessionCompensationService::class);
        $report = $this->makeSharingProfitReport();

        $service->saveAgreement($report, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 20,
            'agreed_compensation_amount' => 500000,
        ]);

        // 1. Negative / zero / empty amount rejected
        foreach ([null, '', 0, -50000] as $badAmount) {
            try {
                $service->recordPayment($report, $this->admin, [
                    'amount' => $badAmount,
                    'payment_date' => '2026-11-30',
                    'payment_method_id' => $this->transferMethod->id,
                    'paid_by' => 'Pihak Kedua',
                ]);
                $this->fail('Nominal tidak valid seharusnya ditolak: ' . var_export($badAmount, true));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('amount', $e->errors());
            }
        }

        // 2. Duplicate submission with same idempotency_key blocked
        $token = 'dup-check-uuid-001';
        $service->recordPayment($report, $this->admin, [
            'amount' => 300000,
            'payment_date' => '2026-11-30',
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Pihak Kedua',
            'idempotency_key' => $token,
        ]);

        try {
            $service->recordPayment($report, $this->admin, [
                'amount' => 300000,
                'payment_date' => '2026-11-30',
                'payment_method_id' => $this->transferMethod->id,
                'paid_by' => 'Pihak Kedua',
                'idempotency_key' => $token,
            ]);
            $this->fail('Pengiriman ganda dengan idempotency_key yang sama harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('idempotency_key', $e->errors());
        }

        // 3. Overpayment exceeding remaining Rp200.000 blocked without special confirmation
        try {
            $service->recordPayment($report, $this->admin, [
                'amount' => 250000,
                'payment_date' => '2026-11-30',
                'payment_method_id' => $this->transferMethod->id,
                'paid_by' => 'Pihak Kedua',
                'confirm_overpayment' => false,
            ]);
            $this->fail('Pembayaran melebihi sisa kewajiban tanpa konfirmasi harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        // 4. Overpayment allowed with explicit confirmation
        $overpayment = $service->recordPayment($report, $this->admin, [
            'amount' => 250000,
            'payment_date' => '2026-11-30',
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Pihak Kedua',
            'confirm_overpayment' => true,
        ]);
        $this->assertSame(250000, $overpayment->amount);

        // 5. Re-syncing financial transaction does not create duplicates
        $financialService = app(SessionCompensationFinancialService::class);
        $financialService->syncPayment($overpayment, $this->admin);
        $financialService->syncPayment($overpayment, $this->admin);
        $this->assertSame(
            2,
            FinancialTransaction::where('source_type', SessionCompensationFinancialService::SOURCE)->count()
        );
    }

    public function test_skenario_15_ganti_rugi_terpisah_dari_omzet_operasional_qris_dan_sharing_profit(): void
    {
        MailNotification::fake();

        $this->actingAs($this->supervisor);
        $report = $this->makeSharingProfitReport([
            'report_date' => now()->toDateString(),
            'event_date' => now()->toDateString(),
            'event_note' => 'Event Sharing Profit Terpisah',
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
            'approved_by' => null,
            'approved_at' => null,
        ], sessionCount: 15, cashAmount: 300000, qrisAmount: 450000);

        app(PricingService::class)->recalculateReport($report);
        app(SessionWorkflowService::class)->approve($report, $this->supervisor);
        $report->refresh();

        $originalQris = $report->total_qris_amount;
        $originalCash = $report->total_cash_amount;
        $originalGrandTotal = $report->grand_total_amount;

        // ExpressEvent synced from operational report
        $expressEvent = ExpressEvent::where('event_name', 'Event Sharing Profit Terpisah')->first();
        if (! $expressEvent) {
            $expressEvent = app(ExpressEventSyncService::class)->syncSingleReport($report, $this->admin);
        }
        $this->assertNotNull($expressEvent);
        $originalEventRevenue = $expressEvent->effective_revenue;

        // Admin records compensation agreement and QRIS payment of Rp500.000
        $this->actingAs($this->admin);
        $qrisMethod = FinancialPaymentMethod::firstOrCreate(['name' => 'QRIS'], ['is_active' => true]);

        $compService = app(SessionCompensationService::class);
        $compService->saveAgreement($report, $this->admin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 25,
            'agreed_compensation_amount' => 500000,
        ]);
        $payment = $compService->recordPayment($report, $this->admin, [
            'amount' => 500000,
            'payment_date' => now()->toDateString(),
            'payment_method_id' => $qrisMethod->id,
            'paid_by' => 'Event Partner',
        ]);

        // 1. SessionReport operational totals (QRIS, Cash, Grand Total) MUST remain completely unchanged
        $report->refresh();
        $this->assertSame($originalQris, $report->total_qris_amount);
        $this->assertSame($originalCash, $report->total_cash_amount);
        $this->assertSame($originalGrandTotal, $report->grand_total_amount);

        // 2. ExpressEvent sharing profit allocation revenue MUST remain completely unchanged
        $expressEvent->refresh();
        $this->assertSame($originalEventRevenue, $expressEvent->effective_revenue);

        // 3. FinancialTransaction uses separate category 'Pendapatan Ganti Rugi' (NOT 'Pendapatan Booth')
        $compTrx = $payment->financialTransaction;
        $this->assertNotNull($compTrx);
        $this->assertSame(SessionCompensationFinancialService::CATEGORY_NAME, $compTrx->category?->name);
        $this->assertNull($compTrx->parent_category_id);
        $this->assertSame(SessionCompensationFinancialService::SOURCE, $compTrx->source_type);

        // 4. Dashboard, SessionOverviewWidget, and RekapPerbulanService boothIncome MUST NOT include ganti rugi!
        $this->assertSame(
            $originalGrandTotal,
            (int) FinancialTransaction::query()->boothIncome()->sum('amount')
        );

        $rekapService = app(RekapPerbulanService::class);
        $rekapData = $rekapService->getReportData((int) now()->year, (int) now()->month);
        $this->assertSame($originalGrandTotal, $rekapData['booth_table']['rows']['Express']['income']);

        $widget = new SessionOverviewWidget();
        $widget->filter = 'this_month';
        $widgetData = $widget->getViewData();
        $this->assertSame($originalGrandTotal, $widgetData['grandTotalRevenue']);
        $this->assertSame($originalQris, $widgetData['qrisRevenue']);
        $this->assertSame($originalCash, $widgetData['cashRevenue']);

        $dashboardMetrics = app(Dashboard::class)->getDashboardMetrics();
        $this->assertSame($originalGrandTotal, $dashboardMetrics['revenue']);
        $this->assertSame($originalQris, $dashboardMetrics['qris_revenue']);

        // 5. Laporan Laba Rugi separates Pendapatan Ganti Rugi from Express operational revenue
        $labaRugi = app(KeuanganService::class)->labaRugiReport(now()->startOfMonth(), now()->endOfMonth());
        $this->assertSame($originalGrandTotal, $labaRugi['pendapatan']['rows']['Express']);
        $this->assertSame(500000, $labaRugi['pendapatan']['rows']['Pendapatan Ganti Rugi']);
        $this->assertSame($originalGrandTotal + 500000, $labaRugi['pendapatan']['total']);
    }

    public function test_koreksi_pembayaran_dan_audit_log_melalui_livewire_ui(): void
    {
        $this->actingAs($this->superAdmin);
        $report = $this->makeSharingProfitReport();

        $service = app(SessionCompensationService::class);
        $service->saveAgreement($report, $this->superAdmin, [
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => 20,
            'agreed_compensation_amount' => 500000,
        ]);
        $payment = $service->recordPayment($report, $this->superAdmin, [
            'amount' => 200000,
            'payment_date' => '2026-11-28',
            'payment_method_id' => $this->cashMethod->id,
            'paid_by' => 'Panitia Event A',
            'notes' => 'Catatan awal',
        ]);

        Livewire::test(SessionReportCompensationPanel::class, ['reportId' => $report->id])
            ->call('openEditPayment', $payment->id)
            ->assertSet('editingPaymentId', $payment->id)
            ->fillForm([
                'amount' => 300000,
                'payment_date' => '2026-11-29',
                'payment_method_id' => $this->transferMethod->id,
                'paid_by' => 'Panitia Event A (Verified)',
                'notes' => 'Nominal disesuaikan sesuai bukti transfer',
                'correction_reason' => 'Revisi nominal termin 1',
            ], 'paymentForm')
            ->call('savePayment')
            ->assertHasNoFormErrors([], 'paymentForm')
            ->assertSee('Sebagian Dibayar')
            ->assertSee('Panitia Event A (Verified)')
            ->assertSee('Rp 300.000')
            ->call('toggleAuditLogs')
            ->assertSee('Audit Log Perubahan Ganti Rugi')
            ->assertSee('Pembayaran Dikoreksi')
            ->assertSee('Revisi nominal termin 1');

        $this->assertSame(300000, $payment->fresh()->amount);
    }
}
