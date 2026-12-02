<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\RekapPerbulan;
use App\Filament\Widgets\DashboardRevenueChart;
use App\Filament\Widgets\RekapPerbulanDonutChart;
use App\Filament\Widgets\RekapPerbulanTrendChart;
use App\Filament\Widgets\SessionOverviewWidget;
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
use App\Models\Role;
use App\Models\SessionReport;
use App\Models\SessionTransaction;
use App\Services\KeuanganService;
use App\Services\RekapPerbulanService;
use App\Services\SessionCompensationFinancialService;
use App\Services\SessionCompensationService;
use App\Services\SessionReportFinancialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ExpressCompensationDashboardIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected Perusahaan $perusahaan;

    protected Cabang $janusCabang;

    protected Cabang $golioCabang;

    protected Cabang $expressSharingProfit;

    protected FinancialAccount $janusAccount;

    protected FinancialAccount $golioAccount;

    protected FinancialAccount $expressAccount;

    protected FinancialParentCategory $boothIncomeParent;

    protected FinancialParentCategory $otherIncomeParent;

    protected FinancialCategory $boothIncomeCategory;

    protected FinancialCategory $gantiRugiCategory;

    protected FinancialPaymentMethod $transferMethod;

    protected FinancialPaymentMethod $cashMethod;

    protected Karyawan $superAdmin;

    protected Karyawan $admin;

    protected Karyawan $supervisor;

    protected Karyawan $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $this->perusahaan = Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);

        $this->janusCabang = Cabang::create([
            'cabang_id' => 'C0004',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Newspaper Janus',
        ]);

        $this->golioCabang = Cabang::create([
            'cabang_id' => 'C0006',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Golio',
        ]);

        $this->expressSharingProfit = Cabang::create([
            'cabang_id' => 'C0008',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Express Sharing Profit',
        ]);

        $this->janusAccount = FinancialAccount::firstOrCreate(['name' => 'Janus'], ['is_active' => true, 'sort_order' => 1]);
        $this->golioAccount = FinancialAccount::firstOrCreate(['name' => 'Golio'], ['is_active' => true, 'sort_order' => 2]);
        $this->expressAccount = FinancialAccount::firstOrCreate(['name' => 'Photomate Express'], ['is_active' => true, 'sort_order' => 3]);

        $this->boothIncomeParent = FinancialParentCategory::firstOrCreate(
            ['name' => FinancialParentCategory::NAME_INCOME],
            ['is_active' => true],
        );

        // Kategori utama berbeda (bukan Pendapatan Booth) untuk membuktikan filter dashboard
        // tidak hanya bergantung pada parent 'Pendapatan Booth'.
        $this->otherIncomeParent = FinancialParentCategory::firstOrCreate(
            ['name' => 'Pendapatan Lainnya'],
            ['is_active' => true],
        );

        $this->boothIncomeCategory = FinancialCategory::firstOrCreate(
            ['name' => SessionReportFinancialService::CATEGORY_NAME, 'transaction_type' => FinancialCategory::TYPE_INCOME],
            ['parent_category_id' => $this->boothIncomeParent->id, 'is_active' => true],
        );
        $this->boothIncomeCategory->update(['parent_category_id' => $this->boothIncomeParent->id]);

        $this->gantiRugiCategory = FinancialCategory::firstOrCreate(
            ['name' => SessionCompensationFinancialService::CATEGORY_NAME, 'transaction_type' => FinancialCategory::TYPE_INCOME],
            ['parent_category_id' => $this->otherIncomeParent->id, 'is_active' => true],
        );

        $this->transferMethod = FinancialPaymentMethod::firstOrCreate(['name' => 'Transfer'], ['is_active' => true]);
        $this->cashMethod = FinancialPaymentMethod::firstOrCreate(['name' => 'Cash'], ['is_active' => true]);

        $perms = [
            'view_keuangan_dashboard',
            'view_keuangan_report',
            'print_keuangan_report',
            'view_session_compensation',
            'record_session_compensation_payment',
            'correct_session_compensation_payment',
        ];
        foreach ($perms as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R00']);
        $adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $supervisorRole = Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web'], ['role_id' => 'R02']);
        $crewRole = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);

        $superAdminRole->syncPermissions($perms);
        $adminRole->syncPermissions($perms);

        $this->superAdmin = $this->makeUser('SA01', 'Super Admin', $superAdminRole, 'sa@photomate.id', '9100000001');
        $this->admin = $this->makeUser('ADM01', 'Admin Finance', $adminRole, 'admin@photomate.id', '9100000002');
        $this->supervisor = $this->makeUser('SPV01', 'Supervisor', $supervisorRole, 'spv@photomate.id', '9100000003');
        $this->crew = $this->makeUser('CRW01', 'Crew', $crewRole, 'crew@photomate.id', '9100000004');
    }

    public function test_pendapatan_ganti_rugi_subcategory_terintegrasi_ke_komposisi_dan_grafik_tren_tanpa_mengubah_kategori_atau_duplikasi(): void
    {
        $txDate = Carbon::create(2026, 12, 2);
        $this->travelTo($txDate);
        $this->actingAs($this->superAdmin);

        // Data awal bulan Desember 2026 (Pendapatan Booth biasa):
        // Janus: Rp 3.000.000, Golio: Rp 2.000.000, Express: Rp 1.000.000 -> Total 6.000.000
        FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 3000000,
            'parent_category_id' => $this->boothIncomeParent->id,
            'category_id' => $this->boothIncomeCategory->id,
            'account_id' => $this->janusAccount->id,
            'cabang_id' => $this->janusCabang->cabang_id,
            'payment_method_id' => $this->cashMethod->id,
            'transaction_date' => '2026-12-01',
            'description' => 'Pendapatan Booth Janus Des',
        ]);

        FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 2000000,
            'parent_category_id' => $this->boothIncomeParent->id,
            'category_id' => $this->boothIncomeCategory->id,
            'account_id' => $this->golioAccount->id,
            'cabang_id' => $this->golioCabang->cabang_id,
            'payment_method_id' => $this->cashMethod->id,
            'transaction_date' => '2026-12-01',
            'description' => 'Pendapatan Booth Golio Des',
        ]);

        $expressReport = SessionReport::create([
            'report_number' => 'SR-EXP-DEC-01',
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'report_date' => '2026-12-01',
            'event_note' => 'Wedding Fair Desember',
            'event_date' => '2026-12-01',
            'status' => SessionReport::STATUS_APPROVED,
            'total_transactions' => 20,
            'total_sessions' => 30,
            'total_cash_amount' => 1000000,
            'grand_total_amount' => 1000000,
            'submitted_by' => $this->crew->karyawan_id,
            'approved_by' => $this->supervisor->karyawan_id,
            'approved_at' => now(),
        ]);

        // Juga ada ExpressEvent aktif di bulan Desember (kondisi yang sebelumnya menimpa income Express dari alokasi event saja)
        $expressEvent = ExpressEvent::create([
            'event_name' => 'Wedding Fair Desember',
            'operational_type' => ExpressEvent::TYPE_SHARING_PROFIT,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-01',
            'reconciliation_status' => ExpressEvent::RECON_FULLY_ALLOCATED,
            'hpp_status' => ExpressEvent::HPP_PENDING,
        ]);
        $recap = ExpressEventRecap::create([
            'express_event_id' => $expressEvent->id,
            'session_report_id' => $expressReport->id,
            'status' => ExpressEventRecap::STATUS_ACTIVE,
        ]);
        ExpressEventRecapAllocation::create([
            'express_event_recap_id' => $recap->id,
            'allocated_sessions' => 20,
            'allocated_sheets' => 30,
            'allocated_revenue' => 1000000,
        ]);

        FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 1000000,
            'parent_category_id' => $this->boothIncomeParent->id,
            'category_id' => $this->boothIncomeCategory->id,
            'account_id' => $this->expressAccount->id,
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'payment_method_id' => $this->cashMethod->id,
            'transaction_date' => '2026-12-01',
            'source_type' => SessionReportFinancialService::SOURCE,
            'source_id' => (string) $expressReport->id,
            'description' => 'Rekap Sesi Express Des',
        ]);

        // Snapshot SEBELUM Ganti Rugi dicatat: Janus 3jt (50%), Golio 2jt (33.3%), Express 1jt (16.7%)
        $rekapService = app(RekapPerbulanService::class);
        $beforeData = $rekapService->getReportData(2026, 12);
        $beforeDonut = $beforeData['donut_chart'];
        $beforeExpressIdx = array_search(RekapPerbulanService::BOOTH_EXPRESS, $beforeDonut['labels'], true);
        $this->assertSame(1000000, $beforeData['booth_table']['rows'][RekapPerbulanService::BOOTH_EXPRESS]['income']);
        $this->assertSame(round((1000000 / 6000000) * 100, 1), $beforeDonut['percentages'][$beforeExpressIdx]);
        $beforeExpressTrend = collect($beforeData['trend_chart']['datasets'])->firstWhere('label', RekapPerbulanService::BOOTH_EXPRESS)['data'];
        $this->assertSame(1000000, end($beforeExpressTrend));

        // 1. Catat transaksi Pendapatan Ganti Rugi Express Rp 630.000 (subkategori Pendapatan Ganti Rugi, akun Photomate Express)
        $gantiRugiTx = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 630000,
            'parent_category_id' => $this->otherIncomeParent->id,
            'category_id' => $this->gantiRugiCategory->id,
            'account_id' => $this->expressAccount->id,
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'payment_method_id' => $this->transferMethod->id,
            'transaction_date' => '2026-12-02',
            'description' => 'Pembayaran Ganti Rugi Wedding Fair Desember',
        ]);

        $countBefore = FinancialTransaction::count();

        // 2. Pastikan transaksi tetap 1 kali tercatat dan kategori aslinya TIDAK berubah
        $this->assertSame(1, FinancialTransaction::where('category_id', $this->gantiRugiCategory->id)->count());
        $this->assertSame(SessionCompensationFinancialService::CATEGORY_NAME, $gantiRugiTx->fresh()->category->name);
        $this->assertSame($this->otherIncomeParent->id, $gantiRugiTx->fresh()->parent_category_id);

        // 3. Jurnal Umum (KeuanganService) sinkron: Total income = 6.630.000
        $keuanganSummary = app(KeuanganService::class)->summary(
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-31'),
        );
        $this->assertSame(6630000, $keuanganSummary['income']);
        $this->assertSame(0, $keuanganSummary['expense']);
        $this->assertSame(6630000, $keuanganSummary['balance']);

        // 4 & 5 & 7. Dashboard Keuangan (RekapPerbulanService):
        // Express = 1.000.000 + 630.000 = 1.630.000; Janus = 3.000.000; Golio = 2.000.000
        $reportData = $rekapService->getReportData(2026, 12);

        $rows = $reportData['booth_table']['rows'];
        $this->assertSame(3000000, $rows[RekapPerbulanService::BOOTH_JANUS]['income']);
        $this->assertSame(2000000, $rows[RekapPerbulanService::BOOTH_GOLIO]['income']);
        $this->assertSame(1630000, $rows[RekapPerbulanService::BOOTH_EXPRESS]['income']);
        $this->assertSame(6630000, $reportData['booth_table']['total']['income']);

        // Persentase kontribusi: Janus 45.2%, Golio 30.2%, Express 24.6%
        $donut = $reportData['donut_chart'];
        $expressIdx = array_search(RekapPerbulanService::BOOTH_EXPRESS, $donut['labels'], true);
        $janusIdx = array_search(RekapPerbulanService::BOOTH_JANUS, $donut['labels'], true);
        $golioIdx = array_search(RekapPerbulanService::BOOTH_GOLIO, $donut['labels'], true);

        $this->assertSame(1630000, $donut['series'][$expressIdx]);
        $this->assertSame(round((1630000 / 6630000) * 100, 1), $donut['percentages'][$expressIdx]);
        $this->assertSame(round((3000000 / 6630000) * 100, 1), $donut['percentages'][$janusIdx]);
        $this->assertSame(round((2000000 / 6630000) * 100, 1), $donut['percentages'][$golioIdx]);

        // 6. Grafik Pendapatan 3 Booth Dibandingkan (bulan Desember = elemen terakhir/ke-6)
        $trend = $reportData['trend_chart'];
        $expressDataset = collect($trend['datasets'])->firstWhere('label', RekapPerbulanService::BOOTH_EXPRESS);
        $janusDataset = collect($trend['datasets'])->firstWhere('label', RekapPerbulanService::BOOTH_JANUS);
        $golioDataset = collect($trend['datasets'])->firstWhere('label', RekapPerbulanService::BOOTH_GOLIO);

        $this->assertSame(1630000, end($expressDataset['data']));
        $this->assertSame(3000000, end($janusDataset['data']));
        $this->assertSame(2000000, end($golioDataset['data']));

        // Verifikasi langsung Livewire widgets (RekapPerbulan, RekapPerbulanDonutChart, RekapPerbulanTrendChart, Dashboard)
        Livewire::test(RekapPerbulan::class)
            ->set('data.bulan', 12)
            ->set('data.tahun', 2026)
            ->assertSee('Rp 1.630.000')
            ->assertSee('Rp 6.630.000')
            ->assertSee('24.6%');

        $donutWidget = Livewire::test(RekapPerbulanDonutChart::class, ['month' => 12, 'year' => 2026]);
        $donutWidgetData = (new ReflectionMethod(RekapPerbulanDonutChart::class, 'getData'))->invoke($donutWidget->instance());
        $this->assertSame([3000000, 2000000, 1630000], $donutWidgetData['datasets'][0]['data']);

        $trendWidget = Livewire::test(RekapPerbulanTrendChart::class, ['month' => 12, 'year' => 2026]);
        $trendWidgetData = (new ReflectionMethod(RekapPerbulanTrendChart::class, 'getData'))->invoke($trendWidget->instance());
        $this->assertSame(1630000, end($trendWidgetData['datasets'][2]['data']));

        // Konsistensi penuh dengan Dashboard Utama, DashboardRevenueChart, & SessionOverviewWidget
        $dashboardMetrics = app(Dashboard::class)->getDashboardMetrics();
        $this->assertSame(6630000, $dashboardMetrics['revenue']);

        $dashChart = Livewire::test(DashboardRevenueChart::class);
        $dashChartData = (new ReflectionMethod(DashboardRevenueChart::class, 'getData'))->invoke($dashChart->instance());
        $this->assertSame(6630000, end($dashChartData['datasets'][0]['data']));

        Livewire::test(SessionOverviewWidget::class)->assertSee('6.630.000');

        // Export PDF Rekap Perbulan tetap sukses merender periode Desember 2026
        $this->get('/keuangan/rekap-perbulan/cetak?bulan=12&tahun=2026')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        // Tidak ada transaksi baru atau perubahan klasifikasi setelah dashboard dibuka
        $this->assertSame($countBefore, FinancialTransaction::count());
        $this->assertSame(SessionCompensationFinancialService::CATEGORY_NAME, $gantiRugiTx->fresh()->category->name);
    }

    public function test_pembayaran_ganti_rugi_tercatat_via_service_dan_legacy_source_type_masuk_dashboard_tanpa_duplikasi(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 2));
        $this->actingAs($this->admin);

        // Janus & Golio tetap terisolasi
        FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 2500000,
            'parent_category_id' => $this->boothIncomeParent->id,
            'category_id' => $this->boothIncomeCategory->id,
            'account_id' => $this->janusAccount->id,
            'cabang_id' => $this->janusCabang->cabang_id,
            'transaction_date' => '2026-12-01',
        ]);

        // 1. Express Sharing Profit dengan alokasi event + SessionCompensationService::recordPayment(630.000)
        $report = SessionReport::create([
            'report_number' => 'SR-ESP-COMP-01',
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'report_date' => '2026-12-01',
            'event_note' => 'Corporate Gathering Des',
            'event_date' => '2026-12-01',
            'status' => SessionReport::STATUS_APPROVED,
            'total_transactions' => 15,
            'total_sessions' => 30,
            'total_cash_amount' => 305000,
            'total_qris_amount' => 400000,
            'grand_total_amount' => 705000,
            'submitted_by' => $this->crew->karyawan_id,
            'approved_by' => $this->supervisor->karyawan_id,
            'approved_at' => now(),
        ]);
        $report->crews()->attach($this->crew->karyawan_id);
        SessionTransaction::create(['session_report_id' => $report->id, 'payment_method' => 'CASH', 'session_count' => 15, 'amount' => 305000]);
        SessionTransaction::create(['session_report_id' => $report->id, 'payment_method' => 'QRIS', 'session_count' => 15, 'amount' => 400000]);

        app(SessionReportFinancialService::class)->syncOnApproval($report, $this->supervisor);

        $event = ExpressEvent::create([
            'event_name' => 'Corporate Gathering Des',
            'operational_type' => ExpressEvent::TYPE_SHARING_PROFIT,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-01',
            'reconciliation_status' => ExpressEvent::RECON_FULLY_ALLOCATED,
            'hpp_status' => ExpressEvent::HPP_PENDING,
        ]);
        $recap = ExpressEventRecap::create([
            'express_event_id' => $event->id,
            'session_report_id' => $report->id,
            'status' => ExpressEventRecap::STATUS_ACTIVE,
        ]);
        ExpressEventRecapAllocation::create([
            'express_event_recap_id' => $recap->id,
            'allocated_sessions' => 15,
            'allocated_sheets' => 30,
            'allocated_revenue' => 705000,
        ]);

        // Catat pembayaran ganti rugi Rp 630.000
        app(SessionCompensationService::class)->recordPayment($report->fresh(), $this->admin, [
            'amount' => 630000,
            'payment_date' => '2026-12-02',
            'payment_method_id' => $this->transferMethod->id,
            'paid_by' => 'Panitia Gathering',
        ]);

        // Juga simulasikan adanya 1 transaksi legacy source_type = session_compensation_payment (jika belum termigrasi) di bulan lalu (2026-10)
        FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 630000,
            'parent_category_id' => null,
            'category_id' => $this->gantiRugiCategory->id,
            'account_id' => $this->expressAccount->id,
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'payment_method_id' => $this->transferMethod->id,
            'transaction_date' => '2026-10-15',
            'source_type' => SessionCompensationFinancialService::SOURCE,
            'source_id' => '999',
            'description' => 'Legacy Ganti Rugi Oktober',
        ]);

        // Pastikan total transaksi di Transaksi Keuangan hanya 1 untuk Des (1.335k Express + 2.500k Janus) + 1 Okt (630k)
        $this->assertSame(3, FinancialTransaction::count());

        $service = app(RekapPerbulanService::class);
        $decData = $service->getReportData(2026, 12);

        // Des Express tepat 1.335.000 (tidak dobel antara FinancialTransaction & ExpressEventAllocation!), Janus tepat 2.500.000
        $this->assertSame(1335000, $decData['booth_table']['rows'][RekapPerbulanService::BOOTH_EXPRESS]['income']);
        $this->assertSame(2500000, $decData['booth_table']['rows'][RekapPerbulanService::BOOTH_JANUS]['income']);

        // Trend Des (index 5) = 1.335.000, Trend Okt (index 3) = 630.000
        $expressTrend = collect($decData['trend_chart']['datasets'])
            ->firstWhere('label', RekapPerbulanService::BOOTH_EXPRESS)['data'];
        $this->assertSame(630000, $expressTrend[3]); // Oktober 2026
        $this->assertSame(1335000, $expressTrend[5]); // Desember 2026

        // Filter periode bulan Oktober menampilkan 630.000 pada Komposisi Pendapatan & Summary
        $octData = $service->getReportData(2026, 10);
        $this->assertSame(630000, $octData['booth_table']['rows'][RekapPerbulanService::BOOTH_EXPRESS]['income']);
        $this->assertSame(630000, $octData['donut_chart']['series'][array_search(RekapPerbulanService::BOOTH_EXPRESS, $octData['donut_chart']['labels'], true)]);

        // Perubahan transaksi pada periode sebelumnya (Okt 630.000 -> 800.000) langsung tercermin saat periode dipilih kembali
        FinancialTransaction::where('source_type', SessionCompensationFinancialService::SOURCE)
            ->update(['amount' => 800000]);

        $octRefreshed = $service->getReportData(2026, 10);
        $decRefreshed = $service->getReportData(2026, 12);
        $expressTrendRefreshed = collect($decRefreshed['trend_chart']['datasets'])
            ->firstWhere('label', RekapPerbulanService::BOOTH_EXPRESS)['data'];

        $this->assertSame(800000, $octRefreshed['booth_table']['rows'][RekapPerbulanService::BOOTH_EXPRESS]['income']);
        $this->assertSame(800000, $expressTrendRefreshed[3]);
    }

    protected function makeUser(string $id, string $name, Role $role, string $email, string $nik): Karyawan
    {
        $user = Karyawan::create([
            'karyawan_id' => $id,
            'role_id' => $role->role_id,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'cabang_id' => $this->expressSharingProfit->cabang_id,
            'nama_lengkap' => $name,
            'nik' => $nik,
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1993-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
            'status_akun' => 'Aktif',
        ]);

        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }
}
