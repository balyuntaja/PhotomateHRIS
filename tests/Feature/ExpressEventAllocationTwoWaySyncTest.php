<?php

namespace Tests\Feature;

use App\Filament\Resources\ExpressEventResource\Pages\EditExpressEvent;
use App\Filament\Resources\ExpressEventResource\Pages\ViewExpressEvent;
use App\Filament\Resources\SessionHistoryResource\Pages\ListSessionHistories;
use App\Models\ApprovalLog;
use App\Models\Cabang;
use App\Models\ExpressEvent;
use App\Models\ExpressEventAuditLog;
use App\Models\ExpressEventRecap;
use App\Models\ExpressEventRecapAllocation;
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
use App\Services\ExpressEventAllocationService;
use App\Services\ExpressEventHppService;
use App\Services\ExpressEventSyncService;
use App\Services\InventoryService;
use App\Services\SessionReportFinancialService;
use App\Services\SessionReportInventoryService;
use App\Services\SessionWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ExpressEventAllocationTwoWaySyncTest extends TestCase
{
    use RefreshDatabase;

    protected Perusahaan $perusahaan;

    protected Cabang $expressCanonical;

    protected Cabang $expressSharingProfit;

    protected Cabang $expressSelfRun;

    protected Role $adminRole;

    protected Role $superAdminRole;

    protected Role $financeRole;

    protected Role $supervisorRole;

    protected Role $crewRole;

    protected Karyawan $admin;

    protected Karyawan $superAdmin;

    protected Karyawan $managerFinance;

    protected Karyawan $supervisor;

    protected Karyawan $crew;

    protected InventoryItem $photoPaper;

    protected SessionWorkflowService $workflowService;

    protected ExpressEventAllocationService $allocationService;

    protected ExpressEventSyncService $syncService;

    protected ExpressEventHppService $hppService;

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
        $this->expressSharingProfit = $this->makeBranch('C0008', 'Express Sharing Profit');
        $this->expressSelfRun = $this->makeBranch('C0009', 'Express Self Run');

        // Seed akun & kategori keuangan untuk Express Sharing Profit
        FinancialAccount::firstOrCreate(
            ['name' => 'Photomate Express'],
            ['is_active' => true, 'sort_order' => 1]
        );
        $parentIncome = FinancialParentCategory::firstOrCreate(
            ['name' => FinancialParentCategory::NAME_INCOME],
            ['is_active' => true]
        );
        FinancialCategory::firstOrCreate(
            ['name' => SessionReportFinancialService::CATEGORY_NAME, 'transaction_type' => FinancialCategory::TYPE_INCOME],
            ['parent_category_id' => $parentIncome->id, 'is_active' => true]
        );

        $this->adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $this->superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R09']);
        $this->financeRole = Role::firstOrCreate(['name' => 'Manager Finance', 'guard_name' => 'web'], ['role_id' => 'R03']);
        $this->supervisorRole = Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web'], ['role_id' => 'R08']);
        $this->crewRole = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);

        $expressPermissions = [
            'view_express_events',
            'create_express_events',
            'update_express_events',
            'delete_express_events',
            'allocate_express_recaps',
            'manage_express_hpp',
            'confirm_express_hpp',
            'view_session_histories',
            'view_session_reports',
        ];

        foreach ($expressPermissions as $idx => $permName) {
            $perm = Permission::firstOrCreate(
                ['name' => $permName, 'guard_name' => 'web'],
                ['permission_id' => sprintf('PEXP%03d', $idx + 1)]
            );
            $this->adminRole->givePermissionTo($perm);
            $this->financeRole->givePermissionTo($perm);
        }

        $this->admin = $this->makeUser('AD001', 'Admin Express', $this->adminRole, 'admin@photomate.id', '9200000000000001');
        $this->superAdmin = $this->makeUser('SA001', 'Super Admin Express', $this->superAdminRole, 'sa@photomate.id', '9200000000000002');
        $this->managerFinance = $this->makeUser('FN001', 'Manager Finance', $this->financeRole, 'finance@photomate.id', '9200000000000003');
        $this->supervisor = $this->makeUser('SP001', 'Supervisor Booth', $this->supervisorRole, 'spv@photomate.id', '9200000000000004');
        $this->crew = $this->makeUser('CR001', 'Crew Express', $this->crewRole, 'crew@photomate.id', '9200000000000005');

        $this->actingAs($this->admin);

        $this->photoPaper = InventoryItem::create([
            'kode_barang' => 'KRT-FOTO-EXP',
            'nama_barang' => 'Kertas Foto',
            'kategori' => 'Kertas Foto',
            'satuan' => 'lembar',
            'min_stok_default' => 50,
            'is_active' => true,
        ]);

        app(InventoryService::class)->registerBranchStock($this->photoPaper, $this->expressCanonical->cabang_id, 500, 50);
        InventoryTransaction::query()->delete();

        $this->workflowService = app(SessionWorkflowService::class);
        $this->allocationService = app(ExpressEventAllocationService::class);
        $this->syncService = app(ExpressEventSyncService::class);
        $this->hppService = app(ExpressEventHppService::class);
    }

    public function test_scenarios_1_to_7_admin_two_way_correction_updates_hpp_rekap_inventory_and_audits_without_duplicating_finance(): void
    {
        $this->travelTo('2026-11-24 14:00:00');
        $this->actingAs($this->supervisor);

        // Siapkan rekap Express Sharing Profit SR-20261124-002:
        // 17 sesi (transaksi), 33 lembar (16x 2-lembar + 1x 1-lembar), Cash Rp 300.000 + QRIS Rp 450.000 = Rp 750.000
        $report = $this->createApprovedSharingProfitReport(
            reportNumber: 'SR-20261124-002',
            eventName: 'Festival Kampus Expo',
            date: '2026-11-24',
            sessions: 17,
            sheets: 33,
        );

        // Cek kondisi awal pasca approval:
        // - Stok berkurang 33 -> sisa 467 lembar
        // - Transaksi keuangan = 1 buah senilai Rp 750.000
        $this->assertSame(467, $this->expressPaperStock());
        $finQuery = FinancialTransaction::query()
            ->where('source_type', SessionReportFinancialService::SOURCE)
            ->where('source_id', (string) $report->id);
        $this->assertSame(1, (clone $finQuery)->count());
        $this->assertSame(750000.0, (float) (clone $finQuery)->firstOrFail()->amount);

        $event = ExpressEvent::where('event_name', 'Festival Kampus Expo')->firstOrFail();
        $this->hppService->updateRate($event, 5000, $this->superAdmin);
        $this->hppService->confirmHpp($event->fresh(), $this->superAdmin);

        $event->refresh();
        $this->assertSame(17, $event->total_allocated_sessions);
        $this->assertSame(33, $event->total_allocated_sheets);
        $this->assertSame(165000, $event->calculated_hpp);
        $this->assertSame(585000, $event->gross_profit);
        $this->assertSame(ExpressEvent::RECON_FULLY_ALLOCATED, $event->reconciliation_status);

        // SKENARIO 1, 2, 3: Admin membuka Edit Event Express dan mengubah 17->19 sesi & 33->35 lembar
        $this->actingAs($this->admin);
        $reason = 'Koreksi aktual crew booth: terdapat 2 sesi tambahan & 2 lembar cetak ulang';

        $editTest = Livewire::test(EditExpressEvent::class, ['record' => $event->id])->assertSuccessful();
        $firstKey = array_key_first($editTest->get('data.allocations_data'));
        $this->assertNotNull($firstKey);

        $editTest
            ->set("data.allocations_data.{$firstKey}.allocated_sessions", 19)
            ->set("data.allocations_data.{$firstKey}.allocated_sheets", 35)
            ->set('data.correction_reason', $reason)
            ->call('save')
            ->assertHasNoFormErrors();

        // SKENARIO 1 & 5: Alokasi event, Total HPP (35 * 5.000 = 175.000), Laba Kotor, latestHpp & integritas tersinkron
        $event->refresh();
        $this->assertSame(19, $event->total_allocated_sessions);
        $this->assertSame(35, $event->total_allocated_sheets);
        $this->assertSame(750000, $event->total_allocated_revenue);
        $this->assertSame(175000, $event->calculated_hpp);
        $this->assertSame(575000, $event->gross_profit);
        $this->assertSame(ExpressEvent::RECON_FULLY_ALLOCATED, $event->reconciliation_status);
        $this->assertNotNull($event->latestHpp);
        $this->assertSame(19, (int) $event->latestHpp->total_sessions);
        $this->assertSame(35, (int) $event->latestHpp->total_sheets);
        $this->assertSame(175000, (int) $event->latestHpp->total_hpp);
        $this->assertSame(575000, (int) $event->latestHpp->gross_profit);
        $this->assertTrue($this->allocationService->checkReconciliationIntegrity($event));

        // Konfirmasi HPP ulang harus berhasil tanpa error rekonsiliasi
        $v2Snapshot = $this->hppService->confirmHpp($event->fresh(), $this->admin);
        $this->assertSame(2, (int) $v2Snapshot->version);
        $this->assertSame(35, (int) $v2Snapshot->total_sheets);
        $this->assertSame(175000, (int) $v2Snapshot->total_hpp);

        // SKENARIO 2 & 3: Data SessionReport sumber ikut terbarui dua arah dan tampil di Riwayat & Detail Rekap Sesi
        $report->refresh();
        $this->assertSame(19, (int) $report->total_transactions);
        $this->assertSame(35, (int) $report->total_sessions);
        $this->assertSame(19, $report->totalSessionCount());
        $this->assertSame(35, $report->totalSheetCount());

        Livewire::test(ListSessionHistories::class)
            ->assertSuccessful()
            ->assertSee('SR-20261124-002')
            ->assertSee('19 sesi')
            ->assertSee('35 lembar');

        $detailHtml = view('filament.resources.session-reports.review-modal', [
            'record' => $report->fresh(['approvalLogs.user', 'cabang', 'crews', 'submitter', 'approver']),
        ])->render();
        $this->assertStringContainsString('35', $detailHtml);
        $this->assertStringContainsString('19', $detailHtml);
        $this->assertStringContainsString('Koreksi dari Manajemen HPP', $detailHtml);
        $this->assertStringContainsString(e($reason), $detailHtml);

        Livewire::test(ViewExpressEvent::class, ['record' => $event->id])
            ->assertSuccessful()
            ->assertSee('19')
            ->assertSee('35')
            ->assertSee('ALLOCATION_CORRECTED');

        // SKENARIO 4: Keuangan tetap utuh tanpa transaksi ganda dan tanpa mengubah nominal Rp 750.000
        $this->assertSame(360000, (int) $report->total_cash_amount);
        $this->assertSame(390000, (int) $report->total_qris_amount);
        $this->assertSame(750000, (int) $report->grand_total_amount);
        $this->assertSame(1, (clone $finQuery)->count());
        $this->assertSame(750000.0, (float) (clone $finQuery)->firstOrFail()->amount);

        // SKENARIO 6: Inventory menyesuaikan SELISIH (+2 lembar OUT), stok akhir 500 - 35 = 465
        $this->assertSame(465, $this->expressPaperStock());
        $invTxs = InventoryTransaction::where('session_report_id', $report->id)->orderBy('id')->get();
        $this->assertCount(2, $invTxs);
        $this->assertSame(InventoryTransaction::TYPE_OUT, $invTxs[0]->jenis_transaksi);
        $this->assertSame(33, (int) $invTxs[0]->jumlah);
        $this->assertSame(InventoryTransaction::TYPE_OUT, $invTxs[1]->jenis_transaksi);
        $this->assertSame(2, (int) $invTxs[1]->jumlah);
        $this->assertSame(467, (int) $invTxs[1]->stok_sebelum);
        $this->assertSame(465, (int) $invTxs[1]->stok_sesudah);
        $this->assertSame(35, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));

        // Uji penurunan lembar dari 35 -> 30: stok harus bertambah kembali +5 (465 -> 470) lewat TYPE_IN
        $secondEdit = Livewire::test(EditExpressEvent::class, ['record' => $event->fresh()->id]);
        $secondKey = array_key_first($secondEdit->get('data.allocations_data'));
        $secondEdit
            ->set("data.allocations_data.{$secondKey}.allocated_sessions", 18)
            ->set("data.allocations_data.{$secondKey}.allocated_sheets", 30)
            ->set('data.correction_reason', 'Revisi ulang: 5 lembar ternyata gagal cetak tes mesin')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(470, $this->expressPaperStock());
        $lastTx = InventoryTransaction::where('session_report_id', $report->id)->latest('id')->firstOrFail();
        $this->assertSame(InventoryTransaction::TYPE_IN, $lastTx->jenis_transaksi);
        $this->assertSame(5, (int) $lastTx->jumlah);
        $this->assertSame(30, app(SessionReportInventoryService::class)->getNetDeductedSheets($report->fresh()));

        // SKENARIO 7: Audit log ExpressEventAuditLog dan ApprovalLog mencatat nilai before/after, user, timestamp, dan alasan
        $auditLog = ExpressEventAuditLog::query()
            ->where('express_event_id', $event->id)
            ->where('action', 'ALLOCATION_CORRECTED')
            ->orderBy('id')
            ->firstOrFail();

        $this->assertSame($this->admin->karyawan_id, $auditLog->user_id);
        $this->assertNotNull($auditLog->created_at);
        $this->assertSame(17, $auditLog->old_data['corrections'][0]['before']['report_sessions']);
        $this->assertSame(33, $auditLog->old_data['corrections'][0]['before']['report_sheets']);
        $this->assertSame(19, $auditLog->new_data['corrections'][0]['after']['report_sessions']);
        $this->assertSame(35, $auditLog->new_data['corrections'][0]['after']['report_sheets']);
        $this->assertSame($reason, $auditLog->new_data['reason']);
        $this->assertSame($this->admin->nama_lengkap, $auditLog->new_data['corrected_by_name']);

        $approvalLog = ApprovalLog::query()
            ->where('session_report_id', $report->id)
            ->where('action', 'ALLOCATION_CORRECTED')
            ->orderBy('id')
            ->firstOrFail();

        $this->assertSame($this->admin->karyawan_id, $approvalLog->user_id);
        $this->assertSame('Koreksi dari Manajemen HPP', $approvalLog->action_label);
        $this->assertNotNull($approvalLog->created_at);
        $this->assertStringContainsString('17 -> 19', $approvalLog->note);
        $this->assertStringContainsString('33 -> 35', $approvalLog->note);
        $this->assertStringContainsString($reason, $approvalLog->note);
        $this->assertStringContainsString($this->admin->nama_lengkap, $approvalLog->note);
    }

    public function test_super_admin_can_correct_manual_branch_allocation_and_syncs_wedding_columns(): void
    {
        $this->travelTo('2026-11-25 10:00:00');
        $this->actingAs($this->supervisor);

        $report = SessionReport::create([
            'report_number' => 'SR-SELFRUN-20261125-001',
            'cabang_id' => $this->expressSelfRun->cabang_id,
            'report_date' => '2026-11-25',
            'event_note' => 'Corporate Gathering Astra',
            'event_date' => '2026-11-25',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'wedding_total_sessions' => 25,
            'wedding_total_sheets' => 40,
            'total_transactions' => 25,
            'total_sessions' => 40,
            'grand_total_amount' => 0,
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);
        $this->workflowService->approve($report, $this->supervisor);

        $event = ExpressEvent::where('event_name', 'Corporate Gathering Astra')->firstOrFail();
        $this->hppService->updateRate($event, 4000, $this->superAdmin);

        $this->actingAs($this->superAdmin);
        $this->assertSame(460, $this->expressPaperStock());

        $editTest = Livewire::test(EditExpressEvent::class, ['record' => $event->id]);
        $firstKey = array_key_first($editTest->get('data.allocations_data'));

        $editTest
            ->set("data.allocations_data.{$firstKey}.allocated_sessions", 28)
            ->set("data.allocations_data.{$firstKey}.allocated_sheets", 46)
            ->set('data.correction_reason', 'Tambahan sesi dari panitia corporate')
            ->call('save')
            ->assertHasNoFormErrors();

        $report->refresh();
        $this->assertSame(28, (int) $report->wedding_total_sessions);
        $this->assertSame(46, (int) $report->wedding_total_sheets);
        $this->assertSame(28, (int) $report->total_transactions);
        $this->assertSame(46, (int) $report->total_sessions);
        $this->assertSame(454, $this->expressPaperStock());
        $this->assertSame(184000, $event->fresh()->calculated_hpp);
    }

    public function test_non_admin_cannot_correct_source_session_or_sheet_allocations(): void
    {
        $this->travelTo('2026-11-24 14:00:00');
        $this->actingAs($this->supervisor);

        $report = $this->createApprovedSharingProfitReport('SR-20261124-AUTH', 'Event Auth Test', '2026-11-24', 17, 33);
        $event = ExpressEvent::where('event_name', 'Event Auth Test')->firstOrFail();

        // Uji via Livewire EditExpressEvent oleh Manager Finance (bukan Admin/Super Admin)
        $this->actingAs($this->managerFinance);

        $editTest = Livewire::test(EditExpressEvent::class, ['record' => $event->id]);
        $firstKey = array_key_first($editTest->get('data.allocations_data'));

        $editTest
            ->set("data.allocations_data.{$firstKey}.allocated_sessions", 19)
            ->set("data.allocations_data.{$firstKey}.allocated_sheets", 35)
            ->set('data.correction_reason', 'Coba ubah oleh finance')
            ->call('save')
            ->assertNotified('Akses Ditolak');

        $report->refresh();
        $this->assertSame(17, (int) $report->total_transactions);
        $this->assertSame(33, (int) $report->total_sessions);
        $this->assertSame(17, $event->fresh()->total_allocated_sessions);
        $this->assertSame(467, $this->expressPaperStock());

        // Uji pemanggilan langsung ke service juga melempar AuthorizationException
        $this->expectException(AuthorizationException::class);
        $this->allocationService->syncAllocations($event, [[
            'session_report_id' => $report->id,
            'allocated_sessions' => 19,
            'allocated_sheets' => 35,
            'allocated_revenue' => 750000,
        ]], $this->managerFinance, 'Alasan test finance');
    }

    public function test_correction_requires_mandatory_reason_while_notes_only_edit_does_not(): void
    {
        $this->travelTo('2026-11-24 14:00:00');
        $this->actingAs($this->supervisor);

        $report = $this->createApprovedSharingProfitReport('SR-20261124-RSN', 'Event Reason Test', '2026-11-24', 17, 33);
        $event = ExpressEvent::where('event_name', 'Event Reason Test')->firstOrFail();

        $this->actingAs($this->admin);

        // Mengubah keterangan saja TIDAK wajib mengisi correction_reason
        $editTest = Livewire::test(EditExpressEvent::class, ['record' => $event->id]);
        $firstKey = array_key_first($editTest->get('data.allocations_data'));

        $editTest
            ->set("data.allocations_data.{$firstKey}.notes", 'Catatan aman tanpa koreksi sesi')
            ->call('save')
            ->assertHasNoFormErrors();

        // Mengubah sesi tanpa alasan koreksi wajib ditolak
        $editTestMissingReason = Livewire::test(EditExpressEvent::class, ['record' => $event->id]);
        $secondKey = array_key_first($editTestMissingReason->get('data.allocations_data'));
        $editTestMissingReason
            ->set("data.allocations_data.{$secondKey}.allocated_sessions", 19)
            ->set('data.correction_reason', '')
            ->call('save')
            ->assertHasFormErrors(['correction_reason']);

        // Service juga wajib menolak jika reason kosong
        $this->expectException(ValidationException::class);
        $this->allocationService->syncAllocations($event, [[
            'session_report_id' => $report->id,
            'allocated_sessions' => 19,
            'allocated_sheets' => 33,
            'allocated_revenue' => 750000,
        ]], $this->admin, '  ');
    }

    public function test_new_unlinked_recap_allocation_still_blocks_exceeding_source_totals(): void
    {
        $this->travelTo('2026-11-24 14:00:00');
        $this->actingAs($this->supervisor);

        $report = $this->createApprovedSharingProfitReport('SR-20261124-NEW', 'Event New Only', '2026-11-24', 10, 20);
        // Lepas auto-sync agar teruji sebagai penambahan alokasi baru (belum terhubung ke event target)
        ExpressEventRecap::where('session_report_id', $report->id)->delete();

        $event = ExpressEvent::create([
            'event_name' => 'Event New Only Manual',
            'start_date' => '2026-11-24',
            'end_date' => '2026-11-24',
            'created_by' => $this->admin->karyawan_id,
        ]);

        // Set event_note sesuai nama event target tanpa membuat ExpressEventRecap
        $report->allowAuthorizedApprovedMutation(true);
        $report->event_note = 'Event New Only Manual';
        $report->saveQuietly();
        $report->allowAuthorizedApprovedMutation(false);

        $this->actingAs($this->admin);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('melebihi sisa yang tersedia');

        $this->allocationService->syncAllocations($event, [[
            'session_report_id' => $report->id,
            'allocated_sessions' => 12,
            'allocated_sheets' => 20,
            'allocated_revenue' => (int) $report->grand_total_amount,
        ]], $this->admin, 'Tidak berlaku untuk penambahan baru');
    }

    public function test_transaction_rolls_back_atomically_when_inventory_sync_fails(): void
    {
        $this->travelTo('2026-11-24 14:00:00');
        $this->actingAs($this->supervisor);

        $report = $this->createApprovedSharingProfitReport('SR-20261124-RBK', 'Event Rollback Test', '2026-11-24', 17, 33);
        $event = ExpressEvent::where('event_name', 'Event Rollback Test')->firstOrFail();

        $inventoryMock = Mockery::mock(SessionReportInventoryService::class)->makePartial();
        $inventoryMock->shouldReceive('adjustExistingLinkedReportDelta')
            ->once()
            ->andThrow(new RuntimeException('Simulasi gagal sinkronisasi stok inventory'));
        $this->app->instance(SessionReportInventoryService::class, $inventoryMock);

        $this->actingAs($this->admin);

        try {
            $this->allocationService->syncAllocations($event, [[
                'session_report_id' => $report->id,
                'allocated_sessions' => 19,
                'allocated_sheets' => 35,
                'allocated_revenue' => (int) $report->grand_total_amount,
            ]], $this->admin, 'Uji rollback penuh saat inventory error');

            $this->fail('Seharusnya melempar RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulasi gagal sinkronisasi stok inventory', $e->getMessage());
        }

        // Seluruh perubahan pada SessionReport, Allocation, Stock, dan Audit Log wajib ter-rollback bersih!
        $report->refresh();
        $this->assertSame(17, (int) $report->total_transactions);
        $this->assertSame(33, (int) $report->total_sessions);
        $this->assertSame(467, $this->expressPaperStock());
        $this->assertSame(0, ApprovalLog::where('session_report_id', $report->id)->where('action', 'ALLOCATION_CORRECTED')->count());
        $this->assertSame(0, ExpressEventAuditLog::where('express_event_id', $event->id)->where('action', 'ALLOCATION_CORRECTED')->count());

        /** @var ExpressEventRecapAllocation $alloc */
        $alloc = $event->fresh()->allocations()->sole();
        $this->assertSame(17, (int) $alloc->allocated_sessions);
        $this->assertSame(33, (int) $alloc->allocated_sheets);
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

        return $user;
    }

    protected function createApprovedSharingProfitReport(
        string $reportNumber,
        string $eventName,
        string $date,
        int $sessions,
        int $sheets,
    ): SessionReport {
        $report = SessionReport::create([
            'report_number' => $reportNumber,
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'report_date' => $date,
            'event_note' => $eventName,
            'event_date' => $date,
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        // Bangun tepat $sessions transaksi agar PricingService & Inventory & Finance terbentuk nyata.
        // Selisih lembar tambahan (jika $sheets > $sessions) dibagi ke 2-lembar (Rp 45.000), sisanya 1-lembar (Rp 30.000).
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

    protected function expressPaperStock(): int
    {
        return (int) InventoryStock::where('inventory_item_id', $this->photoPaper->id)
            ->where('cabang_id', $this->expressCanonical->cabang_id)
            ->value('jumlah');
    }
}
