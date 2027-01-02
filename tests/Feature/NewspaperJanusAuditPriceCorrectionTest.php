<?php

namespace Tests\Feature;

use App\Filament\Pages\KeuanganReport;
use App\Filament\Resources\SessionHistoryResource\Pages\ListSessionHistories;
use App\Filament\Resources\SessionReportResource\Pages\ViewSessionReport;
use App\Livewire\SessionReportAuditCorrection;
use App\Models\BoothHppAuditLog;
use App\Models\BoothSessionHpp;
use App\Models\Cabang;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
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
use App\Models\SessionTransaction;
use App\Services\BoothHppService;
use App\Services\InventoryService;
use App\Services\KeuanganService;
use App\Services\RekapPerbulanService;
use App\Services\SessionAuditCorrectionService;
use App\Services\SessionReportFinancialService;
use App\Services\SessionReportInventoryService;
use App\Services\SessionWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class NewspaperJanusAuditPriceCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected Perusahaan $perusahaan;

    protected Cabang $janusCabang;

    protected Cabang $golioCabang;

    protected Cabang $expressCanonical;

    protected Cabang $expressSharingProfit;

    protected Role $superAdminRole;

    protected Role $adminRole;

    protected Role $supervisorRole;

    protected Role $crewRole;

    protected Karyawan $superAdmin;

    protected Karyawan $admin;

    protected Karyawan $supervisor;

    protected Karyawan $crew;

    protected InventoryItem $photoPaper;

    protected FinancialAccount $janusAccount;

    protected SessionWorkflowService $workflowService;

    protected SessionAuditCorrectionService $auditService;

    protected BoothHppService $boothHppService;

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
        $this->golioCabang = $this->makeBranch('C0006', 'Golio');
        $this->expressSharingProfit = $this->makeBranch('C0008', 'Express Sharing Profit');

        $this->janusAccount = FinancialAccount::firstOrCreate(
            ['name' => 'Janus'],
            ['is_active' => true, 'sort_order' => 1]
        );
        FinancialAccount::firstOrCreate(
            ['name' => 'Photomate Express'],
            ['is_active' => true, 'sort_order' => 2]
        );
        FinancialAccount::firstOrCreate(
            ['name' => 'Golio'],
            ['is_active' => true, 'sort_order' => 3]
        );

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

        $keuanganViewPerm = Permission::firstOrCreate(['name' => 'view_keuangan_report', 'guard_name' => 'web']);
        $this->adminRole->givePermissionTo($keuanganViewPerm);
        $this->superAdminRole->givePermissionTo($keuanganViewPerm);

        $this->superAdmin = $this->makeUser('SA001', 'Super Admin Janus', $this->superAdminRole, 'sa@photomate.id', '9400000000000001');
        $this->admin = $this->makeUser('AD001', 'Admin Operasional', $this->adminRole, 'admin@photomate.id', '9400000000000002');
        $this->supervisor = $this->makeUser('SP001', 'Supervisor Janus', $this->supervisorRole, 'spv@photomate.id', '9400000000000003');
        $this->crew = $this->makeUser('CR001', 'Crew Janus', $this->crewRole, 'crew@photomate.id', '9400000000000004');

        $this->actingAs($this->superAdmin);

        $this->photoPaper = InventoryItem::create([
            'kode_barang' => 'KRT-FOTO-JNS',
            'nama_barang' => 'Kertas Foto',
            'kategori' => 'Kertas Foto',
            'satuan' => 'lembar',
            'min_stok_default' => 50,
            'is_active' => true,
        ]);

        $inventoryService = app(InventoryService::class);
        $inventoryService->registerBranchStock($this->photoPaper, $this->janusCabang->cabang_id, 300, 50);
        $inventoryService->registerBranchStock($this->photoPaper, $this->expressCanonical->cabang_id, 500, 50);
        InventoryTransaction::query()->delete();

        $this->workflowService = app(SessionWorkflowService::class);
        $this->auditService = app(SessionAuditCorrectionService::class);
        $this->boothHppService = app(BoothHppService::class);
    }

    public function test_scenario_1_cash_transaction_1_to_2_sheets_updates_price_summary_finance_hpp_and_inventory(): void
    {
        $this->travelTo('2026-11-28 14:00:00');
        $report = $this->createApprovedJanusReport('SR-20261128-001', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000], // #1: 1 lbr, Rp30.000 -> akan dikoreksi ke 2 lbr (Rp45.000)
            ['method' => 'QRIS', 'amount' => 30000], // #2: tetap 1 lbr, Rp30.000
        ]);

        // Set up BoothSessionHpp Janus dengan tarif Rp 2.500/lbr
        $this->boothHppService->setStandardRate(BoothSessionHpp::BOOTH_JANUS, 2500, true, $this->superAdmin);
        $this->boothHppService->syncApprovedRecaps(BoothSessionHpp::BOOTH_JANUS);
        $hpp = BoothSessionHpp::where('session_report_id', $report->id)->firstOrFail();

        $this->assertSame(300 - 2, $this->branchStock($this->janusCabang));
        $this->assertSame(1, FinancialTransaction::count());
        $finTx = FinancialTransaction::firstOrFail();
        $this->assertSame(60000, (int) $finTx->amount);

        $trx1 = $report->transactions()->orderBy('id')->firstOrFail();
        $trx2 = $report->transactions()->orderBy('id')->skip(1)->firstOrFail();

        // Uji langsung lewat Livewire Edit Koreksi Audit oleh Admin (R01)
        $this->actingAs($this->admin);
        $component = Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
            ->call('openEdit')
            ->assertSet('isEditing', true)
            ->assertSee('Aturan Harga Newspaper Janus Aktif');

        $rows = $component->get('data.transaction_corrections');
        $rowKeys = array_keys($rows);
        $this->assertCount(2, $rowKeys);

        // Mengubah #1 menjadi 2 lembar harus langsung memperbarui nominal otomatis di UI menjadi Rp 45.000
        $component
            ->set("data.transaction_corrections.{$rowKeys[0]}.new_sheets", 2)
            ->assertSet("data.transaction_corrections.{$rowKeys[0]}.new_amount", 45000)
            ->set('data.reason', 'Perbaikan harga transaksi #1 tunai 2 lembar')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('isEditing', false)
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $report->refresh();
        $trx1->refresh();
        $trx2->refresh();

        // Transaksi #1 berubah ke 2 lembar / Rp45.000 dengan metode tetap CASH; Transaksi #2 tidak tersentuh
        $this->assertSame(2, (int) $trx1->session_count);
        $this->assertSame(45000, (int) $trx1->amount);
        $this->assertSame('CASH', $trx1->payment_method);
        $this->assertSame(1, (int) $trx2->session_count);
        $this->assertSame(30000, (int) $trx2->amount);
        $this->assertSame('QRIS', $trx2->payment_method);

        // Ringkasan Total Sesi tetap 2, Total Lembar 3, Total Tunai 45.000, Total QRIS 30.000, Grand Total 75.000
        $this->assertSame(2, (int) $report->total_transactions);
        $this->assertSame(3, (int) $report->total_sessions);
        $this->assertSame(45000, (int) $report->total_cash_amount);
        $this->assertSame(30000, (int) $report->total_qris_amount);
        $this->assertSame(75000, (int) $report->grand_total_amount);

        // Keuangan & Jurnal Umum: tetap 1 transaksi (tanpa duplikasi) dengan nominal 75.000 + audit log
        $this->assertSame(1, FinancialTransaction::count());
        $finTx->refresh();
        $this->assertSame(75000, (int) $finTx->amount);
        $finAudit = FinancialAuditLog::where('financial_transaction_id', $finTx->id)
            ->where('action', FinancialTransaction::ACTION_UPDATED)
            ->firstOrFail();
        $this->assertSame(60000, (int) $finAudit->old_data['amount']);
        $this->assertSame(75000, (int) $finAudit->new_data['amount']);

        // KeuanganService & RekapPerbulanService & Jurnal Umum menampilkan Rp 75.000
        $summary = app(KeuanganService::class)->summary(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
            accountId: $this->janusAccount->id
        );
        $this->assertSame(75000, (int) $summary['income']);

        $incomes = app(RekapPerbulanService::class)->getBoothIncome(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30')
        );
        $this->assertSame(75000, (int) $incomes[RekapPerbulanService::BOOTH_JANUS]);

        // Inventory berkurang selisih +1 lembar (300 - 3 = 297), total keluar netto = 3 tanpa duplikasi
        $this->assertSame(297, $this->branchStock($this->janusCabang));
        $this->assertSame(3, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));
        $invTxs = InventoryTransaction::where('session_report_id', $report->id)->orderBy('id')->get();
        $this->assertCount(2, $invTxs);
        $this->assertSame(InventoryTransaction::TYPE_OUT, $invTxs[1]->jenis_transaksi);
        $this->assertSame(1, (int) $invTxs[1]->jumlah);

        // BoothSessionHpp tersinkronkan: 3 lembar, revenue 75.000, HPP 7.500
        $hpp->refresh();
        $this->assertSame(3, (int) $hpp->total_sheets);
        $this->assertSame(75000.0, (float) $hpp->revenue);
        $this->assertSame(7500.0, (float) $hpp->total_hpp);
        $this->assertTrue(BoothHppAuditLog::where('booth_session_hpp_id', $hpp->id)->where('action', 'audit_synced')->exists());

        // Audit log koreksi mencatat detail transaksi, identitas Admin, & alasan
        $audit = AuditCorrectionModel::where('session_report_id', $report->id)->sole();
        $this->assertSame('Admin Operasional', $audit->corrected_by_name);
        $this->assertSame(30000, $audit->old_cash_amount);
        $this->assertSame(45000, $audit->new_cash_amount);
        $this->assertSame(60000, $audit->old_grand_total_amount);
        $this->assertSame(75000, $audit->new_grand_total_amount);
        $this->assertCount(1, $audit->transaction_changes);
        $this->assertSame(1, $audit->transaction_changes[0]['transaction_number']);
        $this->assertSame('CASH', $audit->transaction_changes[0]['payment_method']);
        $this->assertSame(1, $audit->transaction_changes[0]['old_sheets']);
        $this->assertSame(2, $audit->transaction_changes[0]['new_sheets']);
        $this->assertSame(30000, $audit->transaction_changes[0]['old_amount']);
        $this->assertSame(45000, $audit->transaction_changes[0]['new_amount']);

        // Detail Rekap Sesi & Riwayat Rekap Sesi & Jurnal Umum Livewire menampilkan data terbaru
        Livewire::test(ViewSessionReport::class, ['record' => $report->id])
            ->assertSee('Riwayat Koreksi Audit')
            ->assertSee('Transaksi #1 (Tunai):')
            ->assertSee('Rp 45.000')
            ->assertSee('Rp 75.000');
    }

    public function test_scenario_2_qris_transaction_1_to_2_sheets_updates_qris_total_without_changing_cash(): void
    {
        $this->travelTo('2026-11-28 14:00:00');
        $report = $this->createApprovedJanusReport('SR-JANUS-QRIS', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000],
            ['method' => 'QRIS', 'amount' => 30000], // #2 QRIS -> dikoreksi ke 2 lembar (Rp 45.000)
        ]);

        $qrisTrx = $report->transactions()->where('payment_method', 'QRIS')->sole();

        $this->actingAs($this->superAdmin);
        $this->auditService->correctTotals(
            $report,
            $this->superAdmin,
            2,
            3,
            'Koreksi QRIS 1 -> 2 lembar',
            [$qrisTrx->id => 2],
        );

        $report->refresh();
        $qrisTrx->refresh();

        $this->assertSame('QRIS', $qrisTrx->payment_method);
        $this->assertSame(2, (int) $qrisTrx->session_count);
        $this->assertSame(45000, (int) $qrisTrx->amount);

        $this->assertSame(2, (int) $report->total_transactions);
        $this->assertSame(3, (int) $report->total_sessions);
        $this->assertSame(30000, (int) $report->total_cash_amount);
        $this->assertSame(45000, (int) $report->total_qris_amount);
        $this->assertSame(75000, (int) $report->grand_total_amount);

        $this->assertSame(1, FinancialTransaction::count());
        $this->assertSame(75000, (int) FinancialTransaction::firstOrFail()->amount);
    }

    public function test_scenarios_3_and_4_multiple_transactions_and_repeated_corrections_preserve_full_history(): void
    {
        $this->travelTo('2026-11-28 15:00:00');
        $report = $this->createApprovedJanusReport('SR-JANUS-MULTI', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000], // #1: 1 lbr, 30.000
            ['method' => 'CASH', 'amount' => 45000], // #2: 2 lbr, 45.000 (tidak diubah)
            ['method' => 'QRIS', 'amount' => 30000], // #3: 1 lbr, 30.000
            ['method' => 'QRIS', 'amount' => 30000], // #4: 1 lbr, 30.000 (tidak diubah)
        ]);

        // Awal: 4 sesi, 5 lembar, Cash 75.000, QRIS 60.000, Grand Total 135.000, Stok 295
        $txs = $report->transactions()->orderBy('id')->get();

        // Koreksi 1 (melalui action tabel History): #1 Tunai 1->3 lbr (67.500) dan #3 QRIS 1->4 lbr (90.000)
        // Lembar: 3 + 2 + 4 + 1 = 10 lembar
        // Tunai: 67.500 + 45.000 = 112.500; QRIS: 90.000 + 30.000 = 120.000; Grand Total: 232.500
        $this->actingAs($this->superAdmin);
        $historyTest = Livewire::test(ListSessionHistories::class)
            ->mountTableAction('edit_koreksi_audit', $report);

        $mountedData = $historyTest->get('mountedTableActionsData.0.transaction_corrections');
        $keys = array_keys($mountedData);
        $historyTest
            ->set("mountedTableActionsData.0.transaction_corrections.{$keys[0]}.new_sheets", 3)
            ->set("mountedTableActionsData.0.transaction_corrections.{$keys[2]}.new_sheets", 4)
            ->set('mountedTableActionsData.0.reason', 'Koreksi multi-transaksi batch 1')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $report->refresh();
        $this->assertSame(4, (int) $report->total_transactions);
        $this->assertSame(10, (int) $report->total_sessions);
        $this->assertSame(112500, (int) $report->total_cash_amount);
        $this->assertSame(120000, (int) $report->total_qris_amount);
        $this->assertSame(232500, (int) $report->grand_total_amount);
        $this->assertSame(45000, (int) $txs[1]->fresh()->amount); // #2 tetap
        $this->assertSame(30000, (int) $txs[3]->fresh()->amount); // #4 tetap
        $this->assertSame(290, $this->branchStock($this->janusCabang));
        $this->assertSame(1, FinancialTransaction::count());
        $this->assertSame(232500, (int) FinancialTransaction::firstOrFail()->amount);

        // Cek Jurnal Umum Livewire menampilkan nominal Rp 232.500 untuk Janus
        Livewire::test(KeuanganReport::class)
            ->assertSee('232.500');

        // Koreksi 2 (berulang pada transaksi yang sama #1): #1 turun dari 3 -> 2 lembar (67.500 -> 45.000) oleh Admin
        $this->actingAs($this->admin);
        $this->auditService->correctTotals(
            $report,
            $this->admin,
            4,
            9,
            'Koreksi ulang transaksi #1 dari 3 menjadi 2 lembar',
            [$txs[0]->id => 2],
        );

        $report->refresh();
        // Lembar: 2 + 2 + 4 + 1 = 9; Tunai: 45.000 + 45.000 = 90.000; QRIS: 120.000; Grand: 210.000
        $this->assertSame(4, (int) $report->total_transactions);
        $this->assertSame(9, (int) $report->total_sessions);
        $this->assertSame(90000, (int) $report->total_cash_amount);
        $this->assertSame(120000, (int) $report->total_qris_amount);
        $this->assertSame(210000, (int) $report->grand_total_amount);
        $this->assertSame(291, $this->branchStock($this->janusCabang)); // 290 + 1 reversal TYPE_IN
        $this->assertSame(9, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));
        $this->assertSame(1, FinancialTransaction::count());
        $this->assertSame(210000, (int) FinancialTransaction::firstOrFail()->amount);

        // Kedua histori audit tetap tersimpan lengkap tanpa terhapus
        $audits = AuditCorrectionModel::where('session_report_id', $report->id)->orderBy('id')->get();
        $this->assertCount(2, $audits);
        $this->assertCount(2, $audits[0]->transaction_changes);
        $this->assertSame('Super Admin Janus', $audits[0]->corrected_by_name);
        $this->assertCount(1, $audits[1]->transaction_changes);
        $this->assertSame('Admin Operasional', $audits[1]->corrected_by_name);
        $this->assertSame(3, $audits[1]->transaction_changes[0]['old_sheets']);
        $this->assertSame(2, $audits[1]->transaction_changes[0]['new_sheets']);
        $this->assertSame(67500, $audits[1]->transaction_changes[0]['old_amount']);
        $this->assertSame(45000, $audits[1]->transaction_changes[0]['new_amount']);
    }

    public function test_express_sharing_profit_transaction_correction_updates_price_finance_compensation_hpp_and_inventory(): void
    {
        $this->travelTo('2026-11-28 13:00:00');

        $report = SessionReport::create([
            'report_number' => 'SR-EXP-SP-AUDIT',
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'report_date' => '2026-11-28',
            'event_note' => 'Festival Sharing Audit',
            'event_date' => '2026-11-28',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        $report->transactions()->create(['payment_method' => 'CASH', 'session_count' => 1, 'amount' => 30000]);
        $report->transactions()->create(['payment_method' => 'QRIS', 'session_count' => 1, 'amount' => 30000]);

        $approved = $this->workflowService->approve($report, $this->supervisor);

        // Catat pembayaran ganti rugi Rp 200.000 -> total revenue awal Rp 60.000 + Rp 200.000 = Rp 260.000
        $this->actingAs($this->admin);
        app(\App\Services\SessionCompensationService::class)->recordPayment(
            $approved,
            $this->admin,
            [
                'amount' => 200000,
                'payment_date' => '2026-11-28',
                'payment_method_name' => 'Transfer Bank',
                'paid_by' => 'Panitia Acara',
                'notes' => 'Ganti rugi awal event',
            ],
        );

        // Set & konfirmasi HPP awal: 2 lembar * Rp 5.000 = Rp 10.000, Omzet = Rp 260.000, Laba Kotor = Rp 250.000
        $event = \App\Models\ExpressEvent::where('event_name', 'Festival Sharing Audit')->firstOrFail();
        $hppService = app(\App\Services\ExpressEventHppService::class);
        $hppService->updateRate($event, 5000, $this->superAdmin);
        $hppService->confirmHpp($event->fresh(), $this->superAdmin);

        $this->assertSame(500 - 2, $this->branchStock($this->expressCanonical));
        $this->assertSame(1, FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->count());
        $finTx = FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->sole();
        $this->assertSame(260000, (int) $finTx->amount);

        // Buka Livewire Edit Koreksi Audit sebagai Admin:
        // Transaksi #1 (Tunai): 1 -> 2 lbr (30.000 -> 45.000)
        // Transaksi #2 (QRIS): 1 -> 3 lbr (30.000 -> 67.500)
        $component = Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $approved->id])
            ->call('openEdit')
            ->assertSet('isEditing', true)
            ->assertSee('Mode Koreksi Express Sharing Profit:')
            ->assertSee('Nominal Sesudah')
            ->assertSee('Total Pendapatan Event');

        $rows = $component->get('data.transaction_corrections');
        $keys = array_keys($rows);

        $component
            ->set("data.transaction_corrections.{$keys[0]}.new_sheets", 2)
            ->assertSet("data.transaction_corrections.{$keys[0]}.new_amount", '45.000')
            ->set("data.transaction_corrections.{$keys[1]}.new_sheets", 3)
            ->assertSet("data.transaction_corrections.{$keys[1]}.new_amount", '67.500')
            ->set('data.reason', 'Audit Sharing Profit: koreksi lembar & nominal otomatis')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $approved->refresh();
        $tx1 = $approved->transactions()->orderBy('id')->firstOrFail();
        $tx2 = $approved->transactions()->orderBy('id')->skip(1)->firstOrFail();

        $this->assertSame(2, (int) $tx1->session_count);
        $this->assertSame(45000, (int) $tx1->amount);
        $this->assertSame('CASH', $tx1->payment_method);
        $this->assertSame(3, (int) $tx2->session_count);
        $this->assertSame(67500, (int) $tx2->amount);
        $this->assertSame('QRIS', $tx2->payment_method);

        // Total Sesi tetap 2; Total Lembar = 5; Tunai = 45.000; QRIS = 67.500; Grand Total Booth = 112.500; Total Event (+Ganti Rugi) = 312.500
        $this->assertSame(2, (int) $approved->total_transactions);
        $this->assertSame(5, (int) $approved->total_sessions);
        $this->assertSame(45000, (int) $approved->total_cash_amount);
        $this->assertSame(67500, (int) $approved->total_qris_amount);
        $this->assertSame(112500, (int) $approved->grand_total_amount);
        $this->assertSame(200000, $approved->validCompensationAmount());
        $this->assertSame(312500, $approved->totalEventRevenue());

        // Keuangan & Jurnal: tetap 1 transaksi gabungan (tanpa duplikasi) senilai Rp 312.500 + FinancialAuditLog
        $this->assertSame(1, FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->count());
        $finTx->refresh();
        $this->assertSame(312500, (int) $finTx->amount);
        $finAudit = FinancialAuditLog::where('financial_transaction_id', $finTx->id)
            ->where('action', FinancialTransaction::ACTION_UPDATED)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(260000, (int) $finAudit->old_data['amount']);
        $this->assertSame(312500, (int) $finAudit->new_data['amount']);

        // Manajemen HPP Express: omzet, lembar, HPP (5 * 5.000 = 25.000), & laba kotor (312.500 - 25.000 = 287.500) ikut terbarui tanpa duplikasi relasi
        $event->refresh();
        $this->assertSame(1, $event->recaps()->count());
        $this->assertSame(2, $event->total_allocated_sessions);
        $this->assertSame(5, $event->total_allocated_sheets);
        $this->assertSame(312500, $event->total_allocated_revenue);
        $this->assertSame(25000, $event->calculated_hpp);
        $this->assertSame(287500, $event->gross_profit);
        $this->assertSame(5, (int) $event->latestHpp->total_sheets);
        $this->assertSame(312500, (int) $event->latestHpp->total_revenue);
        $this->assertSame(25000, (int) $event->latestHpp->total_hpp);
        $this->assertSame(287500, (int) $event->latestHpp->gross_profit);
        $this->assertTrue(\App\Models\ExpressEventAuditLog::where('express_event_id', $event->id)->where('action', 'AUDIT_SYNCED')->exists());

        // Inventory Express berkurang strictly by delta (+3 lembar): 498 -> 495, netto = 5
        $this->assertSame(495, $this->branchStock($this->expressCanonical));
        $this->assertSame(5, app(SessionReportInventoryService::class)->getNetDeductedSheets($approved));

        // Audit trail menyimpan perubahan kedua transaksi + grand total lama -> baru
        $audit = AuditCorrectionModel::where('session_report_id', $approved->id)->sole();
        $this->assertSame('Admin Operasional', $audit->corrected_by_name);
        $this->assertSame(60000, $audit->old_grand_total_amount);
        $this->assertSame(112500, $audit->new_grand_total_amount);
        $this->assertCount(2, $audit->transaction_changes);
    }

    public function test_express_sharing_profit_can_edit_nominal_only_without_changing_sheets_and_syncs_all_modules(): void
    {
        $this->travelTo('2026-11-28 15:30:00');

        $report = SessionReport::create([
            'report_number' => 'SR-SHARING-NOMONLY',
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'report_date' => '2026-11-28',
            'event_note' => 'Sharing Nominal Only Event',
            'event_date' => '2026-11-28',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        $report->transactions()->create(['payment_method' => 'CASH', 'session_count' => 1, 'amount' => 30000]);
        $report->transactions()->create(['payment_method' => 'QRIS', 'session_count' => 1, 'amount' => 30000]);

        $approved = $this->workflowService->approve($report, $this->supervisor);

        $this->actingAs($this->admin);
        app(\App\Services\SessionCompensationService::class)->recordPayment(
            $approved,
            $this->admin,
            [
                'amount' => 200000,
                'payment_date' => '2026-11-28',
                'payment_method_name' => 'Transfer Bank',
                'paid_by' => 'Panitia Acara',
                'notes' => 'Ganti rugi event nominal custom',
            ],
        );

        $event = \App\Models\ExpressEvent::where('event_name', 'Sharing Nominal Only Event')->firstOrFail();
        $hppService = app(\App\Services\ExpressEventHppService::class);
        $hppService->updateRate($event, 5000, $this->superAdmin);
        $hppService->confirmHpp($event->fresh(), $this->superAdmin);

        $finTx = FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->sole();
        $this->assertSame(260000, (int) $finTx->amount);
        $this->assertSame(498, $this->branchStock($this->expressCanonical));

        // Ubah HANYA nominal transaksi #1 (Tunai) 30.000 -> 55.000 tanpa mengubah jumlah lembar (tetap 1 lembar)
        $this->actingAs($this->superAdmin);
        $component = Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $approved->id])
            ->call('openEdit')
            ->assertSet('isEditing', true)
            ->assertSee('Mode Koreksi Express Sharing Profit:');

        $rows = $component->get('data.transaction_corrections');
        $keys = array_keys($rows);

        $component
            ->set("data.transaction_corrections.{$keys[0]}.new_amount", '55.000')
            ->set('data.reason', 'Sesuaikan harga paket khusus Sharing Profit tanpa ubah lembar')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $approved->refresh();
        $tx1 = $approved->transactions()->orderBy('id')->firstOrFail();
        $tx2 = $approved->transactions()->orderBy('id')->skip(1)->firstOrFail();

        $this->assertSame(1, (int) $tx1->session_count);
        $this->assertSame(55000, (int) $tx1->amount);
        $this->assertSame('CASH', $tx1->payment_method);
        $this->assertSame(1, (int) $tx2->session_count);
        $this->assertSame(30000, (int) $tx2->amount);
        $this->assertSame('QRIS', $tx2->payment_method);

        $this->assertSame(2, (int) $approved->total_transactions);
        $this->assertSame(2, (int) $approved->total_sessions);
        $this->assertSame(55000, (int) $approved->total_cash_amount);
        $this->assertSame(30000, (int) $approved->total_qris_amount);
        $this->assertSame(85000, (int) $approved->grand_total_amount);
        $this->assertSame(285000, $approved->totalEventRevenue());

        // Keuangan tersinkron 260.000 -> 285.000 tanpa duplikasi
        $this->assertSame(1, FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->count());
        $finTx->refresh();
        $this->assertSame(285000, (int) $finTx->amount);
        $finAudit = FinancialAuditLog::where('financial_transaction_id', $finTx->id)
            ->where('action', FinancialTransaction::ACTION_UPDATED)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(260000, (int) $finAudit->old_data['amount']);
        $this->assertSame(285000, (int) $finAudit->new_data['amount']);

        // HPP Express terbarui omzet & laba kotornya; jumlah lembar tetap 2
        $event->refresh();
        $this->assertSame(2, $event->total_allocated_sheets);
        $this->assertSame(285000, $event->total_allocated_revenue);
        $this->assertSame(10000, $event->calculated_hpp);
        $this->assertSame(275000, $event->gross_profit);
        $this->assertSame(285000, (int) $event->latestHpp->total_revenue);
        $this->assertSame(275000, (int) $event->latestHpp->gross_profit);

        // Inventory TIDAK bertambah/berkurang karena Total Lembar tetap 2
        $this->assertSame(498, $this->branchStock($this->expressCanonical));
        $this->assertSame(1, InventoryTransaction::where('session_report_id', $approved->id)->count());

        // Audit trail mencatat detail perubahan nominal meski lembar tidak berubah
        $audit = AuditCorrectionModel::where('session_report_id', $approved->id)->sole();
        $this->assertSame(30000, $audit->old_cash_amount);
        $this->assertSame(55000, $audit->new_cash_amount);
        $this->assertSame(60000, $audit->old_grand_total_amount);
        $this->assertSame(85000, $audit->new_grand_total_amount);
        $this->assertCount(1, $audit->transaction_changes);
        $this->assertSame(1, $audit->transaction_changes[0]['old_sheets']);
        $this->assertSame(1, $audit->transaction_changes[0]['new_sheets']);
        $this->assertSame(30000, $audit->transaction_changes[0]['old_amount']);
        $this->assertSame(55000, $audit->transaction_changes[0]['new_amount']);
    }

    public function test_express_sharing_profit_can_override_auto_nominal_after_changing_sheets_via_session_history_table_action(): void
    {
        $this->travelTo('2026-11-28 15:40:00');

        $report = SessionReport::create([
            'report_number' => 'SR-SHARING-OVR',
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'report_date' => '2026-11-28',
            'event_note' => 'Sharing Override Event',
            'event_date' => '2026-11-28',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        $report->transactions()->create(['payment_method' => 'CASH', 'session_count' => 1, 'amount' => 30000]);
        $report->transactions()->create(['payment_method' => 'QRIS', 'session_count' => 1, 'amount' => 30000]);

        $approved = $this->workflowService->approve($report, $this->supervisor);
        $event = \App\Models\ExpressEvent::where('event_name', 'Sharing Override Event')->firstOrFail();

        $this->actingAs($this->admin);
        $tableTest = Livewire::test(ListSessionHistories::class)
            ->mountTableAction('edit_koreksi_audit', $approved);

        $rows = $tableTest->get('mountedTableActionsData.0.transaction_corrections');
        $keys = array_keys($rows);

        // Ubah lembar 1 -> 2 (auto-fill 45.000) lalu override nominal manual ke 50.000
        $tableTest
            ->set("mountedTableActionsData.0.transaction_corrections.{$keys[0]}.new_sheets", 2)
            ->assertSet("mountedTableActionsData.0.transaction_corrections.{$keys[0]}.new_amount", '45.000')
            ->set("mountedTableActionsData.0.transaction_corrections.{$keys[0]}.new_amount", '50.000')
            ->set('mountedTableActionsData.0.reason', 'Override harga deal 2 lembar Rp 50.000 via tabel riwayat')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $approved->refresh();
        $tx1 = $approved->transactions()->orderBy('id')->firstOrFail();
        $tx2 = $approved->transactions()->orderBy('id')->skip(1)->firstOrFail();

        $this->assertSame(2, (int) $tx1->session_count);
        $this->assertSame(50000, (int) $tx1->amount);
        $this->assertSame(1, (int) $tx2->session_count);
        $this->assertSame(30000, (int) $tx2->amount);

        $this->assertSame(3, (int) $approved->total_sessions);
        $this->assertSame(50000, (int) $approved->total_cash_amount);
        $this->assertSame(30000, (int) $approved->total_qris_amount);
        $this->assertSame(80000, (int) $approved->grand_total_amount);

        $this->assertSame(80000, (int) FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->sole()->amount);
        $event->refresh();
        $this->assertSame(3, $event->total_allocated_sheets);
        $this->assertSame(80000, $event->total_allocated_revenue);
        $this->assertSame(497, $this->branchStock($this->expressCanonical));
    }

    public function test_express_sharing_profit_summary_only_report_can_edit_cash_and_qris_nominals_directly(): void
    {
        $this->travelTo('2026-11-28 15:50:00');

        $report = SessionReport::create([
            'report_number' => 'SR-SHARING-SUM',
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'report_date' => '2026-11-28',
            'event_note' => 'Sharing Summary Only Event',
            'event_date' => '2026-11-28',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'approved_by' => $this->supervisor->karyawan_id,
            'approved_at' => now(),
            'total_transactions' => 3,
            'total_sessions' => 5,
            'total_cash_amount' => 90000,
            'total_qris_amount' => 60000,
            'grand_total_amount' => 150000,
            'status' => SessionReport::STATUS_APPROVED,
        ]);

        app(SessionReportFinancialService::class)->syncOnApproval($report, $this->supervisor);
        app(SessionReportInventoryService::class)->syncForReport($report, $this->supervisor);
        $event = app(\App\Services\ExpressEventSyncService::class)->syncSingleReport($report, $this->supervisor);
        $this->assertNotNull($event);

        $this->assertSame(495, $this->branchStock($this->expressCanonical));

        $this->actingAs($this->admin);
        Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
            ->call('openEdit')
            ->assertSet('isEditing', true)
            ->assertSee('Total Tunai Setelah Koreksi')
            ->assertSee('Total QRIS Setelah Koreksi')
            ->set('data.new_total_sessions', 4)
            ->set('data.new_total_sheets', 6)
            ->set('data.new_cash_amount', '110.000')
            ->set('data.new_qris_amount', '75.000')
            ->set('data.reason', 'Koreksi langsung tunai & QRIS rekap Express Sharing Profit tanpa rincian tx')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $report->refresh();
        $this->assertSame(4, (int) $report->total_transactions);
        $this->assertSame(6, (int) $report->total_sessions);
        $this->assertSame(110000, (int) $report->total_cash_amount);
        $this->assertSame(75000, (int) $report->total_qris_amount);
        $this->assertSame(185000, (int) $report->grand_total_amount);

        $this->assertSame(185000, (int) FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->sole()->amount);
        $event->refresh();
        $this->assertSame(4, $event->total_allocated_sessions);
        $this->assertSame(6, $event->total_allocated_sheets);
        $this->assertSame(185000, $event->total_allocated_revenue);
        $this->assertSame(494, $this->branchStock($this->expressCanonical));

        $audit = AuditCorrectionModel::where('session_report_id', $report->id)->sole();
        $this->assertSame(90000, $audit->old_cash_amount);
        $this->assertSame(110000, $audit->new_cash_amount);
        $this->assertSame(60000, $audit->old_qris_amount);
        $this->assertSame(75000, $audit->new_qris_amount);
        $this->assertSame(150000, $audit->old_grand_total_amount);
        $this->assertSame(185000, $audit->new_grand_total_amount);
    }

    public function test_newspaper_janus_ignores_custom_nominal_overrides_and_rejects_negative_custom_amount(): void
    {
        $this->travelTo('2026-11-28 15:55:00');
        $janusReport = $this->createApprovedJanusReport('SR-JANUS-STRICT', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000],
        ]);
        $trx = $janusReport->transactions()->sole();

        $this->actingAs($this->superAdmin);
        Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $janusReport->id])
            ->call('openEdit')
            ->assertSee('Aturan Harga Newspaper Janus Aktif:')
            ->assertSee('Nominal Otomatis')
            ->assertDontSee('Nominal Sesudah');

        // Meskipun service dipanggil dengan nominal custom, Newspaper Janus tetap memaksa aturan harga resmi (2 lbr = 45.000)
        $updatedJanus = $this->auditService->correctTotals(
            $janusReport,
            $this->superAdmin,
            1,
            2,
            'Janus harus tetap patuh aturan harga',
            [$trx->id => 2],
            [$trx->id => 99999],
        );

        $trx->refresh();
        $this->assertSame(2, (int) $trx->session_count);
        $this->assertSame(45000, (int) $trx->amount);
        $this->assertSame(45000, (int) $updatedJanus->grand_total_amount);

        // Nominal custom negatif ditolak oleh service
        $sharingReport = $this->createApprovedReportForBranch($this->expressSharingProfit, 'SR-SHR-NEG', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000],
        ]);
        $sharingTrx = $sharingReport->transactions()->sole();

        try {
            $this->auditService->correctTotals(
                $sharingReport,
                $this->superAdmin,
                1,
                1,
                'Nominal negatif ilegal',
                [$sharingTrx->id => 1],
                [$sharingTrx->id => -5000],
            );
            $this->fail('Seharusnya menolak nominal custom negatif.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('transaction_corrections', $e->errors());
        }
    }

    public function test_scenario_8_non_eligible_branches_and_unauthorized_roles_and_atomic_rollback(): void
    {
        $this->travelTo('2026-11-28 16:00:00');

        // 1. Express Self Run & Golio tidak mengubah harga/nominal saat dilakukan koreksi audit lembar
        $expressSelfRunCabang = $this->makeBranch('C0009', 'Express Self Run');
        $selfRunReport = SessionReport::create([
            'report_number' => 'SR-SLF-NONJNS',
            'cabang_id' => $expressSelfRunCabang->cabang_id,
            'report_date' => '2026-11-28',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'wedding_total_sessions' => 2,
            'wedding_total_sheets' => 2,
            'total_transactions' => 2,
            'total_sessions' => 2,
            'grand_total_amount' => 0,
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $selfRunReport->crews()->attach([$this->crew->karyawan_id]);
        $selfRunReport = $this->workflowService->approve($selfRunReport, $this->supervisor);

        $golioReport = $this->createApprovedReportForBranch($this->golioCabang, 'SR-GOL-NONJNS', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 35000],
            ['method' => 'QRIS', 'amount' => 35000],
        ]);

        $this->actingAs($this->superAdmin);
        $this->assertFalse(SessionReportAuditCorrection::usesTransactionPriceCorrection($selfRunReport));
        $this->assertFalse(SessionReportAuditCorrection::usesTransactionPriceCorrection($golioReport));

        $this->auditService->correctTotals($selfRunReport, $this->superAdmin, 2, 4, 'Koreksi Self Run tanpa ubah uang');
        $this->auditService->correctTotals($golioReport, $this->superAdmin, 2, 4, 'Koreksi Golio tanpa ubah uang');

        $selfRunReport->refresh();
        $golioReport->refresh();
        $this->assertSame(4, (int) $selfRunReport->total_sessions);
        $this->assertSame(0, (int) $selfRunReport->grand_total_amount);
        $this->assertSame(4, (int) $golioReport->total_sessions);
        $this->assertSame(70000, (int) $golioReport->grand_total_amount);

        // 2. Role Supervisor & Karyawan ditolak
        $janusReport = $this->createApprovedJanusReport('SR-JANUS-LOCK', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000],
        ]);
        $trx = $janusReport->transactions()->sole();

        foreach ([$this->supervisor, $this->crew] as $blocked) {
            try {
                $this->auditService->correctTotals($janusReport, $blocked, 1, 2, 'Ilegal', [$trx->id => 2]);
                $this->fail('Seharusnya melempar AuthorizationException.');
            } catch (AuthorizationException $e) {
                $this->assertStringContainsString('Admin', $e->getMessage());
            }
        }

        // 3. Rollback atomik ketika sinkronisasi keuangan/inventory gagal
        $finMock = Mockery::mock(SessionReportFinancialService::class)->makePartial();
        $finMock->shouldReceive('syncOnApproval')
            ->once()
            ->andThrow(new RuntimeException('Simulasi gagal sync jurnal'));
        $this->app->instance(SessionReportFinancialService::class, $finMock);
        $this->app->forgetInstance(SessionAuditCorrectionService::class);
        $freshAudit = app(SessionAuditCorrectionService::class);

        $stockBeforeRollback = $this->branchStock($this->janusCabang);

        try {
            $freshAudit->correctTotals($janusReport, $this->admin, 1, 2, 'Uji rollback Janus', [$trx->id => 2]);
            $this->fail('Seharusnya melempar RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulasi gagal sync jurnal', $e->getMessage());
        }

        $janusReport->refresh();
        $trx->refresh();
        $this->assertSame(1, (int) $trx->session_count);
        $this->assertSame(30000, (int) $trx->amount);
        $this->assertSame(30000, (int) $janusReport->grand_total_amount);
        $this->assertSame(1, (int) $janusReport->total_sessions);
        $this->assertSame($stockBeforeRollback, $this->branchStock($this->janusCabang));
        $this->assertSame(0, AuditCorrectionModel::where('session_report_id', $janusReport->id)->count());
    }

    public function test_newspaper_janus_allows_zero_sheets_with_zero_nominal_and_rejects_negative_sheets(): void
    {
        $this->travelTo('2026-11-28 16:30:00');

        $report = $this->createApprovedJanusReport('SR-JANUS-ZERO-01', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000], // #1: 1 lbr -> akan dikoreksi ke 0 lbr (Rp 0)
            ['method' => 'QRIS', 'amount' => 45000], // #2: 2 lbr (tetap)
        ]);

        // Rekap lain yang tidak terkait untuk memastikan perubahan hanya menyentuh rekap target
        $otherReport = $this->createApprovedJanusReport('SR-JANUS-OTHER-01', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000],
        ]);

        $this->boothHppService->setStandardRate(BoothSessionHpp::BOOTH_JANUS, 2500, true, $this->superAdmin);
        $this->boothHppService->syncApprovedRecaps(BoothSessionHpp::BOOTH_JANUS);
        $hpp = BoothSessionHpp::where('session_report_id', $report->id)->firstOrFail();
        $otherHpp = BoothSessionHpp::where('session_report_id', $otherReport->id)->firstOrFail();

        // Awal: 3 lembar (report) + 1 lembar (otherReport) = 4 lembar -> stok 296
        $this->assertSame(296, $this->branchStock($this->janusCabang));
        $this->assertSame(2, FinancialTransaction::count());

        $trx1 = $report->transactions()->orderBy('id')->firstOrFail();
        $trx2 = $report->transactions()->orderBy('id')->skip(1)->firstOrFail();

        $this->actingAs($this->admin);
        $component = Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
            ->call('openEdit')
            ->assertSet('isEditing', true);

        $rows = $component->get('data.transaction_corrections');
        $rowKeys = array_keys($rows);

        // Nilai negatif tetap ditolak oleh validasi form
        $component
            ->set("data.transaction_corrections.{$rowKeys[0]}.new_sheets", -1)
            ->set('data.reason', 'Tes nilai negatif')
            ->call('save')
            ->assertHasFormErrors(["transaction_corrections.{$rowKeys[0]}.new_sheets"])
            ->assertSet('isEditing', true);

        // Nilai negatif juga ditolak oleh service backend
        try {
            $this->auditService->correctTotals(
                $report,
                $this->admin,
                2,
                2,
                'Negatif di service',
                [$trx1->id => -2],
            );
            $this->fail('Seharusnya menolak jumlah lembar negatif.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('transaction_corrections', $e->errors());
        }

        // Input 0 pada Lembar Sesudah transaksi #1 -> nominal otomatis Rp 0
        $component
            ->set("data.transaction_corrections.{$rowKeys[0]}.new_sheets", 0)
            ->assertSet("data.transaction_corrections.{$rowKeys[0]}.new_amount", 0)
            ->assertSet("data.transaction_corrections.{$rowKeys[0]}.new_amount_display", 'Rp 0')
            ->set('data.reason', 'Transaksi #1 tidak terjadi, dikoreksi menjadi 0 lembar')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('isEditing', false)
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $report->refresh();
        $trx1->refresh();
        $trx2->refresh();
        $otherReport->refresh();

        $this->assertSame(0, (int) $trx1->session_count);
        $this->assertSame(0, (int) $trx1->amount);
        $this->assertSame('CASH', $trx1->payment_method);
        $this->assertSame(2, (int) $trx2->session_count);
        $this->assertSame(45000, (int) $trx2->amount);

        $this->assertSame(2, (int) $report->total_transactions);
        $this->assertSame(2, (int) $report->total_sessions);
        $this->assertSame(0, (int) $report->total_cash_amount);
        $this->assertSame(0, (int) $report->total_cash_sessions);
        $this->assertSame(45000, (int) $report->total_qris_amount);
        $this->assertSame(2, (int) $report->total_qris_sessions);
        $this->assertSame(45000, (int) $report->grand_total_amount);

        // Keuangan: tetap 1 transaksi untuk $report senilai Rp 45.000 + $otherReport tidak tersentuh
        $finTx = FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
            ->where('source_id', (string) $report->id)
            ->sole();
        $this->assertSame(45000, (int) $finTx->amount);
        $this->assertSame(
            30000,
            (int) FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
                ->where('source_id', (string) $otherReport->id)
                ->sole()
                ->amount
        );

        // Inventory: kembali 1 lembar (296 -> 297), netto $report = 2 tanpa duplikasi
        $this->assertSame(297, $this->branchStock($this->janusCabang));
        $this->assertSame(2, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));
        $this->assertSame(1, app(SessionReportInventoryService::class)->getNetDeductedSheets($otherReport));

        // HPP Janus tersinkron
        $hpp->refresh();
        $otherHpp->refresh();
        $this->assertSame(2, (int) $hpp->total_sheets);
        $this->assertSame(45000.0, (float) $hpp->revenue);
        $this->assertSame(5000.0, (float) $hpp->total_hpp);
        $this->assertSame(1, (int) $otherHpp->total_sheets);
        $this->assertSame(30000.0, (float) $otherHpp->revenue);

        // Koreksi transaksi #2 juga menjadi 0 lembar -> total menjadi Rp 0 & 0 lembar
        $this->auditService->correctTotals(
            $report,
            $this->admin,
            2,
            0,
            'Transaksi #2 juga batal menjadi 0 lembar',
            [$trx2->id => 0],
        );

        $report->refresh();
        $this->assertSame(0, (int) $report->total_sessions);
        $this->assertSame(0, (int) $report->grand_total_amount);
        $this->assertSame(299, $this->branchStock($this->janusCabang));
        $this->assertSame(0, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));

        // Transaksi keuangan $report di-soft-delete saat nominal 0 agar laporan keuangan tetap Rp 0 (hanya $otherReport tersisa)
        $this->assertNull(
            FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
                ->where('source_id', (string) $report->id)
                ->first()
        );
        $summary = app(KeuanganService::class)->summary(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
            accountId: $this->janusAccount->id
        );
        $this->assertSame(30000, (int) $summary['income']);

        $hpp->refresh();
        $this->assertSame(0, (int) $hpp->total_sheets);
        $this->assertSame(0.0, (float) $hpp->revenue);
        $this->assertSame(0.0, (float) $hpp->total_hpp);

        // Kembalikan transaksi #1 dari 0 -> 3 lembar: aturan harga Janus (Rp 67.500), restore financial tx tanpa duplikasi, potong stok 3 lembar
        $this->auditService->correctTotals(
            $report,
            $this->admin,
            2,
            3,
            'Pulihkan transaksi #1 menjadi 3 lembar',
            [$trx1->id => 3],
        );

        $report->refresh();
        $trx1->refresh();
        $this->assertSame(3, (int) $trx1->session_count);
        $this->assertSame(67500, (int) $trx1->amount);
        $this->assertSame(3, (int) $report->total_sessions);
        $this->assertSame(67500, (int) $report->grand_total_amount);
        $this->assertSame(1, FinancialTransaction::withTrashed()->where('source_id', (string) $report->id)->count());
        $this->assertSame(
            67500,
            (int) FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
                ->where('source_id', (string) $report->id)
                ->sole()
                ->amount
        );
        $this->assertSame(296, $this->branchStock($this->janusCabang));
        $this->assertSame(3, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));
    }

    public function test_newspaper_janus_delete_session_requires_confirmation_and_syncs_totals_finance_hpp_inventory_and_audit_trail(): void
    {
        $this->travelTo('2026-11-28 17:00:00');

        $report = $this->createApprovedJanusReport('SR-JANUS-DEL-01', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000], // #1: 1 lbr
            ['method' => 'CASH', 'amount' => 45000], // #2: 2 lbr (akan dihapus)
            ['method' => 'QRIS', 'amount' => 30000], // #3: 1 lbr
        ]);

        $this->boothHppService->setStandardRate(BoothSessionHpp::BOOTH_JANUS, 2500, true, $this->superAdmin);
        $this->boothHppService->syncApprovedRecaps(BoothSessionHpp::BOOTH_JANUS);
        $hpp = BoothSessionHpp::where('session_report_id', $report->id)->firstOrFail();

        $this->assertSame(296, $this->branchStock($this->janusCabang));
        $this->assertSame(105000, (int) $report->grand_total_amount);

        $txs = $report->transactions()->orderBy('id')->get();
        $trx1 = $txs[0];
        $trx2 = $txs[1];
        $trx3 = $txs[2];

        $this->actingAs($this->admin);
        $component = Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
            ->call('openEdit')
            ->assertSet('isEditing', true);

        $rows = $component->get('data.transaction_corrections');
        $keys = array_keys($rows);
        $this->assertCount(3, $keys);

        // Tombol hapus (trash) tampil pada setiap card transaksi dan menampilkan dialog konfirmasi saat diklik
        $component
            ->assertFormComponentActionVisible('transaction_corrections', 'delete', ['item' => $keys[1]])
            ->mountFormComponentAction('transaction_corrections', 'delete', ['item' => $keys[1]])
            ->assertFormComponentActionMounted('transaction_corrections', 'delete')
            ->assertSee('Hapus Sesi Transaksi?')
            ->assertSee('Transaksi #2')
            ->assertSee('2 lembar')
            ->assertSee('Rp 45.000')
            ->assertSee('Ya, Hapus Sesi');

        // Jika dialog konfirmasi dibatalkan, transaksi tetap ada dan database tidak berubah
        $component->unmountFormComponentAction();
        $this->assertCount(3, $component->get('data.transaction_corrections'));
        $this->assertSame(3, (int) $component->get('data.new_total_sessions'));
        $this->assertDatabaseHas('session_transactions', ['id' => $trx2->id]);

        // Jika dikonfirmasi, transaksi #2 dihapus dari daftar koreksi & Total Sesi dihitung ulang menjadi 2,
        // namun database tetap utuh sampai Simpan Koreksi ditekan
        $component
            ->mountFormComponentAction('transaction_corrections', 'delete', ['item' => $keys[1]])
            ->callMountedFormComponentAction()
            ->assertHasNoFormComponentActionErrors();

        $remainingRows = $component->get('data.transaction_corrections');
        $this->assertCount(2, $remainingRows);
        $remainingIds = array_values(array_map(fn (array $r): int => (int) $r['session_transaction_id'], $remainingRows));
        $this->assertSame([$trx1->id, $trx3->id], $remainingIds);
        $this->assertSame(2, (int) $component->get('data.new_total_sessions'));
        $this->assertDatabaseHas('session_transactions', ['id' => $trx2->id]);

        // Jika Batal ditekan pada form edit, penghapusan tidak masuk ke database
        $component->call('cancelEdit')->assertSet('isEditing', false);
        $this->assertDatabaseHas('session_transactions', ['id' => $trx2->id]);
        $this->assertSame(105000, (int) $report->fresh()->grand_total_amount);

        // Buka kembali, konfirmasi hapus transaksi #2, lalu klik Simpan Koreksi
        $component = Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $report->id])
            ->call('openEdit');
        $keys = array_keys($component->get('data.transaction_corrections'));

        $component
            ->mountFormComponentAction('transaction_corrections', 'delete', ['item' => $keys[1]])
            ->callMountedFormComponentAction()
            ->set('data.reason', 'Transaksi #2 terinput ganda dan tidak terjadi')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('isEditing', false)
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $report->refresh();
        $this->assertDatabaseMissing('session_transactions', ['id' => $trx2->id]);
        $this->assertDatabaseHas('session_transactions', ['id' => $trx1->id]);
        $this->assertDatabaseHas('session_transactions', ['id' => $trx3->id]);

        // Total Sesi, Total Lembar, Cash, QRIS, dan Grand Total sesuai 2 transaksi tersisa (#1 & #3)
        $this->assertSame(2, (int) $report->total_transactions);
        $this->assertSame(2, (int) $report->total_sessions);
        $this->assertSame(1, (int) $report->total_cash_transactions);
        $this->assertSame(1, (int) $report->total_cash_sessions);
        $this->assertSame(30000, (int) $report->total_cash_amount);
        $this->assertSame(1, (int) $report->total_qris_transactions);
        $this->assertSame(1, (int) $report->total_qris_sessions);
        $this->assertSame(30000, (int) $report->total_qris_amount);
        $this->assertSame(60000, (int) $report->grand_total_amount);

        // Keuangan tetap 1 transaksi tanpa duplikasi, nominal diperbarui 105.000 -> 60.000
        $this->assertSame(1, FinancialTransaction::count());
        $finTx = FinancialTransaction::firstOrFail();
        $this->assertSame(60000, (int) $finTx->amount);

        // Inventory kembali selisih 2 lembar (296 -> 298), net deducted = 2
        $this->assertSame(298, $this->branchStock($this->janusCabang));
        $this->assertSame(2, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));

        // HPP Janus tersinkron
        $hpp->refresh();
        $this->assertSame(2, (int) $hpp->total_sessions);
        $this->assertSame(2, (int) $hpp->total_sheets);
        $this->assertSame(60000.0, (float) $hpp->revenue);
        $this->assertSame(5000.0, (float) $hpp->total_hpp);

        // Audit trail menyimpan informasi transaksi yang dihapus
        $audit = AuditCorrectionModel::where('session_report_id', $report->id)->sole();
        $this->assertSame(3, $audit->old_total_sessions);
        $this->assertSame(2, $audit->new_total_sessions);
        $this->assertSame(4, $audit->old_total_sheets);
        $this->assertSame(2, $audit->new_total_sheets);
        $this->assertSame(105000, $audit->old_grand_total_amount);
        $this->assertSame(60000, $audit->new_grand_total_amount);
        $this->assertCount(1, $audit->transaction_changes);
        $this->assertSame('deleted', $audit->transaction_changes[0]['action']);
        $this->assertSame(2, $audit->transaction_changes[0]['transaction_number']);
        $this->assertSame(2, $audit->transaction_changes[0]['old_sheets']);
        $this->assertSame(45000, $audit->transaction_changes[0]['old_amount']);

        Livewire::test(ViewSessionReport::class, ['record' => $report->id])
            ->assertSee('Detail Transaksi (2)')
            ->assertSee('Dihapus')
            ->assertSee('Rp 60.000');
    }

    public function test_newspaper_janus_delete_session_and_zero_via_history_table_action_and_delete_all_sessions(): void
    {
        $this->travelTo('2026-11-28 18:00:00');

        // Rekap dengan 31 transaksi (> 30 sesi) untuk menguji juga pembaruan bonus Janus saat 1 sesi dihapus (turun ke 30 sesi -> Rp 0)
        $txDefs = [];
        for ($i = 0; $i < 30; $i++) {
            $txDefs[] = ['method' => 'CASH', 'amount' => 30000];
        }
        $txDefs[] = ['method' => 'QRIS', 'amount' => 45000]; // #31: 2 lembar
        $report = $this->createApprovedJanusReport('SR-JANUS-HIST-01', '2026-11-28', $txDefs);

        $this->assertSame(50000, (int) $report->bonus_amount);
        $this->assertSame(300 - 32, $this->branchStock($this->janusCabang));

        $txs = $report->transactions()->orderBy('id')->get();
        $trx1 = $txs[0];
        $trx31 = $txs[30];

        // Uji melalui action tabel Edit Koreksi Audit di ListSessionHistories:
        // Hapus transaksi #31 (QRIS 2 lbr Rp 45.000) & ubah transaksi #1 menjadi 0 lbr (Rp 0)
        $this->actingAs($this->superAdmin);
        $historyTest = Livewire::test(ListSessionHistories::class)
            ->mountTableAction('edit_koreksi_audit', $report);

        $mountedRows = $historyTest->get('mountedTableActionsData.0.transaction_corrections');
        $keys = array_keys($mountedRows);
        $this->assertCount(31, $keys);

        $historyTest
            ->set("mountedTableActionsData.0.transaction_corrections.{$keys[0]}.new_sheets", 0)
            ->assertSet("mountedTableActionsData.0.transaction_corrections.{$keys[0]}.new_amount", 0)
            ->mountFormComponentAction('transaction_corrections', 'delete', ['item' => $keys[30]], formName: 'mountedTableActionForm')
            ->callMountedFormComponentAction()
            ->assertSet('mountedTableActionsData.0.new_total_sessions', 30)
            ->set('mountedTableActionsData.0.reason', 'Hapus sesi #31 dan nolkan sesi #1 lewat Riwayat')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Koreksi audit berhasil disimpan.');

        $report->refresh();
        $trx1->refresh();
        $this->assertDatabaseMissing('session_transactions', ['id' => $trx31->id]);
        $this->assertSame(0, (int) $trx1->session_count);
        $this->assertSame(0, (int) $trx1->amount);
        $this->assertSame(30, (int) $report->total_transactions);
        $this->assertSame(29, (int) $report->total_sessions);
        $this->assertSame(29 * 30000, (int) $report->grand_total_amount);
        $this->assertSame(0, (int) $report->bonus_amount); // turun ke 30 sesi (<= 30) -> bonus jadi Rp 0
        $this->assertSame(300 - 29, $this->branchStock($this->janusCabang));
        $this->assertSame(29, app(SessionReportInventoryService::class)->getNetDeductedSheets($report));
        $this->assertSame(1, FinancialTransaction::count());
        $this->assertSame(29 * 30000, (int) FinancialTransaction::firstOrFail()->amount);

        // Uji hapus seluruh transaksi yang tersisa pada rekap lain
        $smallReport = $this->createApprovedJanusReport('SR-JANUS-ALLDEL', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000],
            ['method' => 'QRIS', 'amount' => 30000],
        ]);
        $this->boothHppService->setStandardRate(BoothSessionHpp::BOOTH_JANUS, 2500, true, $this->superAdmin);
        $this->boothHppService->syncApprovedRecaps(BoothSessionHpp::BOOTH_JANUS);
        $smallHpp = BoothSessionHpp::where('session_report_id', $smallReport->id)->firstOrFail();

        $smallComponent = Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $smallReport->id])
            ->call('openEdit');

        foreach (array_keys($smallComponent->get('data.transaction_corrections')) as $uuid) {
            $smallComponent
                ->mountFormComponentAction('transaction_corrections', 'delete', ['item' => $uuid])
                ->callMountedFormComponentAction();
        }

        $smallComponent
            ->assertSet('data.new_total_sessions', 0)
            ->assertSee('0 sesi tersisa')
            ->set('data.reason', 'Seluruh sesi pada rekap ini dibatalkan')
            ->call('save')
            ->assertHasNoFormErrors();

        $smallReport->refresh();
        $smallHpp->refresh();
        $this->assertSame(0, $smallReport->transactions()->count());
        $this->assertSame(0, (int) $smallReport->total_transactions);
        $this->assertSame(0, (int) $smallReport->total_sessions);
        $this->assertSame(0, (int) $smallReport->grand_total_amount);
        $this->assertNull(
            FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
                ->where('source_id', (string) $smallReport->id)
                ->first()
        );
        $this->assertSame(0, app(SessionReportInventoryService::class)->getNetDeductedSheets($smallReport));
        $this->assertSame(300 - 29, $this->branchStock($this->janusCabang));
        $this->assertSame(0, (int) $smallHpp->total_sessions);
        $this->assertSame(0, (int) $smallHpp->total_sheets);
        $this->assertSame(0.0, (float) $smallHpp->revenue);
        $this->assertSame(0.0, (float) $smallHpp->total_hpp);
    }

    public function test_express_sharing_profit_keeps_existing_rules_min_1_and_no_delete_button(): void
    {
        $this->travelTo('2026-11-28 19:00:00');

        $sharingReport = $this->createApprovedReportForBranch($this->expressSharingProfit, 'SR-SHR-KEEP-01', '2026-11-28', [
            ['method' => 'CASH', 'amount' => 30000],
            ['method' => 'QRIS', 'amount' => 30000],
        ]);
        $tx = $sharingReport->transactions()->orderBy('id')->firstOrFail();

        $this->actingAs($this->admin);
        $component = Livewire::test(SessionReportAuditCorrection::class, ['reportId' => $sharingReport->id])
            ->call('openEdit');

        $keys = array_keys($component->get('data.transaction_corrections'));

        // Tombol hapus sesi TIDAK tersedia pada cabang selain Newspaper Janus
        $component->assertFormComponentActionHidden('transaction_corrections', 'delete', ['item' => $keys[0]]);

        // Input 0 tetap ditolak pada Express Sharing Profit
        $component
            ->set("data.transaction_corrections.{$keys[0]}.new_sheets", 0)
            ->set('data.reason', 'Mencoba 0 lembar di Sharing Profit')
            ->call('save')
            ->assertHasFormErrors(["transaction_corrections.{$keys[0]}.new_sheets"]);

        // Service backend juga tetap menolak 0 lembar dan penghapusan transaksi untuk cabang selain Newspaper Janus
        try {
            $this->auditService->correctTotals($sharingReport, $this->admin, 2, 1, 'Coba 0 di service', [$tx->id => 0]);
            $this->fail('Seharusnya Express Sharing Profit tetap menolak 0 lembar.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('transaction_corrections', $e->errors());
        }

        try {
            $this->auditService->correctTotals($sharingReport, $this->admin, 1, 1, 'Coba hapus di service', [], [], null, null, [$tx->id]);
            $this->fail('Seharusnya Express Sharing Profit menolak penghapusan transaksi.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('transaction_corrections', $e->errors());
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
            'cabang_id' => $this->janusCabang->cabang_id,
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

    /**
     * @param  array<int, array{method: string, amount: int}>  $txDefinitions
     */
    protected function createApprovedJanusReport(string $reportNumber, string $date, array $txDefinitions): SessionReport
    {
        return $this->createApprovedReportForBranch($this->janusCabang, $reportNumber, $date, $txDefinitions);
    }

    /**
     * @param  array<int, array{method: string, amount: int}>  $txDefinitions
     */
    protected function createApprovedReportForBranch(Cabang $cabang, string $reportNumber, string $date, array $txDefinitions): SessionReport
    {
        $report = SessionReport::create([
            'report_number' => $reportNumber,
            'cabang_id' => $cabang->cabang_id,
            'report_date' => $date,
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        foreach ($txDefinitions as $item) {
            $report->transactions()->create([
                'payment_method' => $item['method'],
                'session_count' => 1,
                'amount' => $item['amount'],
            ]);
        }

        return $this->workflowService->approve($report, $this->supervisor);
    }

    protected function branchStock(Cabang $cabang): int
    {
        return (int) InventoryStock::where('inventory_item_id', $this->photoPaper->id)
            ->where('cabang_id', $cabang->cabang_id)
            ->value('jumlah');
    }
}
