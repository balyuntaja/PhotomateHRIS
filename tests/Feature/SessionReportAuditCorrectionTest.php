<?php

namespace Tests\Feature;

use App\Filament\Resources\SessionHistoryResource\Pages\ListSessionHistories;
use App\Filament\Resources\SessionReportResource\Pages\ViewSessionReport;
use App\Filament\Widgets\SessionOverviewWidget;
use App\Livewire\SessionReportAuditCorrection;
use App\Models\ApprovalLog;
use App\Models\BoothHppAuditLog;
use App\Models\BoothSessionHpp;
use App\Models\Cabang;
use App\Models\ExpressEvent;
use App\Models\ExpressEventAuditLog;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialTransaction;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\InventoryTransaction;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\PricingSetting;
use App\Models\Role;
use App\Models\SessionReport;
use App\Models\SessionReportAuditCorrection as AuditCorrectionModel;
use App\Services\BoothHppService;
use App\Services\InventoryService;
use App\Services\RekapPerbulanService;
use App\Services\SessionAuditCorrectionService;
use App\Services\SessionReportFinancialService;
use App\Services\SessionReportInventoryService;
use App\Services\SessionWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SessionReportAuditCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected Perusahaan $perusahaan;

    protected Cabang $expressCanonical;

    protected Cabang $expressSharingProfit;

    protected Cabang $expressSelfRun;

    protected Cabang $expressSewa;

    protected Cabang $janusCabang;

    protected Cabang $golioCabang;

    protected Role $superAdminRole;

    protected Role $adminRole;

    protected Role $supervisorRole;

    protected Role $crewRole;

    protected Karyawan $superAdmin;

    protected Karyawan $admin;

    protected Karyawan $supervisor;

    protected Karyawan $crew;

    protected InventoryItem $photoPaper;

    protected SessionWorkflowService $workflowService;

    protected SessionAuditCorrectionService $auditService;

    protected BoothHppService $boothHppService;

    protected RekapPerbulanService $rekapPerbulanService;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        PricingSetting::firstOrCreate(
            ['is_active' => true],
            [
                'name' => 'Standard Pricing',
                'base_price' => 30000,
                'additional_session_price' => 15000,
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ],
        );

        $this->perusahaan = Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);

        $this->expressCanonical = $this->makeBranch('C0003', 'Photomate Express');
        $this->janusCabang = $this->makeBranch('C0004', 'Newspaper Janus');
        $this->expressSewa = $this->makeBranch('C0005', 'Express Sewa');
        $this->golioCabang = $this->makeBranch('C0006', 'Golio');
        $this->expressSharingProfit = $this->makeBranch('C0008', 'Express Sharing Profit');
        $this->expressSelfRun = $this->makeBranch('C0009', 'Express Self Run');

        foreach (['Photomate Express', 'Janus', 'Golio'] as $idx => $accName) {
            FinancialAccount::firstOrCreate(
                ['name' => $accName],
                ['is_active' => true, 'sort_order' => $idx + 1]
            );
        }

        $parentIncome = FinancialParentCategory::firstOrCreate(
            ['name' => FinancialParentCategory::NAME_INCOME],
            ['is_active' => true]
        );
        FinancialCategory::firstOrCreate(
            ['name' => SessionReportFinancialService::CATEGORY_NAME, 'transaction_type' => FinancialCategory::TYPE_INCOME],
            ['parent_category_id' => $parentIncome->id, 'is_active' => true]
        );

        $this->superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R09']);
        $this->adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $this->supervisorRole = Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web'], ['role_id' => 'R08']);
        $this->crewRole = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);

        $auditPerm = Permission::firstOrCreate([
            'name' => 'correct_session_report_audit',
            'guard_name' => 'web',
        ]);
        $this->superAdminRole->givePermissionTo($auditPerm);

        $viewPerm = Permission::firstOrCreate([
            'name' => 'view_session_reports',
            'guard_name' => 'web',
        ]);
        $this->adminRole->givePermissionTo($viewPerm);
        $this->supervisorRole->givePermissionTo($viewPerm);
        $this->crewRole->givePermissionTo($viewPerm);

        $this->superAdmin = $this->makeUser('SA001', 'Super Admin Utama', $this->superAdminRole, 'sa@photomate.id', '9300000000000001');
        $this->admin = $this->makeUser('AD001', 'Admin Operasional', $this->adminRole, 'admin@photomate.id', '9300000000000002');
        $this->supervisor = $this->makeUser('SP001', 'Supervisor Booth', $this->supervisorRole, 'spv@photomate.id', '9300000000000003');
        $this->crew = $this->makeUser('CR001', 'Crew Lapangan', $this->crewRole, 'crew@photomate.id', '9300000000000004');

        $this->actingAs($this->superAdmin);

        $this->photoPaper = InventoryItem::create([
            'kode_barang' => 'KRT-FOTO-01',
            'nama_barang' => 'Kertas Foto',
            'kategori' => 'Kertas Foto',
            'satuan' => 'lembar',
            'min_stok_default' => 50,
            'is_active' => true,
        ]);

        $inventoryService = app(InventoryService::class);
        $inventoryService->registerBranchStock($this->photoPaper, $this->expressCanonical->cabang_id, 500, 50);
        $inventoryService->registerBranchStock($this->photoPaper, $this->janusCabang->cabang_id, 300, 50);
        $inventoryService->registerBranchStock($this->photoPaper, $this->golioCabang->cabang_id, 200, 50);
        InventoryTransaction::query()->delete();

        $this->workflowService = app(SessionWorkflowService::class);
        $this->auditService = app(SessionAuditCorrectionService::class);
        $this->boothHppService = app(BoothHppService::class);
        $this->rekapPerbulanService = app(RekapPerbulanService::class);
    }

    public function test_role_authorization_permits_admin_and_super_admin_and_blocks_supervisor_and_crew(): void
    {
        $this->travelTo('2026-11-28 10:00:00');
        $report = $this->createApprovedManualExpressReport(
            cabang: $this->expressSelfRun,
            reportNumber: 'SR-AUTH-001',
            date: '2026-11-28',
            sessions: 10,
            sheets: 12,
            eventName: 'Audit Auth Expo',
        );

        // User Admin R01 murni (tanpa Spatie model_has_roles) juga harus diizinkan seperti pola production
        $adminR01Only = Karyawan::create([
            'karyawan_id' => 'AD002',
            'role_id' => $this->adminRole->role_id,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'cabang_id' => $this->expressCanonical->cabang_id,
            'nama_lengkap' => 'Admin R01 Tanpa Spatie',
            'nik' => '9300000000000099',
            'email' => 'admin-r01@photomate.id',
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1995-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
            'status_akun' => 'Aktif',
        ]);

        // Super Admin dan Admin: diizinkan penuh dan melihat tombol Edit Koreksi Audit
        foreach ([$this->superAdmin, $this->admin, $adminR01Only] as $authorizedUser) {
            $this->actingAs($authorizedUser);
            $this->assertTrue(Gate::allows('correctAuditTotals', $report));

            Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
                ->assertSuccessful()
                ->assertSee('Edit Koreksi Audit');

            Livewire::test(ListSessionHistories::class)
                ->assertSuccessful()
                ->assertTableActionVisible('edit_koreksi_audit', $report)
                ->assertTableActionVisible('detail', $report);
        }

        // Admin R01 harus dapat menyimpan koreksi audit langsung lewat UI History
        $this->actingAs($this->admin);
        Livewire::test(ListSessionHistories::class)
            ->callTableAction('edit_koreksi_audit', $report, [
                'new_total_sessions' => 11,
                'new_total_sheets' => 13,
                'reason' => 'Koreksi oleh role Admin',
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $report->refresh();
        $this->assertSame(11, $report->totalSessionCount());
        $this->assertSame(13, $report->totalSheetCount());
        $this->assertSame(1, AuditCorrectionModel::count());

        // Supervisor dan Karyawan: dapat melihat detail, tetapi DILARANG koreksi di UI & backend
        foreach ([$this->supervisor, $this->crew] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser);

            $this->assertFalse(Gate::allows('correctAuditTotals', $report));

            Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
                ->assertSuccessful()
                ->assertDontSee('Edit Koreksi Audit')
                ->call('openEdit')
                ->assertSet('isEditing', false)
                ->assertNotified('Akses ditolak');

            Livewire::test(ListSessionHistories::class)
                ->assertSuccessful()
                ->assertTableActionHidden('edit_koreksi_audit', $report)
                ->assertTableActionVisible('detail', $report);

            try {
                $this->auditService->correctTotals($report, $unauthorizedUser, 12, 14, 'Percobaan tidak sah');
                $this->fail('Seharusnya melempar AuthorizationException untuk role ' . $unauthorizedUser->role?->name);
            } catch (AuthorizationException $e) {
                $this->assertStringContainsString('Admin', $e->getMessage());
            }
        }

        // Data tetap di angka terakhir yang sah (11 sesi / 13 lembar)
        $report->refresh();
        $this->assertSame(11, $report->totalSessionCount());
        $this->assertSame(13, $report->totalSheetCount());
        $this->assertSame(1, AuditCorrectionModel::count());
    }

    public function test_independent_and_combined_corrections_higher_lower_zero_and_approved_preservation(): void
    {
        $this->travelTo('2026-11-30 16:00:00');

        // Data awal: 29 sesi, 35 lembar (cabang Express Self Run — koreksi agregat non-transaksi)
        $report = $this->createApprovedManualExpressReport(
            cabang: $this->expressSelfRun,
            reportNumber: 'SR-20261130-001',
            date: '2026-11-30',
            sessions: 29,
            sheets: 35,
        );

        $originalApprovedAt = $report->approved_at?->toDateTimeString();
        $originalApprover = $report->approved_by;
        $originalCash = (int) $report->total_cash_amount;
        $originalQris = (int) $report->total_qris_amount;
        $originalGrand = (int) $report->grand_total_amount;
        $originalApprovalLogCount = ApprovalLog::where('session_report_id', $report->id)->count();
        $initialFinTxCount = FinancialTransaction::where('source_id', 'like', $report->id . '%')->count();
        $initialFinTxAmount = (float) FinancialTransaction::where('source_id', 'like', $report->id . '%')->sum('amount');

        $this->assertSame(500 - 35, $this->branchStock($this->expressCanonical));

        $this->actingAs($this->superAdmin);

        // Skenario 1: Koreksi Sesi saja tanpa mengubah Lembar (29 -> 30 sesi, 35 lembar tetap)
        $this->auditService->correctTotals($report, $this->superAdmin, 30, 35, 'Audit sesi tambahan tanpa cetak ekstra');
        $report->refresh();
        $this->assertSame(30, $report->totalSessionCount());
        $this->assertSame(35, $report->totalSheetCount());
        // Inventory tidak membuat mutasi baru karena lembar tetap 35
        $this->assertSame(465, $this->branchStock($this->expressCanonical));
        $this->assertCount(1, InventoryTransaction::where('session_report_id', $report->id)->get());

        // Skenario 2: Koreksi Lembar saja tanpa mengubah Sesi (30 sesi tetap, 35 -> 37 lembar)
        $this->auditService->correctTotals($report, $this->superAdmin, 30, 37, 'Audit 2 lembar cetak ulang tidak tercatat');
        $report->refresh();
        $this->assertSame(30, $report->totalSessionCount());
        $this->assertSame(37, $report->totalSheetCount());
        // Inventory berkurang selisih +2 (465 -> 463) via delta OUT tanpa pengurangan penuh ulang
        $this->assertSame(463, $this->branchStock($this->expressCanonical));
        $this->assertSame(37, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));
        $invTxs = InventoryTransaction::where('session_report_id', $report->id)->orderBy('id')->get();
        $this->assertCount(2, $invTxs);
        $this->assertSame(InventoryTransaction::TYPE_OUT, $invTxs[1]->jenis_transaksi);
        $this->assertSame(2, (int) $invTxs[1]->jumlah);

        // Skenario 3 & 4 (nilai lebih besar sekaligus via Livewire Edit Koreksi Audit pada ListSessionHistories): 30 -> 34 sesi, 37 -> 42 lembar
        Livewire::test(ListSessionHistories::class)
            ->callTableAction('edit_koreksi_audit', $report, [
                'new_total_sessions' => 34,
                'new_total_sheets' => 42,
                'reason' => 'Audit gabungan akhir bulan: tambah 4 sesi & 5 lembar',
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $report->refresh();
        $this->assertSame(34, $report->totalSessionCount());
        $this->assertSame(42, $report->totalSheetCount());
        $this->assertSame(458, $this->branchStock($this->expressCanonical));

        // Skenario 5: Koreksi dengan nilai lebih kecil (42 -> 28 lembar, 34 -> 25 sesi) dan hingga 0 via detail Livewire
        Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
            ->call('openEdit')
            ->assertSet('isEditing', true)
            ->set('data.new_total_sessions', 25)
            ->set('data.new_total_sheets', 28)
            ->set('data.reason', 'Revisi audit: selisih hitung lebih 14 lembar & 9 sesi')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('isEditing', false);

        $report->refresh();
        $this->assertSame(25, $report->totalSessionCount());
        $this->assertSame(28, $report->totalSheetCount());
        $this->assertSame(500 - 28, $this->branchStock($this->expressCanonical));
        $lastTx = InventoryTransaction::where('session_report_id', $report->id)->latest('id')->firstOrFail();
        $this->assertSame(InventoryTransaction::TYPE_IN, $lastTx->jenis_transaksi);
        $this->assertSame(14, (int) $lastTx->jumlah);

        // Koreksi ke 0 (batas nonnegatif) harus mengembalikan seluruh sisa stok & tetap menyimpan 0 (tidak fallback ke transactions)
        $this->auditService->correctTotals($report, $this->superAdmin, 0, 0, 'Audit pembatalan jumlah fisik 0 sesi/lembar');
        $report->refresh();
        $this->assertSame(0, $report->totalSessionCount());
        $this->assertSame(0, $report->totalSheetCount());
        $this->assertSame(500, $this->branchStock($this->expressCanonical));
        $this->assertSame(0, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));

        // Skenario 6: Status Approved, approver, approval logs, tanggal, cabang, dan seluruh nominal keuangan tidak berubah!
        $this->assertSame(SessionReport::STATUS_APPROVED, $report->status);
        $this->assertSame($originalApprover, $report->approved_by);
        $this->assertSame($originalApprovedAt, $report->approved_at?->toDateTimeString());
        $this->assertSame('2026-11-30', $report->report_date?->toDateString());
        $this->assertSame($this->expressSelfRun->cabang_id, $report->cabang_id);
        $this->assertSame($originalCash, (int) $report->total_cash_amount);
        $this->assertSame($originalQris, (int) $report->total_qris_amount);
        $this->assertSame($originalGrand, (int) $report->grand_total_amount);
        $this->assertSame($originalApprovalLogCount, ApprovalLog::where('session_report_id', $report->id)->count());
        $this->assertSame($initialFinTxCount, FinancialTransaction::where('source_id', 'like', $report->id . '%')->count());
        $this->assertSame($initialFinTxAmount, (float) FinancialTransaction::where('source_id', 'like', $report->id . '%')->sum('amount'));

        // Skenario 10: Seluruh 5 histori koreksi audit tersimpan urut tanpa terhapus & tampil pada Detail Rekap Sesi
        $corrections = AuditCorrectionModel::where('session_report_id', $report->id)->orderBy('id')->get();
        $this->assertCount(5, $corrections);
        $this->assertSame([29, 30], [$corrections[0]->old_total_sessions, $corrections[0]->new_total_sessions]);
        $this->assertSame([35, 35], [$corrections[0]->old_total_sheets, $corrections[0]->new_total_sheets]);
        $this->assertSame([35, 37], [$corrections[1]->old_total_sheets, $corrections[1]->new_total_sheets]);
        $this->assertSame('Super Admin Utama', $corrections[0]->corrected_by_name);
        $this->assertSame('SR-20261130-001', $corrections[0]->report_number);
        $this->assertNotNull($corrections[0]->corrected_at);

        // Role non-Admin (Supervisor) tetap dapat melihat Riwayat Koreksi Audit pada Detail Rekap Sesi tanpa tombol edit
        $this->actingAs($this->supervisor);
        Livewire::test(ViewSessionReport::class, ['record' => $report->id])
            ->assertSuccessful()
            ->assertSee('Riwayat Koreksi Audit')
            ->assertSee('Audit sesi tambahan tanpa cetak ekstra')
            ->assertSee('Super Admin Utama')
            ->assertDontSee('Edit Koreksi Audit');
    }

    public function test_synchronizes_all_branches_to_hpp_dashboard_and_monthly_recap_without_duplication(): void
    {
        $this->travelTo('2026-11-29 15:00:00');

        // 1. Cabang Express Sharing Profit (otomatis terhubung ke ExpressEvent HPP)
        $expressSpReport = $this->createApprovedTransactionReport(
            cabang: $this->expressSharingProfit,
            reportNumber: 'SR-EXP-SP-29',
            date: '2026-11-29',
            sessions: 29,
            sheets: 35,
            eventName: 'Wedding Fair November',
        );

        $expressEvent = ExpressEvent::where('event_name', 'Wedding Fair November')->firstOrFail();
        $hppService = app(\App\Services\ExpressEventHppService::class);
        $hppService->updateRate($expressEvent, 5000, $this->superAdmin);
        $hppService->confirmHpp($expressEvent->fresh(), $this->superAdmin);

        // 2. Cabang Express Self Run (mode input manual wedding_total_sessions/sheets + invoice revenue)
        $selfRunReport = SessionReport::create([
            'report_number' => 'SR-SELF-29',
            'cabang_id' => $this->expressSelfRun->cabang_id,
            'report_date' => '2026-11-29',
            'event_note' => 'Brand Activation Mandiri',
            'event_date' => '2026-11-29',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'wedding_total_sessions' => 15,
            'wedding_total_sheets' => 25,
            'total_transactions' => 15,
            'total_sessions' => 25,
            'grand_total_amount' => 0,
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $selfRunReport->crews()->attach([$this->crew->karyawan_id]);
        $this->workflowService->approve($selfRunReport, $this->supervisor);
        $selfRunEvent = ExpressEvent::where('event_name', 'Brand Activation Mandiri')->firstOrFail();

        // 3. Cabang Express Sewa (mode input manual)
        $sewaReport = SessionReport::create([
            'report_number' => 'SR-SEWA-29',
            'cabang_id' => $this->expressSewa->cabang_id,
            'report_date' => '2026-11-29',
            'event_note' => 'Wisuda Kampus',
            'event_date' => '2026-11-29',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'wedding_total_sessions' => 40,
            'wedding_total_sheets' => 50,
            'total_transactions' => 40,
            'total_sessions' => 50,
            'grand_total_amount' => 0,
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $sewaReport->crews()->attach([$this->crew->karyawan_id]);
        $this->workflowService->approve($sewaReport, $this->supervisor);

        // 4. Cabang Golio (tidak otomatis potong stok manual, namun sync ke BoothSessionHpp)
        $golioReport = $this->createApprovedTransactionReport(
            cabang: $this->golioCabang,
            reportNumber: 'SR-GOLIO-29',
            date: '2026-11-29',
            sessions: 20,
            sheets: 22,
        );
        $this->boothHppService->setStandardRate(BoothSessionHpp::BOOTH_GOLIO, 3000, true, $this->superAdmin);
        $this->boothHppService->syncApprovedRecaps(BoothSessionHpp::BOOTH_GOLIO);
        $golioHpp = BoothSessionHpp::where('session_report_id', $golioReport->id)->firstOrFail();
        $this->assertSame(66000.0, (float) $golioHpp->total_hpp);

        // Lakukan Koreksi Audit oleh Super Admin pada Express Sharing Profit (29->30 sesi, 35->37 lembar),
        // Express Self Run (15->18 sesi, 25->29 lembar), Express Sewa (40->38 sesi, 50->47 lembar), dan Golio (20->21 sesi, 22->25 lembar)
        $this->actingAs($this->superAdmin);

        $this->auditService->correctTotals($expressSpReport, $this->superAdmin, 30, 37, 'Audit HPP Sharing Profit');
        $this->auditService->correctTotals($selfRunReport, $this->superAdmin, 18, 29, 'Audit HPP Self Run');
        $this->auditService->correctTotals($sewaReport, $this->superAdmin, 38, 47, 'Audit HPP Sewa');
        $this->auditService->correctTotals($golioReport, $this->superAdmin, 21, 25, 'Audit HPP Golio');

        // Verifikasi Skenario 7: ExpressEvent Sharing Profit tersinkron tanpa menggandakan relasi atau mengubah omzet
        $expressEvent->refresh();
        $this->assertSame(1, $expressEvent->recaps()->count());
        $this->assertSame(1, ExpressEvent::where('event_name', 'Wedding Fair November')->count());
        $this->assertSame(30, $expressEvent->total_allocated_sessions);
        $this->assertSame(37, $expressEvent->total_allocated_sheets);
        $this->assertSame(37 * 5000, $expressEvent->calculated_hpp);
        $this->assertSame(30, (int) $expressEvent->latestHpp->total_sessions);
        $this->assertSame(37, (int) $expressEvent->latestHpp->total_sheets);
        $this->assertSame(37 * 5000, (int) $expressEvent->latestHpp->total_hpp);
        $this->assertSame(ExpressEvent::RECON_FULLY_ALLOCATED, $expressEvent->reconciliation_status);
        $this->assertTrue(ExpressEventAuditLog::where('express_event_id', $expressEvent->id)->where('action', 'AUDIT_SYNCED')->exists());

        // Self Run manual fields & event terbarui
        $selfRunReport->refresh();
        $selfRunEvent->refresh();
        $this->assertSame(18, (int) $selfRunReport->wedding_total_sessions);
        $this->assertSame(29, (int) $selfRunReport->wedding_total_sheets);
        $this->assertSame(18, $selfRunEvent->total_allocated_sessions);
        $this->assertSame(29, $selfRunEvent->total_allocated_sheets);

        // Inventory Express total pemakaian: 37 + 29 + 47 = 113 -> 500 - 113 = 387
        $this->assertSame(500 - 113, $this->branchStock($this->expressCanonical));

        // Golio BoothSessionHpp tersinkron ke 21 sesi & 25 lembar (25 * 3.000 = Rp 75.000), tanpa membuat potongan stok otomatis di Golio
        $golioHpp->refresh();
        $this->assertSame(21, (int) $golioHpp->total_sessions);
        $this->assertSame(25, (int) $golioHpp->total_sheets);
        $this->assertSame(75000.0, (float) $golioHpp->total_hpp);
        $this->assertSame(200, $this->branchStock($this->golioCabang));
        $this->assertTrue(BoothHppAuditLog::where('booth_session_hpp_id', $golioHpp->id)->where('action', 'audit_synced')->exists());

        // Dashboard SessionOverviewWidget & RekapPerbulanService membaca angka hasil koreksi audit terbaru
        $monthlyStats = $this->rekapPerbulanService->getSessionStats(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30')
        );
        $this->assertSame(30 + 18 + 38, $monthlyStats[RekapPerbulanService::BOOTH_EXPRESS]['sesi']);
        $this->assertSame(37 + 29 + 47, $monthlyStats[RekapPerbulanService::BOOTH_EXPRESS]['lembar']);
        $this->assertSame(21, $monthlyStats[RekapPerbulanService::BOOTH_GOLIO]['sesi']);
        $this->assertSame(25, $monthlyStats[RekapPerbulanService::BOOTH_GOLIO]['lembar']);

        $overviewWidget = app(SessionOverviewWidget::class);
        $overviewWidget->filter = 'this_month';
        $overviewData = $overviewWidget->getViewData();
        $this->assertSame(30 + 18 + 38 + 21, $overviewData['totalSessions']);

        // Riwayat Rekap Sesi UI menampilkan nilai terbaru
        Livewire::test(ListSessionHistories::class)
            ->assertSee('30 sesi')
            ->assertSee('37 lembar')
            ->assertSee('21 sesi')
            ->assertSee('25 lembar');
    }

    public function test_validates_reason_and_nonnegative_integers_and_rolls_back_atomically_on_failure(): void
    {
        $this->travelTo('2026-11-28 11:00:00');
        $report = $this->createApprovedManualExpressReport(
            cabang: $this->expressSelfRun,
            reportNumber: 'SR-RBK-001',
            date: '2026-11-28',
            sessions: 12,
            sheets: 15,
            eventName: 'Event Rollback Audit',
        );

        $this->actingAs($this->superAdmin);

        // Validasi alasan kosong pada Livewire Edit Koreksi Audit modal
        Livewire::test(ListSessionHistories::class)
            ->callTableAction('edit_koreksi_audit', $report, [
                'new_total_sessions' => 14,
                'new_total_sheets' => 18,
                'reason' => '',
            ])
            ->assertHasTableActionErrors(['reason']);

        // Validasi nilai negatif pada service
        try {
            $this->auditService->correctTotals($report, $this->superAdmin, -1, 15, 'Alasan valid');
            $this->fail('Seharusnya menolak angka sesi negatif.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('new_total_sessions', $e->errors());
        }

        // Mock kegagalan pada sinkronisasi Inventory -> seluruh DB transaction harus rollback atomik
        $inventoryMock = Mockery::mock(SessionReportInventoryService::class)->makePartial();
        $inventoryMock->shouldReceive('adjustExistingLinkedReportDelta')
            ->once()
            ->andThrow(new RuntimeException('Simulasi gagal sinkronisasi stok audit'));
        $this->app->instance(SessionReportInventoryService::class, $inventoryMock);
        $this->app->forgetInstance(SessionAuditCorrectionService::class);
        $freshAuditService = app(SessionAuditCorrectionService::class);

        try {
            $freshAuditService->correctTotals($report, $this->superAdmin, 14, 18, 'Uji rollback atomik');
            $this->fail('Seharusnya melempar RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulasi gagal sinkronisasi stok audit', $e->getMessage());
        }

        $report->refresh();
        $this->assertSame(12, $report->totalSessionCount());
        $this->assertSame(15, $report->totalSheetCount());
        $this->assertFalse((bool) $report->has_audit_correction);
        $this->assertSame(500 - 15, $this->branchStock($this->expressCanonical));
        $this->assertSame(0, AuditCorrectionModel::where('session_report_id', $report->id)->count());

        $event = ExpressEvent::where('event_name', 'Event Rollback Audit')->firstOrFail();
        $this->assertSame(12, $event->total_allocated_sessions);
        $this->assertSame(15, $event->total_allocated_sheets);
    }

    public function test_edit_report_date_on_approved_janus_report_syncs_finance_inventory_booth_hpp_and_audit_trail(): void
    {
        $this->travelTo('2026-12-30 10:00:00');

        $report = $this->createApprovedTransactionReport(
            cabang: $this->janusCabang,
            reportNumber: 'SR-JANUS-DATE-01',
            date: '2026-12-29',
            sessions: 10,
            sheets: 10,
        );

        $this->boothHppService->setStandardRate(BoothSessionHpp::BOOTH_JANUS, 2500, true, $this->superAdmin);
        $this->boothHppService->syncApprovedRecaps(BoothSessionHpp::BOOTH_JANUS);
        $hpp = BoothSessionHpp::where('session_report_id', $report->id)->firstOrFail();
        $this->assertSame('2026-12-29', $hpp->report_date?->toDateString());

        $finTx = FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
            ->where('source_id', (string) $report->id)
            ->firstOrFail();
        $this->assertSame('2026-12-29', $finTx->transaction_date?->toDateString());
        $this->assertSame(12, (int) $finTx->period_month);

        $this->assertSame(300 - 10, $this->branchStock($this->janusCabang));
        $invTx = InventoryTransaction::where('session_report_id', $report->id)->sole();
        $this->assertSame('2026-12-29', $invTx->tanggal_transaksi?->toDateString());

        // Edit Tanggal Sesi via action tabel Edit Koreksi Audit di Riwayat Rekap Sesi (2026-12-29 -> 2026-11-30)
        $this->actingAs($this->admin);
        Livewire::test(ListSessionHistories::class)
            ->callTableAction('edit_koreksi_audit', $report, [
                'new_report_date' => '2026-11-30',
                'reason' => 'Crew salah pilih tanggal sesi saat input awal',
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $report->refresh();
        $finTx->refresh();
        $invTx->refresh();
        $hpp->refresh();

        $this->assertSame('2026-11-30', $report->report_date?->toDateString());
        $this->assertSame('SR-JANUS-DATE-01', $report->report_number);
        $this->assertSame(10, $report->totalSessionCount());
        $this->assertSame(10, $report->totalSheetCount());
        $this->assertSame(300000, (int) $report->grand_total_amount);
        $this->assertSame(0, (int) $report->bonus_amount);

        // Keuangan tersinkron tanpa duplikasi & periode bulan ikut berubah (Desember -> November)
        $this->assertSame(1, FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->count());
        $this->assertSame('2026-11-30', $finTx->transaction_date?->toDateString());
        $this->assertSame(2026, (int) $finTx->period_year);
        $this->assertSame(11, (int) $finTx->period_month);

        // Inventory tidak memotong ulang stok dan tanggal transaksi ikut diperbarui
        $this->assertSame(300 - 10, $this->branchStock($this->janusCabang));
        $this->assertSame(10, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));
        $this->assertSame('2026-11-30', $invTx->tanggal_transaksi?->toDateString());

        // Booth HPP ikut diperbarui tanggalnya
        $this->assertSame('2026-11-30', $hpp->report_date?->toDateString());

        // Audit correction log mencatat old_report_date & new_report_date dan tampil di Livewire View
        $audit = AuditCorrectionModel::where('session_report_id', $report->id)->sole();
        $this->assertSame('2026-12-29', $audit->old_report_date?->toDateString());
        $this->assertSame('2026-11-30', $audit->new_report_date?->toDateString());

        Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
            ->assertSee('Tanggal Sesi:')
            ->assertSee($audit->old_report_date->translatedFormat('d M Y'))
            ->assertSee($audit->new_report_date->translatedFormat('d M Y'));

        // Edit kembali via Livewire SessionReportAuditCorrection (Modal Detail / View) ke 2026-12-01
        Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
            ->call('openEdit')
            ->assertSet('isEditing', true)
            ->assertSet('data.new_report_date', fn ($value): bool => str_starts_with((string) $value, '2026-11-30'))
            ->set('data.new_report_date', '2026-12-01')
            ->set('data.reason', 'Penyesuaian ulang tanggal ke 1 Des 2026')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('isEditing', false)
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $this->assertSame('2026-12-01', $report->fresh()->report_date?->toDateString());
        $this->assertSame('2026-12-01', $finTx->fresh()->transaction_date?->toDateString());
        $this->assertSame(12, (int) $finTx->fresh()->period_month);
        $this->assertSame('2026-12-01', $invTx->fresh()->tanggal_transaksi?->toDateString());
        $this->assertSame('2026-12-01', $hpp->fresh()->report_date?->toDateString());
    }

    public function test_edit_report_date_crossing_inventory_cutoff_and_express_event_dates(): void
    {
        $this->travelTo('2026-12-30 10:00:00');

        // 1. Rekap approved Express sebelum cutoff (2026-11-05) tanpa event_date eksplisit -> tanpa potongan stok awal
        $expressReport = SessionReport::create([
            'report_number' => 'SR-EXP-CUTOFF-01',
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'report_date' => '2026-11-05',
            'event_note' => 'Event Salah Tanggal',
            'event_date' => null,
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $expressReport->crews()->attach([$this->crew->karyawan_id]);
        $expressReport->transactions()->create([
            'payment_method' => 'CASH',
            'session_count' => 8,
            'amount' => 180000,
        ]);
        $expressReport = $this->workflowService->approve($expressReport, $this->supervisor);

        $this->assertSame(500, $this->branchStock($this->expressCanonical));
        $this->assertSame(0, app(SessionReportInventoryService::class)->getNetDeductedSheets($expressReport));

        // Buat ExpressEvent terhubung manual pada tanggal salah
        $event = ExpressEvent::create([
            'event_name' => 'Event Salah Tanggal',
            'operational_type' => ExpressEvent::TYPE_SHARING_PROFIT,
            'start_date' => '2026-11-05',
            'end_date' => '2026-11-05',
            'reconciliation_status' => ExpressEvent::RECON_FULLY_ALLOCATED,
            'hpp_status' => ExpressEvent::HPP_PENDING,
        ]);
        $recap = $event->recaps()->create([
            'session_report_id' => $expressReport->id,
            'status' => \App\Models\ExpressEventRecap::STATUS_ACTIVE,
        ]);
        $recap->allocations()->create([
            'allocated_sessions' => 1,
            'allocated_sheets' => 8,
            'allocated_revenue' => 180000,
        ]);

        // Koreksi tanggal ke 2026-11-10 (>= cutoff 7 Nov 2026) -> stok otomatis terpotong 8 lembar & tanggal event ikut berubah
        $this->auditService->correctTotals(
            $expressReport,
            $this->superAdmin,
            1,
            8,
            'Pindah tanggal ke 10 Nov 2026',
            newReportDate: '2026-11-10',
        );

        $this->assertSame('2026-11-10', $expressReport->fresh()->report_date?->toDateString());
        $this->assertSame(500 - 8, $this->branchStock($this->expressCanonical));
        $this->assertSame(8, app(SessionReportInventoryService::class)->getNetDeductedSheets($expressReport));
        $this->assertSame('2026-11-10', $event->fresh()->start_date?->toDateString());
        $this->assertSame('2026-11-10', $event->fresh()->end_date?->toDateString());

        $finTx = FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
            ->whereIn('source_id', [(string) $expressReport->id, $expressReport->id . '-CASH'])
            ->firstOrFail();
        $this->assertSame('2026-11-10', $finTx->transaction_date?->toDateString());

        // Koreksi balik ke 2026-11-04 (< cutoff) -> stok otomatis dikembalikan (+8) & tanggal event ikut balik
        $this->auditService->correctTotals(
            $expressReport->fresh(),
            $this->superAdmin,
            1,
            8,
            'Kembalikan tanggal ke sebelum cutoff 4 Nov 2026',
            newReportDate: '2026-11-04',
        );

        $this->assertSame(500, $this->branchStock($this->expressCanonical));
        $this->assertSame(0, app(SessionReportInventoryService::class)->getNetDeductedSheets($expressReport));
        $this->assertSame('2026-11-04', $event->fresh()->start_date?->toDateString());
        $this->assertSame('2026-11-04', $finTx->fresh()->transaction_date?->toDateString());
    }

    public function test_edit_report_date_on_golio_does_not_duplicate_finance_and_validates_input(): void
    {
        $this->travelTo('2026-12-30 10:00:00');

        $golioReport = $this->createApprovedTransactionReport(
            cabang: $this->golioCabang,
            reportNumber: 'SR-GOLIO-DATE-01',
            date: '2026-12-20',
            sessions: 5,
            sheets: 5,
        );
        FinancialTransaction::query()->delete();

        $this->boothHppService->setStandardRate(BoothSessionHpp::BOOTH_GOLIO, 2000, true, $this->superAdmin);
        $this->boothHppService->syncApprovedRecaps(BoothSessionHpp::BOOTH_GOLIO);
        $golioHpp = BoothSessionHpp::where('session_report_id', $golioReport->id)->firstOrFail();

        $this->auditService->correctTotals(
            $golioReport,
            $this->superAdmin,
            5,
            5,
            'Koreksi tanggal rekap Golio',
            newReportDate: '2026-12-19',
        );

        $this->assertSame('2026-12-19', $golioReport->fresh()->report_date?->toDateString());
        $this->assertSame('2026-12-19', $golioHpp->fresh()->report_date?->toDateString());
        $this->assertSame(0, FinancialTransaction::count());

        // Tanggal tidak valid harus ditolak
        try {
            $this->auditService->correctTotals(
                $golioReport->fresh(),
                $this->superAdmin,
                5,
                5,
                'Tanggal invalid',
                newReportDate: 'bukan-tanggal',
            );
            $this->fail('Seharusnya melempar ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('new_report_date', $e->errors());
        }
    }

    protected function makeBranch(string $id, string $name): Cabang
    {
        return Cabang::create([
            'cabang_id' => $id,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nama_cabang' => $name,
        ]);
    }

    protected function makeUser(string $id, string $name, Role $role, string $email, string $nik): Karyawan
    {
        $user = Karyawan::create([
            'karyawan_id' => $id,
            'role_id' => $role->role_id,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'cabang_id' => $this->expressCanonical->cabang_id,
            'nama_lengkap' => $name,
            'nik' => $nik,
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1995-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
            'status_akun' => 'Aktif',
        ]);

        $user->assignRole($role);

        return $user->fresh();
    }

    protected function createApprovedTransactionReport(
        Cabang $cabang,
        string $reportNumber,
        string $date,
        int $sessions,
        int $sheets,
        ?string $eventName = null,
    ): SessionReport {
        $report = SessionReport::create([
            'report_number' => $reportNumber,
            'cabang_id' => $cabang->cabang_id,
            'report_date' => $date,
            'event_note' => $eventName,
            'event_date' => $eventName ? $date : null,
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        $extraSheets = max(0, $sheets - $sessions);
        for ($i = 0; $i < $sessions; $i++) {
            $isDouble = $i < $extraSheets;
            $method = $i < intdiv($sessions, 2) ? 'CASH' : 'QRIS';
            $report->transactions()->create([
                'payment_method' => $method,
                'session_count' => $isDouble ? 2 : 1,
                'amount' => $isDouble ? 45000 : 30000,
            ]);
        }

        return $this->workflowService->approve($report, $this->supervisor);
    }

    protected function createApprovedManualExpressReport(
        Cabang $cabang,
        string $reportNumber,
        string $date,
        int $sessions,
        int $sheets,
        ?string $eventName = null,
    ): SessionReport {
        $report = SessionReport::create([
            'report_number' => $reportNumber,
            'cabang_id' => $cabang->cabang_id,
            'report_date' => $date,
            'event_note' => $eventName,
            'event_date' => $eventName ? $date : null,
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'wedding_total_sessions' => $sessions,
            'wedding_total_sheets' => $sheets,
            'total_transactions' => $sessions,
            'total_sessions' => $sheets,
            'grand_total_amount' => 0,
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        return $this->workflowService->approve($report, $this->supervisor);
    }

    protected function branchStock(Cabang $cabang): int
    {
        return (int) InventoryStock::where('inventory_item_id', $this->photoPaper->id)
            ->where('cabang_id', $cabang->cabang_id)
            ->value('jumlah');
    }
}
