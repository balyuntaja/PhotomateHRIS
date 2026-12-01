<?php

namespace Tests\Feature;

use App\Filament\Pages\KeuanganReport;
use App\Models\Cabang;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\PricingSetting;
use App\Models\Role;
use App\Models\SessionReport;
use App\Models\SessionTransaction;
use App\Services\BoothHppService;
use App\Services\KeuanganService;
use App\Services\RekapPerbulanService;
use App\Services\SessionCompensationService;
use App\Services\SessionReportFinancialService;
use App\Services\SessionWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification as MailNotification;
use Livewire\Livewire;
use Tests\TestCase;

class SessionReportFinanceSyncReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected Perusahaan $perusahaan;

    protected Cabang $cabangJanus;

    protected Cabang $cabangExpressSharingProfit;

    protected Karyawan $superAdmin;

    protected Karyawan $supervisor;

    protected Karyawan $crew;

    protected FinancialAccount $janusAccount;

    protected FinancialCategory $boothCategory;

    protected function setUp(): void
    {
        parent::setUp();

        PricingSetting::firstOrCreate(
            ['is_active' => true],
            [
                'name' => 'Standard Pricing',
                'base_price' => 30000,
                'additional_session_price' => 15000,
                'effective_from' => '2026-01-01',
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

        $this->cabangJanus = Cabang::create([
            'cabang_id' => 'C0004',
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nama_cabang' => 'Newspaper Janus',
            'alamat' => 'Janus Coffee, Malang',
        ]);

        $this->cabangExpressSharingProfit = Cabang::create([
            'cabang_id' => 'C0007',
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nama_cabang' => 'Express Sharing Profit',
        ]);

        $roleSuperAdmin = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R09']);
        $roleSupervisor = Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web'], ['role_id' => 'R08']);
        $roleCrew = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);

        $keuanganPerms = Permission::whereIn('name', [
            'view_keuangan_report',
            'export_keuangan_report',
            'print_keuangan_report',
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
        ])->get();
        $roleSuperAdmin->syncPermissions($keuanganPerms);

        $this->superAdmin = $this->makeKaryawan('ADM01', 'Super Admin Utama', $roleSuperAdmin, 'superadmin@photomate.id', '910000000001');
        $this->supervisor = $this->makeKaryawan('SPV01', 'Supervisor Janus', $roleSupervisor, 'spv@photomate.id', '910000000002');
        $this->crew = $this->makeKaryawan('CRW01', 'Sasa Fatimah', $roleCrew, 'crew@photomate.id', '910000000003');

        $this->janusAccount = FinancialAccount::firstOrCreate(['name' => 'Janus'], ['is_active' => true, 'sort_order' => 3]);
        FinancialAccount::firstOrCreate(['name' => 'Photomate Express'], ['is_active' => true, 'sort_order' => 1]);

        $parentIncome = FinancialParentCategory::firstOrCreate(['name' => FinancialParentCategory::NAME_INCOME], ['is_active' => true]);
        $this->boothCategory = FinancialCategory::firstOrCreate(
            ['name' => SessionReportFinancialService::CATEGORY_NAME, 'transaction_type' => FinancialCategory::TYPE_INCOME],
            ['parent_category_id' => $parentIncome->id, 'is_active' => true]
        );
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
            'jenis_kelamin' => 'Perempuan',
            'alamat' => 'Malang',
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    protected function makeJanusNov17Case(string $status = SessionReport::STATUS_WAITING_APPROVAL): SessionReport
    {
        // Rekap Sesi: SR-20261117-001, Cabang Newspaper Janus, 17 Nov 2026,
        // Total Sesi: 9 sesi, Total Lembar: 12 lembar, QRIS: Rp150.000, Tunai: Rp165.000, Grand Total: Rp315.000
        $report = SessionReport::create([
            'report_number' => 'SR-20261117-001',
            'report_date' => '2026-11-17',
            'cabang_id' => $this->cabangJanus->cabang_id,
            'status' => $status,
            'total_transactions' => 9,
            'total_sessions' => 12,
            'total_cash_amount' => 165000,
            'total_qris_amount' => 150000,
            'grand_total_amount' => 315000,
            'validation_status' => 'VALID',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => Carbon::parse('2026-11-17 21:00:00'),
            'approved_by' => $status === SessionReport::STATUS_APPROVED ? $this->supervisor->karyawan_id : null,
            'approved_at' => $status === SessionReport::STATUS_APPROVED ? Carbon::parse('2026-11-18 09:00:00') : null,
        ]);

        $report->crews()->attach([$this->crew->karyawan_id]);

        // 5 transaksi Cash (subtotal 165.000, 6 lembar): 4x30k (4 lbr) + 1x45k (2 lbr)
        for ($i = 0; $i < 4; $i++) {
            SessionTransaction::create([
                'session_report_id' => $report->id,
                'payment_method' => 'CASH',
                'session_count' => 1,
                'amount' => 30000,
            ]);
        }
        SessionTransaction::create([
            'session_report_id' => $report->id,
            'payment_method' => 'CASH',
            'session_count' => 2,
            'amount' => 45000,
        ]);

        // 4 transaksi QRIS (subtotal 150.000, 6 lembar): 2x30k (2 lbr) + 2x45k (4 lbr)
        for ($i = 0; $i < 2; $i++) {
            SessionTransaction::create([
                'session_report_id' => $report->id,
                'payment_method' => 'QRIS',
                'session_count' => 1,
                'amount' => 30000,
            ]);
        }
        for ($i = 0; $i < 2; $i++) {
            SessionTransaction::create([
                'session_report_id' => $report->id,
                'payment_method' => 'QRIS',
                'session_count' => 2,
                'amount' => 45000,
            ]);
        }

        return $report->fresh(['cabang', 'crews', 'transactions', 'submitter']);
    }

    public function test_rekap_newspaper_janus_kasus_sr_20261117_001_disetujui_tercatat_akurat_di_laporan_keuangan(): void
    {
        MailNotification::fake();

        $report = $this->makeJanusNov17Case(SessionReport::STATUS_WAITING_APPROVAL);

        app(SessionWorkflowService::class)->approve($report, $this->supervisor);

        $report->refresh();
        $this->assertSame(SessionReport::STATUS_APPROVED, $report->status);
        $this->assertSame(9, $report->total_transactions);
        $this->assertSame(12, $report->total_sessions);
        $this->assertSame(315000, $report->grand_total_amount);

        // Hanya tepat 1 transaksi pemasukan terbentuk di Laporan Keuangan akun Janus
        $tx = FinancialTransaction::query()
            ->where('source_type', SessionReportFinancialService::SOURCE)
            ->where('source_id', (string) $report->id)
            ->firstOrFail();

        $this->assertSame(1, FinancialTransaction::count());
        $this->assertSame('2026-11-17', $tx->transaction_date?->toDateString());
        $this->assertSame(2026, (int) $tx->period_year);
        $this->assertSame(11, (int) $tx->period_month);
        $this->assertSame($this->janusAccount->id, $tx->account_id);
        $this->assertSame($this->boothCategory->id, $tx->category_id);
        $this->assertSame($this->boothCategory->parent_category_id, $tx->parent_category_id);
        $this->assertSame(315000, (int) $tx->amount);
        $this->assertSame($this->crew->karyawan_id, $tx->submitted_by);
        $this->assertSame('Sasa Fatimah', $tx->submitted_by_name);

        // Terlihat akurat pada Jurnal Umum / Laporan Keuangan filter Akun Janus periode Nov 2026
        $keuangan = app(KeuanganService::class);
        $summary = $keuangan->summary(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
            null,
            $this->janusAccount->id
        );
        $this->assertSame(315000, $summary['income']);

        $this->actingAs($this->superAdmin);
        Livewire::test(KeuanganReport::class)
            ->set('data.periode', KeuanganService::PRESET_CUSTOM)
            ->set('data.dari', '2026-11-01')
            ->set('data.sampai', '2026-11-30')
            ->set('data.account_id', $this->janusAccount->id)
            ->assertSee('SR-20261117-001')
            ->assertSee('315.000')
            ->assertSee('Sasa Fatimah');

        // Konsisten dengan Laba Rugi, Rekap Perbulan, dan Manajemen HPP Janus
        $labaRugi = $keuangan->labaRugiReport(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'), $this->janusAccount->id);
        $this->assertSame(315000, $labaRugi['pendapatan']['rows']['Janus'] ?? 0);

        app(BoothHppService::class)->syncApprovedRecaps();
        $rekapData = app(RekapPerbulanService::class)->getReportData(2026, 11);
        $janusRow = $rekapData['booth_table']['rows'][RekapPerbulanService::BOOTH_JANUS];
        $this->assertSame(315000, $janusRow['income']);
        $this->assertSame(9, $janusRow['total_sesi']);
        $this->assertSame(12, $janusRow['total_lembar']);
    }

    public function test_approval_idempoten_dan_memulihkan_transaksi_terhapus_saat_approve_ulang_setelah_pembatalan(): void
    {
        MailNotification::fake();

        $report = $this->makeJanusNov17Case(SessionReport::STATUS_WAITING_APPROVAL);
        $workflow = app(SessionWorkflowService::class);

        // 1. Approval pertama membentuk transaksi 315.000
        $workflow->approve($report, $this->supervisor);
        $this->assertSame(315000, (int) FinancialTransaction::sum('amount'));

        // 2. Pembatalan approval ke status REVISION membersihkan transaksi keuangan secara aman (soft delete audit trail)
        $workflow->cancelApproval($report->fresh(), $this->supervisor, 'Nominal QRIS kurang input', SessionReport::STATUS_REVISION);
        $this->assertSame(SessionReport::STATUS_REVISION, $report->fresh()->status);
        $this->assertSame(0, FinancialTransaction::count());

        $trashed = FinancialTransaction::withTrashed()
            ->where('source_type', SessionReportFinancialService::SOURCE)
            ->where('source_id', (string) $report->id)
            ->firstOrFail();
        $this->assertTrue($trashed->trashed());
        $this->assertStringContainsString('[REVERSED:', (string) $trashed->description);

        // 3. Crew menambah transaksi QRIS Rp 85.000 (menjadi Rp 400.000) -> submit ulang -> approve ulang
        SessionTransaction::create([
            'session_report_id' => $report->id,
            'payment_method' => 'QRIS',
            'session_count' => 3,
            'amount' => 85000,
        ]);

        $workflow->submit($report->fresh(), $this->crew, 'Sudah diperbaiki');
        $workflow->approve($report->fresh(), $this->supervisor);

        // Transaksi lama dipulihkan dan diperbarui nominalnya ke 400.000 tanpa baris duplikat!
        $this->assertSame(1, FinancialTransaction::withTrashed()->where('source_type', SessionReportFinancialService::SOURCE)->count());
        $this->assertSame(1, FinancialTransaction::count());

        $restored = FinancialTransaction::firstOrFail();
        $this->assertSame($trashed->id, $restored->id);
        $this->assertSame(400000, (int) $restored->amount);
        $this->assertStringNotContainsString('[REVERSED:', (string) $restored->description);

        // 4. Pemanggilan syncOnApproval ulang tetap idempoten tanpa duplikasi
        app(SessionReportFinancialService::class)->syncOnApproval($report->fresh(), $this->supervisor);
        $this->assertSame(1, FinancialTransaction::count());
        $this->assertSame(400000, (int) FinancialTransaction::sum('amount'));
    }

    public function test_perubahan_nominal_tanggal_atau_lembar_pasca_approval_ikut_menyelaraskan_transaksi_keuangan(): void
    {
        $report = $this->makeJanusNov17Case(SessionReport::STATUS_APPROVED);

        // Simulasikan transaksi lama mengalami pergeseran tanggal (contoh kasus 1 hari setelah report_date), akun null, & nominal lama
        $driftedTx = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 250000,
            'category_id' => $this->boothCategory->id,
            'account_id' => null,
            'cabang_id' => $this->cabangJanus->cabang_id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => '2026-11-18',
            'period_year' => 2026,
            'period_month' => 11,
            'description' => 'Rekap lama drifted',
            'source_type' => SessionReportFinancialService::SOURCE,
            'source_id' => (string) $report->id,
        ]);

        // Authorized post-approval save pada SessionReport otomatis menyelaraskan transaksi
        $report->allowAuthorizedApprovedMutation()
            ->fill(['report_date' => '2026-11-17'])
            ->save();

        // Atau melalui correctApprovedSheets()
        app(SessionWorkflowService::class)->correctApprovedSheets($report->fresh(), $this->superAdmin, 14, 10, 'Koreksi lembar');

        $driftedTx->refresh();
        $this->assertSame(1, FinancialTransaction::count());
        $this->assertSame(315000, (int) $driftedTx->amount);
        $this->assertSame('2026-11-17', $driftedTx->transaction_date?->toDateString());
        $this->assertSame($this->janusAccount->id, $driftedTx->account_id);
        $this->assertSame($this->crew->karyawan_id, $driftedTx->submitted_by);
        $this->assertSame('Sasa Fatimah', $driftedTx->submitted_by_name);
    }

    public function test_hapus_rekap_approved_newspaper_janus_membersihkan_transaksi_dari_laporan_keuangan(): void
    {
        MailNotification::fake();

        $report = $this->makeJanusNov17Case(SessionReport::STATUS_WAITING_APPROVAL);
        app(SessionWorkflowService::class)->approve($report, $this->supervisor);
        $this->assertSame(1, FinancialTransaction::count());

        $this->actingAs($this->superAdmin);
        $report->fresh()->delete();

        $this->assertSame(0, FinancialTransaction::count());
        $summary = app(KeuanganService::class)->summary(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
            null,
            $this->janusAccount->id
        );
        $this->assertSame(0, $summary['income']);
    }

    public function test_backfill_dan_migrasi_memulihkan_rekap_approved_terlewat_kasus_id_25_drift_tanggal_dan_orphan(): void
    {
        $oldUpdatedAt = now()->subDays(10);

        // Buat report-report pendahulu sampai mendapatkan record dengan ID=25 seperti kasus produksi/lokal
        while ((int) (SessionReport::max('id') ?? 0) < 24) {
            SessionReport::create([
                'report_date' => '2026-09-15',
                'cabang_id' => $this->cabangJanus->cabang_id,
                'status' => SessionReport::STATUS_DRAFT,
                'grand_total_amount' => 0,
            ]);
        }

        // Case 1: ID = 25 (menguji pencegahan koersi tipe integer 25 vs '25-QRIS') yang sudah tersinkron dengan split trashed lama
        $report25 = SessionReport::create([
            'report_number' => 'SR-20261012-001',
            'report_date' => '2026-10-12',
            'cabang_id' => $this->cabangJanus->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'total_cash_amount' => 60000,
            'total_qris_amount' => 60000,
            'grand_total_amount' => 120000,
            'submitted_by' => $this->crew->karyawan_id,
            'approved_at' => Carbon::parse('2026-10-13'),
        ]);
        $this->assertSame(25, $report25->id);

        FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 120000,
            'category_id' => $this->boothCategory->id,
            'account_id' => $this->janusAccount->id,
            'cabang_id' => $this->cabangJanus->cabang_id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => '2026-10-12',
            'period_year' => 2026,
            'period_month' => 10,
            'description' => 'Rekap Sesi SR-20261012-001 · Newspaper Janus',
            'source_type' => SessionReportFinancialService::SOURCE,
            'source_id' => '25',
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_by_name' => $this->crew->nama_lengkap,
        ]);
        $trashedQris25 = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 60000,
            'category_id' => $this->boothCategory->id,
            'account_id' => $this->janusAccount->id,
            'cabang_id' => $this->cabangJanus->cabang_id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => '2026-10-12',
            'source_type' => SessionReportFinancialService::SOURCE,
            'source_id' => '25-QRIS',
        ]);
        $trashedQris25->delete();

        // Case 2: SR-20261117-001 Approved namun terlewat sama sekali (0 transaksi di FinancialTransaction)
        $missingNov17 = $this->makeJanusNov17Case(SessionReport::STATUS_APPROVED);

        // Case 3: Historical Approved Express Sharing Profit (termasuk ganti rugi) yang belum tersinkron
        $missingExpress = SessionReport::create([
            'report_number' => 'SR-EXP-HIST-001',
            'report_date' => '2026-11-12',
            'event_date' => '2026-11-12',
            'event_note' => 'Expo November',
            'cabang_id' => $this->cabangExpressSharingProfit->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'total_sessions' => 20,
            'total_transactions' => 12,
            'total_cash_amount' => 305000,
            'total_qris_amount' => 400000,
            'grand_total_amount' => 705000,
            'submitted_by' => $this->crew->karyawan_id,
            'approved_by' => $this->supervisor->karyawan_id,
            'approved_at' => Carbon::parse('2026-11-13'),
        ]);
        $missingExpress->crews()->attach([$this->crew->karyawan_id]);
        $transferMethod = \App\Models\FinancialPaymentMethod::firstOrCreate(['name' => 'Transfer'], ['is_active' => true]);
        app(SessionCompensationService::class)->recordPayment($missingExpress, $this->superAdmin, [
            'amount' => 100000,
            'payment_date' => '2026-11-12',
            'payment_method_id' => $transferMethod->id,
            'paid_by' => 'Mitra Expo',
        ]);
        // Hapus transaksi keuangan untuk mensimulasikan kondisi historis sebelum sync berjalan
        FinancialTransaction::withTrashed()
            ->where('source_type', SessionReportFinancialService::SOURCE)
            ->where('source_id', (string) $missingExpress->id)
            ->forceDelete();

        // Case 4: SR-20261031-001 yang tanggal transaksinya meleset 1 hari & submitter null
        $driftedReport = SessionReport::create([
            'report_number' => 'SR-20261031-001',
            'report_date' => '2026-10-30',
            'cabang_id' => $this->cabangJanus->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'total_cash_amount' => 70000,
            'total_qris_amount' => 240000,
            'grand_total_amount' => 310000,
            'submitted_by' => $this->crew->karyawan_id,
            'approved_at' => Carbon::parse('2026-11-01'),
        ]);
        $driftedTx = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 310000,
            'category_id' => $this->boothCategory->id,
            'account_id' => $this->janusAccount->id,
            'cabang_id' => $this->cabangJanus->cabang_id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => '2026-10-31',
            'period_year' => 2026,
            'period_month' => 10,
            'description' => 'Rekap Sesi SR-20261031-001 · Newspaper Janus',
            'source_type' => SessionReportFinancialService::SOURCE,
            'source_id' => (string) $driftedReport->id,
            'updated_at' => $oldUpdatedAt,
        ]);

        // Case 5: Orphan transaksi aktif milik rekap yang statusnya batal (REVISION)
        $cancelledReport = SessionReport::create([
            'report_number' => 'SR-CANCELLED-001',
            'report_date' => '2026-11-05',
            'cabang_id' => $this->cabangJanus->cabang_id,
            'status' => SessionReport::STATUS_REVISION,
            'grand_total_amount' => 90000,
        ]);
        $orphanTx = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 90000,
            'category_id' => $this->boothCategory->id,
            'account_id' => $this->janusAccount->id,
            'cabang_id' => $this->cabangJanus->cabang_id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => '2026-11-05',
            'source_type' => SessionReportFinancialService::SOURCE,
            'source_id' => (string) $cancelledReport->id,
        ]);

        // Case 6: Rekap APPROVED yang transaksinya sempat ter-soft-delete dengan penanda [REVERSED: ...]
        $reversedReport = SessionReport::create([
            'report_number' => 'SR-20261119-001',
            'report_date' => '2026-11-19',
            'cabang_id' => $this->cabangJanus->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'total_cash_amount' => 100000,
            'total_qris_amount' => 50000,
            'grand_total_amount' => 150000,
            'submitted_by' => $this->crew->karyawan_id,
            'approved_at' => Carbon::parse('2026-11-20'),
        ]);
        $trashedSystem = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 150000,
            'category_id' => $this->boothCategory->id,
            'account_id' => $this->janusAccount->id,
            'cabang_id' => $this->cabangJanus->cabang_id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => '2026-11-19',
            'description' => '[REVERSED: Approval dibatalkan] Rekap Sesi SR-20261119-001',
            'source_type' => SessionReportFinancialService::SOURCE,
            'source_id' => (string) $reversedReport->id,
        ]);
        $trashedSystem->delete();

        // Jalankan file migrasi rekonsiliasi secara langsung
        $migration = require database_path('migrations/2026_12_02_100000_backfill_and_reconcile_approved_session_reports_finance.php');
        $migration->up();

        // Verifikasi setiap kasus selesai diperbaiki
        $txNov17 = FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
            ->where('source_id', (string) $missingNov17->id)
            ->firstOrFail();
        $this->assertSame(315000, (int) $txNov17->amount);
        $this->assertSame('2026-11-17', $txNov17->transaction_date?->toDateString());
        $this->assertSame($this->janusAccount->id, $txNov17->account_id);
        $this->assertSame($this->boothCategory->id, $txNov17->category_id);
        $this->assertSame('Sasa Fatimah', $txNov17->submitted_by_name);

        $txExpress = FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)
            ->where('source_id', (string) $missingExpress->id)
            ->firstOrFail();
        $this->assertSame(805000, (int) $txExpress->amount);

        $this->assertSame(120000, (int) FinancialTransaction::where('source_type', SessionReportFinancialService::SOURCE)->where('source_id', '25')->firstOrFail()->amount);
        $this->assertSame('2026-10-30', $driftedTx->fresh()->transaction_date?->toDateString());
        $this->assertSame('Sasa Fatimah', $driftedTx->fresh()->submitted_by_name);
        $this->assertTrue($orphanTx->fresh()->trashed());
        $this->assertFalse($trashedSystem->fresh()->trashed());
        $this->assertSame(150000, (int) $trashedSystem->fresh()->amount);

        // Idempotency: jalankan migrasi ulang + artisan backfill -> total Janus Nov 2026 tetap exact Rp 465.000 (315k + 150k) tanpa duplikasi
        $migration->up();
        $this->artisan('keuangan:backfill-rekap-sesi')
            ->doesntExpectOutputToContain('SR-20261012-001')
            ->assertSuccessful();

        $novJanusSummary = app(KeuanganService::class)->summary(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
            null,
            $this->janusAccount->id
        );
        $this->assertSame(465000, $novJanusSummary['income']);

        $octJanusSummary = app(KeuanganService::class)->summary(
            Carbon::parse('2026-10-01'),
            Carbon::parse('2026-10-31'),
            null,
            $this->janusAccount->id
        );
        $this->assertSame(430000, $octJanusSummary['income']); // 120k (tgl 12) + 310k (tgl 30, tadinya salah tgl 31)
    }
}
