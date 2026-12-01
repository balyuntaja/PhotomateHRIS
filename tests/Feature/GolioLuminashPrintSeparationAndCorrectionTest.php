<?php

namespace Tests\Feature;

use App\Filament\Resources\SessionHistoryResource\Pages\ListSessionHistories;
use App\Filament\Resources\SessionReportResource;
use App\Filament\Resources\SessionReportResource\Pages\CreateSessionReport;
use App\Filament\Resources\SessionReportResource\Pages\ViewSessionReport;
use App\Models\ApprovalLog;
use App\Models\BoothHppAuditLog;
use App\Models\BoothSessionHpp;
use App\Models\BoothSessionHppSetting;
use App\Models\Cabang;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialTransaction;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\InventoryTransaction;
use App\Models\Karyawan;
use App\Models\LuminashImportBatch;
use App\Models\LuminashImportRow;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Models\SessionReport;
use App\Models\SessionTransaction;
use App\Services\BoothHppService;
use App\Services\GolioLuminashCorrectionService;
use App\Services\HppDashboardService;
use App\Services\LuminashImportService;
use App\Services\PricingService;
use App\Services\RekapPerbulanService;
use App\Services\SessionReportFinancialService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GolioLuminashPrintSeparationAndCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected Perusahaan $perusahaan;

    protected Cabang $cabangGolio;

    protected Cabang $cabangExpress;

    protected FinancialCategory $incomeCategory;

    protected FinancialAccount $golioAccount;

    protected Karyawan $admin;

    protected Karyawan $crew;

    protected InventoryItem $photoPaper;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->perusahaan = Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);

        $this->cabangGolio = Cabang::create([
            'cabang_id' => 'C0010',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Golio',
            'alamat' => 'Golio Booth',
        ]);

        $this->cabangExpress = Cabang::create([
            'cabang_id' => 'C0005',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Express Sharing Profit',
            'alamat' => 'Express',
        ]);

        $this->incomeCategory = FinancialCategory::where('name', SessionReportFinancialService::CATEGORY_NAME)
            ->where('transaction_type', FinancialTransaction::TYPE_INCOME)
            ->firstOrFail();

        $this->golioAccount = FinancialAccount::where('name', LuminashImportService::ACCOUNT_NAME)->firstOrFail();

        FinancialParentCategory::firstOrCreate(['name' => 'Persediaan'], ['is_active' => true]);

        BoothSessionHppSetting::updateOrCreate(
            ['booth_type' => BoothSessionHpp::BOOTH_GOLIO],
            ['default_rate_per_sheet' => 8000]
        );

        $this->photoPaper = InventoryItem::create([
            'kode_barang' => 'KF-4R',
            'nama_barang' => 'Kertas Foto',
            'kategori' => 'Kertas Foto',
            'satuan' => 'lembar',
            'min_stok_default' => 50,
            'is_active' => true,
        ]);

        InventoryStock::create([
            'inventory_item_id' => $this->photoPaper->id,
            'cabang_id' => $this->cabangGolio->cabang_id,
            'jumlah' => 200,
            'min_stok' => 50,
        ]);

        $this->admin = $this->makeUser('K0001', 'Super Admin', 'R09', 'sa@photomate.id', [
            'super_admin',
            'view_any_keuangan_transaction',
            'create_keuangan_transaction',
            'view_booth_hpp',
            'manage_booth_hpp',
            'confirm_booth_hpp',
            'post_booth_hpp',
            'view_keuangan_report',
        ]);

        $this->crew = $this->makeUser('K0007', 'Crew Golio', 'R07', 'crew.golio@photomate.id', []);
    }

    public function test_skenario_semua_transaksi_satu_lembar(): void
    {
        $this->actingAs($this->admin);

        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $rows[] = $this->csvRow(
                sprintf('2026112010%04d', $i),
                '20 Nov 2026 10:' . str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT),
                '25000.0',
                '1',
                '0'
            );
        }

        $batch = $this->importRows('skenario-1.csv', $rows);

        $this->assertSame(20, $batch->imported_count);
        $this->assertSame(20, $batch->total_prints);
        $this->assertSame(0, $batch->total_extra_prints);
        $this->assertSame(20, $batch->total_sheets);

        $report = SessionReport::firstOrFail();
        $this->assertSame(20, $report->total_transactions);
        $this->assertSame(20, $report->total_sessions);
        $this->assertSame(500000, (int) $report->grand_total_amount);

        $hpp = BoothSessionHpp::where('session_report_id', $report->id)->firstOrFail();
        $this->assertSame(20, $hpp->total_sessions);
        $this->assertSame(20, $hpp->total_sheets);
        $this->assertSame(160000.0, (float) $hpp->total_hpp);
    }

    public function test_skenario_kasus_29_november_dan_dua_extra_prints_baik_via_print_count_maupun_extra_prints(): void
    {
        $this->actingAs($this->admin);

        // Varian A: Format aktual CSV Luminash tanggal 29 Nov 2026
        // 18 transaksi @ Rp25.000 (Print Count=1, Extra=0) + 2 transaksi @ Rp40.000 (Print Count=2, Extra=0)
        $rowsNov29 = [];
        for ($i = 1; $i <= 18; $i++) {
            $rowsNov29[] = $this->csvRow(
                sprintf('2026112901%04d', $i),
                '29 Nov 2026 18:' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                '25000.0',
                '1',
                '0'
            );
        }
        $rowsNov29[] = $this->csvRow('20261129130515699', '29 Nov 2026 13:06', '40000.0', '2', '0');
        $rowsNov29[] = $this->csvRow('20261129124947796', '29 Nov 2026 12:50', '40000.0', '2', '0');

        $batchA = $this->importRows('nov29-actual.csv', $rowsNov29);

        $this->assertSame(20, $batchA->imported_count);
        $this->assertSame(22, $batchA->total_sheets);
        $this->assertSame(530000, $batchA->total_imported_amount);

        $reportA = SessionReport::whereDate('report_date', '2026-11-29')->firstOrFail();
        $this->assertSame(20, $reportA->total_transactions);
        $this->assertSame(22, $reportA->total_sessions);
        $this->assertSame(22, $reportA->totalSheetCount());
        $this->assertSame(20, $reportA->totalSessionCount());
        $this->assertSame(530000, (int) $reportA->grand_total_amount);

        // Pastikan '0' di Extra Prints tidak berubah jadi null oleh PHP falsy bug
        $this->assertSame(
            0,
            LuminashImportRow::where('order_id', '20261129130515699')->value('extra_prints')
        );

        // Recalculate ulang tidak boleh menimpa Rp40.000 menjadi 1 lembar
        app(PricingService::class)->recalculateReport($reportA);
        $reportA->refresh();
        $this->assertSame(20, $reportA->total_transactions);
        $this->assertSame(22, $reportA->total_sessions);

        // Sinkronisasi Manajemen HPP dan Rekap Perbulan menggunakan 22 lembar
        $hppA = BoothSessionHpp::where('session_report_id', $reportA->id)->firstOrFail();
        $this->assertSame(20, $hppA->total_sessions);
        $this->assertSame(22, $hppA->total_sheets);
        $this->assertSame(176000.0, (float) $hppA->total_hpp);

        // Varian B: Extra Prints tercatat terpisah (Print Count=1, Extra Prints=1 pada 2 transaksi)
        $rowsExtraColumn = [];
        for ($i = 1; $i <= 18; $i++) {
            $rowsExtraColumn[] = $this->csvRow(
                sprintf('2026113001%04d', $i),
                '30 Nov 2026 15:' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                '25000.0',
                '1',
                '0'
            );
        }
        $rowsExtraColumn[] = $this->csvRow('20261130019901', '30 Nov 2026 19:01', '40000.0', '1', '1');
        $rowsExtraColumn[] = $this->csvRow('20261130019902', '30 Nov 2026 19:02', '40000.0', '1', '1');

        $batchB = $this->importRows('nov30-extra.csv', $rowsExtraColumn);
        $this->assertSame(20, $batchB->imported_count);
        $this->assertSame(20, $batchB->total_prints);
        $this->assertSame(2, $batchB->total_extra_prints);
        $this->assertSame(22, $batchB->total_sheets);

        $reportB = SessionReport::whereDate('report_date', '2026-11-30')->firstOrFail();
        $this->assertSame(20, $reportB->total_transactions);
        $this->assertSame(22, $reportB->total_sessions);

        // HppDashboardService & RekapPerbulanService menjumlah kedua hari: 40 sesi, 44 lembar
        $hppSummary = app(HppDashboardService::class)->getSummary(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30')
        );
        $this->assertSame(40, $hppSummary['branches']['Golio']['total_sessions']);
        $this->assertSame(44, $hppSummary['branches']['Golio']['total_sheets']);

        $sessionStats = app(RekapPerbulanService::class)->getSessionStats(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30')
        );
        $this->assertSame(40, $sessionStats[RekapPerbulanService::BOOTH_GOLIO]['sesi']);
        $this->assertSame(44, $sessionStats[RekapPerbulanService::BOOTH_GOLIO]['lembar']);
    }

    public function test_skenario_lima_extra_prints_dan_sesi_vs_lembar_berbeda(): void
    {
        $this->actingAs($this->admin);

        // Skenario 3: 20 transaksi dengan total 5 extra prints => 20 sesi, 25 lembar
        $rowsFiveExtra = [];
        for ($i = 1; $i <= 15; $i++) {
            $rowsFiveExtra[] = $this->csvRow(sprintf('20261121%04d', $i), '21 Nov 2026 12:00', '25000.0', '1', '0');
        }
        for ($i = 16; $i <= 20; $i++) {
            $rowsFiveExtra[] = $this->csvRow(sprintf('20261121%04d', $i), '21 Nov 2026 13:00', '40000.0', '1', '1');
        }

        $batch5 = $this->importRows('lima-extra.csv', $rowsFiveExtra);
        $this->assertSame(20, $batch5->imported_count);
        $this->assertSame(25, $batch5->total_sheets);

        $report21 = SessionReport::whereDate('report_date', '2026-11-21')->firstOrFail();
        $this->assertSame(20, $report21->total_transactions);
        $this->assertSame(25, $report21->total_sessions);

        // Skenario 4: 15 transaksi masing-masing 2 lembar (1 base + 1 extra) => 15 sesi, 30 lembar
        $rowsDiff = [];
        for ($i = 1; $i <= 15; $i++) {
            $rowsDiff[] = $this->csvRow(sprintf('20261122%04d', $i), '22 Nov 2026 14:00', '40000.0', '1', '1');
        }

        $batch15 = $this->importRows('beda-sesi-lembar.csv', $rowsDiff);
        $this->assertSame(15, $batch15->imported_count);
        $this->assertSame(30, $batch15->total_sheets);

        $report22 = SessionReport::whereDate('report_date', '2026-11-22')->firstOrFail();
        $this->assertSame(15, $report22->total_transactions);
        $this->assertSame(30, $report22->total_sessions);
    }

    public function test_kolom_total_prints_eksplisit_digunakan_jika_tersedia_tanpa_menghitung_ulang(): void
    {
        $this->actingAs($this->admin);

        $path = $this->storeCsv(
            'with-total-prints.csv',
            [
                ['202611250001', '25 Nov 2026 10:00', 'BOOTH_1', 'QRIS', 'qris', '55000.0', '1', '2', '3', 'Complete', 'Golio 1', '-', '', 'No', 'https://media.luminash.id/s/1'],
            ],
            ['Order ID', 'Timestamp', 'Booth Name', 'Payment Method', 'Payment Type', 'Amount', 'Print Count', 'Extra Prints', 'Total Prints', 'Status', 'Frame Name', 'Voucher Code', 'Email', 'Consent', 'QR URL']
        );

        $batch = app(LuminashImportService::class)->import($path, 'local', $this->admin);

        $this->assertSame(1, $batch->imported_count);
        $this->assertSame(3, $batch->total_sheets);

        $report = SessionReport::firstOrFail();
        $this->assertSame(1, $report->total_transactions);
        $this->assertSame(3, $report->total_sessions);
    }

    public function test_baris_tanpa_data_jumlah_cetak_tidak_ditebak_dari_nominal(): void
    {
        $this->actingAs($this->admin);

        $path = $this->storeCsv('tanpa-print-count.csv', [
            $this->csvRow('202611260001', '26 Nov 2026 10:00', '40000.0', '', ''),
        ]);

        $batch = app(LuminashImportService::class)->import($path, 'local', $this->admin);

        $this->assertSame(0, $batch->imported_count);
        $this->assertSame(1, $batch->invalid_count);
        $this->assertStringContainsString('Print Count', (string) LuminashImportRow::firstOrFail()->reason);
        $this->assertDatabaseCount('session_reports', 0);
    }

    public function test_koreksi_data_historis_golio_idempoten_dan_sinkron_hpp_serta_inventory_delta(): void
    {
        $this->actingAs($this->admin);

        // Siapkan 1 rekap Golio historis tanggal 29 Nov 2026 dengan bug lama: 20 sesi -> tercatat 20 lembar (seharusnya 22)
        $batch = LuminashImportBatch::create([
            'file_name' => 'histori-29-nov.csv',
            'cabang_id' => $this->cabangGolio->cabang_id,
            'imported_by' => $this->admin->karyawan_id,
            'period_start' => '2026-11-29',
            'period_end' => '2026-11-29',
            'total_rows' => 20,
            'imported_count' => 20,
            'session_report_count' => 1,
            'total_imported_amount' => 530000,
        ]);

        $report = SessionReport::create([
            'report_number' => 'SR-20261129-GOL01',
            'report_date' => '2026-11-29',
            'cabang_id' => $this->cabangGolio->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'submitted_by' => $this->admin->karyawan_id,
            'approved_at' => now()->subDay(),
            'total_transactions' => 20,
            'total_sessions' => 20, // Bug historis: 20 padahal 22
            'total_qris_sessions' => 20,
            'total_qris_transactions' => 20,
            'total_qris_amount' => 530000,
            'grand_total_amount' => 530000,
            'event_note' => 'Impor Luminash CSV: histori-29-nov.csv',
        ]);
        $report->crews()->attach([$this->crew->karyawan_id]);

        for ($i = 1; $i <= 20; $i++) {
            $isTwoPrint = $i <= 2;
            $orderId = $isTwoPrint ? "20261129400{$i}" : sprintf('20261129250%02d', $i);
            $amount = $isTwoPrint ? 40000 : 25000;
            $actualPrintCount = $isTwoPrint ? 2 : 1;

            SessionTransaction::create([
                'session_report_id' => $report->id,
                'payment_method' => 'QRIS',
                'session_count' => 1, // Bug lama: Rp40.000 tercatat 1 lembar
                'amount' => $amount,
                'notes' => "Luminash · Order {$orderId} · {$actualPrintCount} cetak",
            ]);

            LuminashImportRow::create([
                'batch_id' => $batch->id,
                'order_id' => $orderId,
                'transaction_at' => '2026-11-29 19:00:00',
                'booth_name' => 'Photomate',
                'payment_method' => 'QRIS',
                'amount' => $amount,
                'print_count' => $actualPrintCount,
                'extra_prints' => null, // Simulasi bug '0' menjadi null
                'source_status' => 'Complete',
                'result' => LuminashImportRow::RESULT_IMPORTED,
                'session_report_id' => $report->id,
                'raw_payload' => ['print_count' => (string) $actualPrintCount, 'extra_prints' => '0'],
            ]);
        }

        // HPP lama juga mencatat 20 lembar (Rp160.000, seharusnya 22 * 8.000 = Rp176.000)
        $hpp = BoothSessionHpp::create([
            'session_report_id' => $report->id,
            'booth_type' => BoothSessionHpp::BOOTH_GOLIO,
            'cabang_id' => $this->cabangGolio->cabang_id,
            'report_date' => '2026-11-29',
            'total_sheets' => 20,
            'total_sessions' => 20,
            'revenue' => 530000,
            'hpp_rate_per_sheet' => 8000,
            'total_hpp' => 160000,
            'status' => BoothSessionHpp::STATUS_CALCULATED,
            'reconciliation_status' => BoothSessionHpp::RECON_BALANCED,
        ]);

        // Siapkan 1 rekap Golio tanpa data sumber CSV agar dipastikan TIDAK ditebak & ditandai manual
        $missingSourceReport = SessionReport::create([
            'report_number' => 'SR-20261110-GOL99',
            'report_date' => '2026-11-10',
            'cabang_id' => $this->cabangGolio->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'submitted_by' => $this->admin->karyawan_id,
            'approved_at' => now()->subDays(10),
            'total_transactions' => 5,
            'total_sessions' => 5,
            'total_qris_amount' => 125000,
            'grand_total_amount' => 125000,
        ]);
        SessionTransaction::create([
            'session_report_id' => $missingSourceReport->id,
            'payment_method' => 'QRIS',
            'session_count' => 5,
            'amount' => 125000,
            'notes' => 'Transaksi tanpa link Order Luminash',
        ]);

        // Simulasikan bila ada rekap historis yang SUDAH memiliki transaksi ledger stok terhubung (20 lembar keluar)
        InventoryTransaction::create([
            'nomor_transaksi' => 'INV-20261129-HIST01',
            'idempotency_key' => "sr-{$report->id}-seq-1",
            'session_report_id' => $report->id,
            'reference_type' => InventoryTransaction::REFERENCE_SESSION_REPORT,
            'reference_number' => $report->report_number,
            'tanggal_transaksi' => '2026-11-29',
            'jenis_transaksi' => InventoryTransaction::TYPE_OUT,
            'inventory_item_id' => $this->photoPaper->id,
            'cabang_id' => $this->cabangGolio->cabang_id,
            'jumlah' => 20,
            'stok_sebelum' => 200,
            'stok_sesudah' => 180,
            'alasan' => 'Pemotongan historis sebelum koreksi',
            'user_id' => $this->admin->karyawan_id,
            'user_name' => $this->admin->nama_lengkap,
        ]);
        InventoryStock::where('cabang_id', $this->cabangGolio->cabang_id)
            ->where('inventory_item_id', $this->photoPaper->id)
            ->update(['jumlah' => 180]);

        $originalApprovedAt = $report->approved_at?->toDateTimeString();

        // 1. Dry run: tidak mengubah database
        $this->artisan('golio:audit-and-correct-sheets', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(20, $report->fresh()->total_sessions);
        $this->assertSame(20, $hpp->fresh()->total_sheets);
        $this->assertSame(180, (int) InventoryStock::where('cabang_id', $this->cabangGolio->cabang_id)->value('jumlah'));

        // 2. Eksekusi koreksi pertama
        $this->artisan('golio:audit-and-correct-sheets', ['--actor' => $this->admin->karyawan_id])
            ->assertSuccessful();

        $report->refresh();
        $hpp->refresh();
        $batch->refresh();

        $this->assertSame('SR-20261129-GOL01', $report->report_number);
        $this->assertSame(SessionReport::STATUS_APPROVED, $report->status);
        $this->assertSame($originalApprovedAt, $report->approved_at?->toDateTimeString());
        $this->assertSame(530000, (int) $report->grand_total_amount);
        $this->assertSame(20, $report->total_transactions);
        $this->assertSame(22, $report->total_sessions);
        $this->assertSame(22, $report->total_qris_sessions);
        $this->assertSame(20, $report->total_qris_transactions);
        $this->assertFalse($report->needs_manual_sheet_verification);
        $this->assertTrue($report->crews()->where('karyawan.karyawan_id', $this->crew->karyawan_id)->exists());

        // Manajemen HPP ikut tersinkron ke 22 lembar & Rp176.000
        $this->assertSame(22, $hpp->total_sheets);
        $this->assertSame(20, $hpp->total_sessions);
        $this->assertSame(176000.0, (float) $hpp->total_hpp);
        $this->assertDatabaseHas('booth_hpp_audit_logs', [
            'booth_session_hpp_id' => $hpp->id,
            'action' => 'sheets_synced',
        ]);

        // Inventory bertaut menyesuaikan HANYA selisih 2 lembar (180 -> 178), tanpa menduplikasi 20 lembar awal
        $this->assertSame(178, (int) InventoryStock::where('cabang_id', $this->cabangGolio->cabang_id)->value('jumlah'));
        $this->assertSame(2, InventoryTransaction::where('session_report_id', $report->id)->count());
        $deltaTx = InventoryTransaction::where('session_report_id', $report->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(InventoryTransaction::TYPE_OUT, $deltaTx->jenis_transaksi);
        $this->assertSame(2, $deltaTx->jumlah);
        $this->assertSame(180, $deltaTx->stok_sebelum);
        $this->assertSame(178, $deltaTx->stok_sesudah);

        // Batch historis terisi ringkasan cetak
        $this->assertSame(22, $batch->total_sheets);

        // Rekap tanpa data sumber tidak ditebak dan ditandai pemeriksaan manual
        $missingSourceReport->refresh();
        $this->assertSame(5, $missingSourceReport->total_sessions);
        $this->assertTrue($missingSourceReport->needs_manual_sheet_verification);
        $this->assertSame('HAS_ISSUE', $missingSourceReport->validation_status);

        // 3. Eksekusi ulang (idempotency check): tidak menggandakan perubahan maupun log
        $logCountBefore = ApprovalLog::count();
        $hppLogCountBefore = BoothHppAuditLog::count();
        $invCountBefore = InventoryTransaction::count();

        $this->artisan('golio:audit-and-correct-sheets', ['--actor' => $this->admin->karyawan_id])
            ->assertSuccessful();

        $this->assertSame($logCountBefore, ApprovalLog::count());
        $this->assertSame($hppLogCountBefore, BoothHppAuditLog::count());
        $this->assertSame($invCountBefore, InventoryTransaction::count());
        $this->assertSame(178, (int) InventoryStock::where('cabang_id', $this->cabangGolio->cabang_id)->value('jumlah'));
    }

    public function test_hpp_posted_ditandai_unbalanced_tanpa_mengubah_jurnal_otomatis_saat_koreksi(): void
    {
        $this->actingAs($this->admin);

        $batch = LuminashImportBatch::create([
            'file_name' => 'posted.csv',
            'cabang_id' => $this->cabangGolio->cabang_id,
            'imported_by' => $this->admin->karyawan_id,
            'total_rows' => 1,
            'imported_count' => 1,
            'session_report_count' => 1,
            'total_imported_amount' => 40000,
        ]);

        $report = SessionReport::create([
            'report_number' => 'SR-20261128-POST1',
            'report_date' => '2026-11-28',
            'cabang_id' => $this->cabangGolio->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'submitted_by' => $this->admin->karyawan_id,
            'approved_at' => now(),
            'total_transactions' => 1,
            'total_sessions' => 1,
            'total_qris_amount' => 40000,
            'grand_total_amount' => 40000,
        ]);

        SessionTransaction::create([
            'session_report_id' => $report->id,
            'payment_method' => 'QRIS',
            'session_count' => 1,
            'amount' => 40000,
            'notes' => 'Luminash · Order 202611289999',
        ]);

        LuminashImportRow::create([
            'batch_id' => $batch->id,
            'order_id' => '202611289999',
            'transaction_at' => '2026-11-28 12:00:00',
            'payment_method' => 'QRIS',
            'amount' => 40000,
            'print_count' => 2,
            'extra_prints' => 0,
            'source_status' => 'Complete',
            'result' => LuminashImportRow::RESULT_IMPORTED,
            'session_report_id' => $report->id,
        ]);

        $hpp = BoothSessionHpp::create([
            'session_report_id' => $report->id,
            'booth_type' => BoothSessionHpp::BOOTH_GOLIO,
            'cabang_id' => $this->cabangGolio->cabang_id,
            'report_date' => '2026-11-28',
            'total_sheets' => 1,
            'total_sessions' => 1,
            'revenue' => 40000,
            'hpp_rate_per_sheet' => 8000,
            'total_hpp' => 8000,
            'status' => BoothSessionHpp::STATUS_POSTED,
            'reconciliation_status' => BoothSessionHpp::RECON_BALANCED,
        ]);

        app(GolioLuminashCorrectionService::class)->auditAndCorrect(dryRun: false, actor: $this->admin);

        $this->assertSame(2, $report->fresh()->total_sessions);
        $hpp->refresh();
        $this->assertSame(BoothSessionHpp::RECON_UNBALANCED, $hpp->reconciliation_status);
        $this->assertSame(8000.0, (float) $hpp->total_hpp);
        $this->assertDatabaseHas('booth_hpp_audit_logs', [
            'booth_session_hpp_id' => $hpp->id,
            'action' => 'sheets_mismatch_posted',
        ]);
    }

    public function test_tampilan_ui_memisahkan_total_sesi_dan_total_lembar_golio_dan_express_tidak_berubah(): void
    {
        $this->actingAs($this->admin);

        $rows = [];
        for ($i = 1; $i <= 18; $i++) {
            $rows[] = $this->csvRow(sprintf('2026112988%02d', $i), '29 Nov 2026 10:00', '25000.0', '1', '0');
        }
        $rows[] = $this->csvRow('202611298891', '29 Nov 2026 11:00', '40000.0', '2', '0');
        $rows[] = $this->csvRow('202611298892', '29 Nov 2026 12:00', '40000.0', '1', '1');

        $content = $this->csvContent($rows);

        // Preview di halaman CreateSessionReport memisahkan Total Sesi & Total Lembar Cetak
        Livewire::test(CreateSessionReport::class)
            ->set('data.cabang_id', $this->cabangGolio->cabang_id)
            ->set('data.crews', [$this->crew->karyawan_id])
            ->set('luminashUpload', UploadedFile::fake()->createWithContent('nov29.csv', $content))
            ->call('validasiLuminash')
            ->assertSet('luminashPreviewSummary.imported', 20)
            ->assertSet('luminashPreviewSummary.total_sessions', 20)
            ->assertSet('luminashPreviewSummary.total_sheets', 22)
            ->assertSee('Total Sesi (Lolos Impor)')
            ->assertSee('Total Lembar Cetak')
            ->assertSee('20 sesi')
            ->assertSee('22 lembar')
            ->call('importLuminash')
            ->assertSee('20 sesi')
            ->assertSee('22 lembar');

        $golioReport = SessionReport::where('cabang_id', $this->cabangGolio->cabang_id)->firstOrFail();

        // ListSessionReports, ListSessionHistories, & ViewSessionReport menampilkan 20 sesi dan 22 lembar terpisah
        Livewire::test(SessionReportResource\Pages\ListSessionReports::class)
            ->assertSee('20 sesi')
            ->assertSee('22 lembar');

        Livewire::test(ListSessionHistories::class)
            ->assertSee('20 sesi')
            ->assertSee('22 lembar');

        Livewire::test(ViewSessionReport::class, ['record' => $golioReport->getKey()])
            ->assertSee('Total Sesi')
            ->assertSee('Total Lembar')
            ->assertSee('20 Sesi')
            ->assertSee('22 Lembar')
            ->assertSee('Jumlah Lembar');

        // Cabang Express Sharing Profit tetap memakai aturan PricingService (Rp45.000 = 2 lembar)
        $expressReport = SessionReport::create([
            'report_date' => '2026-11-29',
            'cabang_id' => $this->cabangExpress->cabang_id,
            'status' => SessionReport::STATUS_DRAFT,
            'submitted_by' => $this->crew->karyawan_id,
            'event_note' => 'Event Express Test',
        ]);
        $expressReport->crews()->attach([$this->crew->karyawan_id]);

        SessionTransaction::create([
            'session_report_id' => $expressReport->id,
            'payment_method' => 'CASH',
            'session_count' => 1,
            'amount' => 45000,
        ]);

        app(PricingService::class)->recalculateReport($expressReport);
        $expressReport->refresh();

        $this->assertSame(1, $expressReport->total_transactions);
        $this->assertSame(2, $expressReport->total_sessions);
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     */
    protected function importRows(string $name, array $rows): LuminashImportBatch
    {
        $path = $this->storeCsv($name, $rows);

        return app(LuminashImportService::class)->import($path, 'local', $this->admin, $name, [$this->crew->karyawan_id]);
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, string>|null  $headers
     */
    protected function csvContent(array $rows, ?array $headers = null): string
    {
        $headers ??= [
            'Order ID', 'Timestamp', 'Booth Name', 'Payment Method', 'Payment Type', 'Amount',
            'Print Count', 'Extra Prints', 'Status', 'Frame Name', 'Voucher Code', 'Email', 'Consent', 'QR URL',
        ];

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);

        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, string>|null  $headers
     */
    protected function storeCsv(string $name, array $rows, ?array $headers = null): string
    {
        $path = 'luminash-imports/' . $name;
        Storage::disk('local')->put($path, $this->csvContent($rows, $headers));

        return $path;
    }

    /**
     * @return array<int, string>
     */
    protected function csvRow(
        string $orderId,
        string $timestamp,
        string $amount,
        string $printCount,
        string $extraPrints,
        string $status = 'Complete',
        string $paymentMethod = 'QRIS',
    ): array {
        return [
            $orderId,
            $timestamp,
            'Photomate',
            $paymentMethod,
            strtolower($paymentMethod),
            $amount,
            $printCount,
            $extraPrints,
            $status,
            'Golio Frame',
            '-',
            '',
            'No',
            'https://media.luminash.id/session/' . $orderId,
        ];
    }

    /**
     * @param  array<int, string>  $permissions
     */
    protected function makeUser(
        string $karyawanId,
        string $roleName,
        string $roleId,
        string $email,
        array $permissions
    ): Karyawan {
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web'], ['role_id' => $roleId]);
        $role->syncPermissions($permissions);

        $user = Karyawan::create([
            'karyawan_id' => $karyawanId,
            'role_id' => $roleId,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nik' => str_pad((string) crc32($karyawanId), 12, '0', STR_PAD_LEFT),
            'nama_lengkap' => $roleName,
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
        ]);

        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }
}
