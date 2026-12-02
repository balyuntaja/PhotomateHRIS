<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Widgets\DashboardRevenueChart;
use App\Models\Cabang;
use App\Models\ExpressEvent;
use App\Models\ExpressEventInvoice;
use App\Models\ExpressEventRecapAllocation;
use App\Models\FinancialTransaction;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Models\SessionReport;
use App\Services\ExpressEventSyncService;
use App\Services\InvoiceFinancialService;
use App\Services\InvoiceSummaryService;
use App\Services\KeuanganService;
use App\Services\RekapPerbulanService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InvoiceRoleDateValidationAndDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private const INVOICE_PERMISSIONS = [
        'view_any_invoice',
        'view_invoice',
        'create_invoice',
        'update_invoice',
        'delete_invoice',
        'delete_any_invoice',
        'force_delete_invoice',
        'force_delete_any_invoice',
        'restore_invoice',
        'restore_any_invoice',
        'replicate_invoice',
        'reorder_invoice',
    ];

    protected Perusahaan $perusahaan;

    protected Cabang $cabangSewa;

    protected Cabang $cabangSelfRun;

    protected Karyawan $admin;

    protected Karyawan $superAdmin;

    protected Karyawan $crew;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'Asia/Jakarta'));

        $this->perusahaan = Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);

        $this->cabangSewa = Cabang::create([
            'cabang_id' => 'C0005',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Express Sewa',
        ]);

        $this->cabangSelfRun = Cabang::create([
            'cabang_id' => 'C0006',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Express Self Run',
        ]);

        foreach (self::INVOICE_PERMISSIONS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R00']);
        $crewRole = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);

        $adminRole->syncPermissions(self::INVOICE_PERMISSIONS);
        $superAdminRole->syncPermissions(self::INVOICE_PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->admin = $this->makeUser('ADM01', 'Admin Operasional', $adminRole, 'admin.inv@photomate.id', '9100000101');
        $this->superAdmin = $this->makeUser('SUP01', 'Super Admin Utama', $superAdminRole, 'superadmin.inv@photomate.id', '9100000102');
        $this->crew = $this->makeUser('CRW01', 'Crew Event', $crewRole, 'crew.inv@photomate.id', '9100000103');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_can_create_and_edit_invoice_with_past_event_and_due_dates_while_still_validating_end_date_and_max_dp_date(): void
    {
        $this->actingAs($this->admin);
        $this->assertTrue(InvoiceResource::allowsPastEventAndDueDates($this->admin));

        // Pastikan frontend CreateInvoice tidak memasang minDate hari ini pada event_date / due_date untuk Admin
        $createTest = Livewire::test(CreateInvoice::class)->assertOk();
        $firstUuid = array_key_first($createTest->get('data.invoiceItems'));

        $formFields = $createTest->instance()->form->getFlatFields(withHidden: true);
        $this->assertNull($formFields['event_date']->getMinDate());
        $this->assertNull($formFields['due_date']->getMinDate());

        // 1. Admin dapat membuat invoice baru dengan Tanggal Acara (Mulai) dan Jatuh Tempo Pelunasan lampau
        $createTest->fillForm([
            'cabang_id' => $this->cabangSewa->cabang_id,
            'client_name' => 'PT Klien Lampau',
            'event_name' => 'Event Historis November',
            'event_location' => 'Hotel Santika Surabaya',
            'person_in_charge' => 'Andi PIC',
            'event_date' => '2026-11-10',
            'event_end_date' => '2026-11-12',
            'invoice_date' => '2026-11-01',
            'max_dp_date' => '2026-11-03',
            'due_date' => '2026-11-08',
            'status' => 'Belum Dibayar',
            'invoiceItems' => [
                $firstUuid => [
                    'item_type' => 'service',
                    'service_description' => 'Sewa Photobooth Paket Gold',
                    'is_tba' => false,
                    'start_time' => '10:00',
                    'end_time' => '13:00',
                    'duration' => '3 Jam',
                    'price' => 2199000,
                    'device_count' => 1,
                    'amount' => 2199000,
                ],
            ],
            'subtotal' => 2199000,
            'discount' => 0,
            'total' => 2199000,
        ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invoice = Invoice::where('client_name', 'PT Klien Lampau')->firstOrFail();
        $this->assertSame('2026-11-10', $invoice->event_date->toDateString());
        $this->assertSame('2026-11-12', $invoice->event_end_date->toDateString());
        $this->assertSame('2026-11-08', $invoice->due_date->toDateString());

        // 2. Admin dapat mengedit invoice ke tanggal lampau lain
        $editTest = Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])->assertOk();
        $editTest->fillForm([
            'event_date' => '2026-10-15',
            'event_end_date' => '2026-10-16',
            'invoice_date' => '2026-10-01',
            'max_dp_date' => '2026-10-05',
            'due_date' => '2026-10-10',
        ])
            ->call('save')
            ->assertHasNoFormErrors();

        $invoice->refresh();
        $this->assertSame('2026-10-15', $invoice->event_date->toDateString());
        $this->assertSame('2026-10-16', $invoice->event_end_date->toDateString());
        $this->assertSame('2026-10-10', $invoice->due_date->toDateString());

        // 3. Admin tetap DILARANG mengisi Tanggal Acara (Selesai) lebih awal dari Tanggal Acara (Mulai)
        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->fillForm([
                'event_date' => '2026-10-15',
                'event_end_date' => '2026-10-14',
            ])
            ->call('save')
            ->assertHasFormErrors(['event_end_date']);

        // 4. Tanggal DP Maksimal tetap mengikuti ketentuan bisnis (>= invoice_date)
        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->fillForm([
                'invoice_date' => '2026-10-10',
                'max_dp_date' => '2026-10-09',
            ])
            ->call('save')
            ->assertHasFormErrors(['max_dp_date']);

        // 5. Format tanggal tidak valid tetap ditolak backend
        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->fillForm([
                'event_date' => 'bukan-tanggal',
                'due_date' => 'tanggal-ngawur',
            ])
            ->call('save')
            ->assertHasFormErrors(['event_date', 'due_date']);
    }

    public function test_super_admin_retains_today_min_date_validation_on_frontend_and_backend(): void
    {
        $this->actingAs($this->superAdmin);
        $this->assertFalse(InvoiceResource::allowsPastEventAndDueDates($this->superAdmin));

        $todayStr = Carbon::today()->toDateString();

        // 1. Frontend DatePicker untuk Super Admin mempertahankan minDate >= hari ini
        $createTest = Livewire::test(CreateInvoice::class)->assertOk();
        $formFields = $createTest->instance()->form->getFlatFields(withHidden: true);
        $this->assertSame($todayStr, Carbon::parse($formFields['event_date']->getMinDate())->toDateString());
        $this->assertSame($todayStr, Carbon::parse($formFields['due_date']->getMinDate())->toDateString());

        // 2. Backend menolak tanggal lampau pada CreateInvoice untuk Super Admin
        $firstUuid = array_key_first($createTest->get('data.invoiceItems'));
        $createTest->fillForm([
            'cabang_id' => $this->cabangSewa->cabang_id,
            'client_name' => 'PT Klien Super Admin',
            'event_name' => 'Event Lampau Ditolak',
            'event_location' => 'Jakarta',
            'person_in_charge' => 'Budi',
            'event_date' => '2026-11-25',
            'event_end_date' => '2026-11-25',
            'invoice_date' => '2026-12-02',
            'due_date' => '2026-11-28',
            'status' => 'Belum Dibayar',
            'invoiceItems' => [
                $firstUuid => [
                    'item_type' => 'service',
                    'service_description' => 'Sewa Photobooth Paket Silver',
                    'is_tba' => false,
                    'start_time' => '10:00',
                    'end_time' => '12:00',
                    'duration' => '2 Jam',
                    'price' => 1599000,
                    'device_count' => 1,
                    'amount' => 1599000,
                ],
            ],
            'subtotal' => 1599000,
            'discount' => 0,
            'total' => 1599000,
        ])
            ->call('create')
            ->assertHasFormErrors(['event_date', 'due_date']);

        $this->assertDatabaseMissing('invoices', ['client_name' => 'PT Klien Super Admin']);

        // 3. Backend juga menolak tanggal lampau pada EditInvoice untuk Super Admin
        $existing = Invoice::create([
            'cabang_id' => $this->cabangSewa->cabang_id,
            'client_name' => 'PT Klien Aktif SA',
            'event_name' => 'Event Aktif SA',
            'event_location' => 'Malang',
            'person_in_charge' => 'Siti',
            'event_date' => '2026-12-10',
            'event_end_date' => '2026-12-10',
            'invoice_date' => '2026-12-02',
            'due_date' => '2026-12-08',
            'subtotal' => 1599000,
            'discount' => 0,
            'total' => 1599000,
            'status' => 'Belum Dibayar',
        ]);

        Livewire::test(EditInvoice::class, ['record' => $existing->getKey()])
            ->fillForm([
                'event_date' => '2026-11-20',
                'due_date' => '2026-11-22',
            ])
            ->call('save')
            ->assertHasFormErrors(['event_date', 'due_date']);

        // Tanggal >= hari ini tetap berhasil disimpan Super Admin
        Livewire::test(EditInvoice::class, ['record' => $existing->getKey()])
            ->fillForm([
                'event_date' => '2026-12-15',
                'event_end_date' => '2026-12-16',
                'due_date' => '2026-12-12',
            ])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_duplicate_invoice_action_copies_details_excludes_dp_and_payment_history_and_isolates_draft_from_all_finance_and_hpp(): void
    {
        $this->actingAs($this->admin);

        // Invoice sumber lengkap: berstatus Sebagian Dibayar -> punya DP, dp_date, discount, 2 jenis item, & catatan khusus
        $source = Invoice::create([
            'invoice_number' => 'INV-PMT-2026-010',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'client_name' => 'PT Event Akbar',
            'event_name' => 'Konser Akhir Tahun',
            'event_location' => 'ICE BSD',
            'person_in_charge' => 'Raka Pratama',
            'event_date' => '2026-12-18',
            'event_end_date' => '2026-12-19',
            'invoice_date' => '2026-11-20',
            'max_dp_date' => '2026-12-05',
            'due_date' => '2026-12-14',
            'subtotal' => 4898000,
            'discount' => 298000,
            'total' => 4600000,
            'down_payment' => 2000000,
            'dp_date' => '2026-11-25',
            'payment_bank' => 'BCA',
            'payment_account_name' => 'PT Photomate',
            'payment_account_number' => '888999111',
            'status' => 'Sebagian Dibayar',
            'notes' => 'Paket spesial akhir tahun termasuk backdrop.',
        ]);

        InvoiceItem::create([
            'invoice_id' => $source->id,
            'item_type' => 'service',
            'service_description' => 'Sewa Photobooth Paket Gold',
            'start_time' => '17:00',
            'end_time' => '20:00',
            'duration' => '3 Jam',
            'price' => 2199000,
            'device_count' => 2,
            'amount' => 4398000,
        ]);
        InvoiceItem::create([
            'invoice_id' => $source->id,
            'item_type' => 'product',
            'service_description' => 'Custom Guestbook VIP',
            'duration' => '-',
            'time_range' => '-',
            'price' => 250000,
            'device_count' => 2,
            'amount' => 500000,
        ]);

        // Juga buat 1 invoice Lunas existing untuk baseline keuangan, ringkasan, dan HPP sebelum duplikasi
        $paidSource = Invoice::create([
            'invoice_number' => 'INV-PMT-2026-011',
            'cabang_id' => $this->cabangSelfRun->cabang_id,
            'client_name' => 'PT Lunas Baseline',
            'event_name' => 'Expo Baseline Desember',
            'event_location' => 'Malang',
            'person_in_charge' => 'Dina',
            'event_date' => '2026-12-10',
            'event_end_date' => '2026-12-10',
            'invoice_date' => '2026-12-01',
            'due_date' => '2026-12-08',
            'subtotal' => 3000000,
            'discount' => 0,
            'total' => 3000000,
            'status' => 'Lunas',
        ]);

        $baselineFinanceCount = FinancialTransaction::count();
        $baselineKeuanganSummary = app(KeuanganService::class)->summary(
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-31'),
        );
        $baselineRekap = app(RekapPerbulanService::class)->getReportData(2026, 12);
        $baselineDashMetrics = app(Dashboard::class)->getDashboardMetrics();
        $baselineInvoiceSummary = collect(app(InvoiceSummaryService::class)->getPaymentStatusSummary())->keyBy('status');
        $baselineEventCount = ExpressEvent::count();

        // 1. Pastikan action Duplicate Invoice tampil di menu action tabel ListInvoices dan mengarah ke CreateInvoice?duplicate_from={id}
        Livewire::test(ListInvoices::class)
            ->assertTableActionExists('duplicate')
            ->assertTableActionVisible('duplicate', $source)
            ->assertTableActionHasUrl(
                'duplicate',
                InvoiceResource::getUrl('create', ['duplicate_from' => $source->getKey()]),
                $source,
            );

        // 2. Pastikan action Duplicate Invoice juga tersedia di halaman EditInvoice & diblokir untuk role non-invoice
        Livewire::test(EditInvoice::class, ['record' => $source->getKey()])
            ->assertActionVisible('duplicate')
            ->assertActionHasUrl('duplicate', InvoiceResource::getUrl('create', ['duplicate_from' => $source->getKey()]));

        // 3. Buka halaman CreateInvoice dengan ?duplicate_from={id} -> seluruh data sumber terisi otomatis dengan penomoran baru & status Draft
        $dupUrl = InvoiceResource::getUrl('create', ['duplicate_from' => $source->getKey()]);
        $this->get($dupUrl)->assertOk();

        $dupTest = Livewire::withQueryParams(['duplicate_from' => $source->getKey()])
            ->test(CreateInvoice::class)
            ->assertOk()
            ->assertSet('data.cabang_id', $this->cabangSewa->cabang_id)
            ->assertSet('data.client_name', 'PT Event Akbar')
            ->assertSet('data.event_name', 'Konser Akhir Tahun')
            ->assertSet('data.event_location', 'ICE BSD')
            ->assertSet('data.person_in_charge', 'Raka Pratama')
            ->assertSet('data.status', 'Draft')
            ->assertSet('data.down_payment', '0')
            ->assertSet('data.dp_date', null)
            ->assertSet('data.discount', '298.000')
            ->assertSet('data.subtotal', '4.898.000')
            ->assertSet('data.total', '4.600.000')
            ->assertSet('data.notes', 'Paket spesial akhir tahun termasuk backdrop.')
            ->assertSet('data.payment_bank', 'BCA')
            ->assertSet('data.payment_account_name', 'PT Photomate')
            ->assertSet('data.payment_account_number', '888999111');

        $this->assertSame('2026-12-18', Carbon::parse($dupTest->get('data.event_date'))->toDateString());
        $this->assertSame('2026-12-19', Carbon::parse($dupTest->get('data.event_end_date'))->toDateString());
        $this->assertSame('2026-12-02', Carbon::parse($dupTest->get('data.invoice_date'))->toDateString());
        $this->assertSame('2026-12-05', Carbon::parse($dupTest->get('data.max_dp_date'))->toDateString());
        $this->assertSame('2026-12-14', Carbon::parse($dupTest->get('data.due_date'))->toDateString());

        $previewNumber = $dupTest->get('data.invoice_number');
        $this->assertNotSame($source->invoice_number, $previewNumber);
        $this->assertMatchesRegularExpression('/^INV-PMT-2026-\d{3,}$/', (string) $previewNumber);

        $copiedItems = $dupTest->get('data.invoiceItems');
        $this->assertCount(2, $copiedItems);

        // 4. Data hasil duplikasi bisa diperiksa dan diedit sebelum disimpan (mis. ubah nama event & tanggal lampau oleh Admin)
        $dupTest->set('data.event_name', 'Konser Akhir Tahun (Batch 2)');
        $dupTest->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(3, Invoice::count());
        $duplicated = Invoice::where('event_name', 'Konser Akhir Tahun (Batch 2)')->with('invoiceItems')->firstOrFail();

        $this->assertNotSame($source->id, $duplicated->id);
        $this->assertNotSame($source->invoice_number, $duplicated->invoice_number);
        $this->assertMatchesRegularExpression('/^INV-PMT-2026-\d{3,}$/', (string) $duplicated->invoice_number);
        $this->assertSame('2026-12-02', $duplicated->invoice_date->toDateString());
        $this->assertSame('Draft', $duplicated->status);
        $this->assertSame(0.0, (float) $duplicated->down_payment);
        $this->assertNull($duplicated->dp_date);
        $this->assertSame($this->cabangSewa->cabang_id, $duplicated->cabang_id);
        $this->assertSame(4898000.0, (float) $duplicated->subtotal);
        $this->assertSame(298000.0, (float) $duplicated->discount);
        $this->assertSame(4600000.0, (float) $duplicated->total);
        $this->assertSame('Paket spesial akhir tahun termasuk backdrop.', $duplicated->notes);
        $this->assertCount(2, $duplicated->invoiceItems);
        $this->assertSame([2199000.0, 250000.0], $duplicated->invoiceItems->pluck('price')->all());
        $this->assertSame([2, 2], $duplicated->invoiceItems->pluck('device_count')->all());

        // Invoice sumber TIDAK boleh berubah sedikit pun
        $source->refresh();
        $this->assertSame('Sebagian Dibayar', $source->status);
        $this->assertSame(2000000.0, (float) $source->down_payment);
        $this->assertSame('2026-11-25', $source->dp_date->toDateString());
        $this->assertSame('Konser Akhir Tahun', $source->event_name);

        // 5. KETENTUAN KHUSUS STATUS DRAFT:
        // Tidak ada transaksi keuangan baru, tidak ada perubahan Jurnal Umum / Laporan Keuangan / Dashboard Keuangan
        $this->assertSame($baselineFinanceCount, FinancialTransaction::count());

        $afterKeuanganSummary = app(KeuanganService::class)->summary(
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-31'),
        );
        $this->assertSame($baselineKeuanganSummary, $afterKeuanganSummary);

        $afterRekap = app(RekapPerbulanService::class)->getReportData(2026, 12);
        $this->assertSame(
            $baselineRekap['booth_table']['rows'][RekapPerbulanService::BOOTH_EXPRESS]['income'],
            $afterRekap['booth_table']['rows'][RekapPerbulanService::BOOTH_EXPRESS]['income'],
        );

        $afterDashMetrics = app(Dashboard::class)->getDashboardMetrics();
        $this->assertSame($baselineDashMetrics['revenue'], $afterDashMetrics['revenue']);

        $dashChart = Livewire::test(DashboardRevenueChart::class);
        $dashChartData = (new ReflectionMethod(DashboardRevenueChart::class, 'getData'))->invoke($dashChart->instance());
        $this->assertSame(3000000, end($dashChartData['datasets'][0]['data']));

        // Tidak masuk perhitungan total Belum Dibayar, Sebagian Dibayar, maupun Lunas
        $afterInvoiceSummary = collect(app(InvoiceSummaryService::class)->getPaymentStatusSummary())->keyBy('status');
        foreach (InvoiceSummaryService::SUMMARY_STATUSES as $summaryStatus) {
            $this->assertSame(
                $baselineInvoiceSummary[$summaryStatus]['count'],
                $afterInvoiceSummary[$summaryStatus]['count'],
            );
            $this->assertSame(
                $baselineInvoiceSummary[$summaryStatus]['total_amount'],
                $afterInvoiceSummary[$summaryStatus]['total_amount'],
            );
            $this->assertSame(
                $baselineInvoiceSummary[$summaryStatus]['remaining_amount'],
                $afterInvoiceSummary[$summaryStatus]['remaining_amount'],
            );
        }

        // Tidak masuk ke Manajemen HPP secara otomatis (tidak ada link ExpressEventInvoice & sync tidak membuat event dari Draft)
        $this->assertSame(0, ExpressEventInvoice::where('invoice_id', $duplicated->id)->count());
        SessionReport::create([
            'report_number' => 'SR-DRAFT-ISO',
            'report_date' => '2026-12-18',
            'event_date' => '2026-12-18',
            'event_note' => 'Event Sewa Desember Tanpa Invoice',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'wedding_total_sessions' => 10,
            'wedding_total_sheets' => 10,
            'submitted_by' => $this->crew->karyawan_id,
            'approved_by' => $this->admin->karyawan_id,
            'approved_at' => now(),
        ]);
        app(ExpressEventSyncService::class)->syncAllApprovedRecaps($this->admin);
        $this->assertSame(0, ExpressEventInvoice::where('invoice_id', $duplicated->id)->count());
        $this->assertSame(0, ExpressEventRecapAllocation::where('allocated_revenue', 4600000)->count());
        $this->assertSame($baselineEventCount + 1, ExpressEvent::count());

        // 6. Setelah invoice duplikasi tersebut diterbitkan / dilunasi lewat workflow normal, barulah masuk pencatatan keuangan
        $duplicated->update(['status' => 'Lunas']);
        $this->assertSame($baselineFinanceCount + 1, FinancialTransaction::count());
        $newFinTx = FinancialTransaction::where('source_type', InvoiceFinancialService::SOURCE)
            ->where('source_id', (string) $duplicated->id)
            ->firstOrFail();
        $this->assertSame(4600000, $newFinTx->amount);

        // 7. Duplicate juga menolak user tanpa hak akses (mis. Karyawan) dan user tanpa permission replicate_invoice
        $this->flushSession();
        $this->actingAs($this->crew);
        $this->get($dupUrl)->assertForbidden();
        Livewire::withQueryParams(['duplicate_from' => $source->getKey()])
            ->test(CreateInvoice::class)
            ->assertForbidden();

        $noReplicateRole = Role::firstOrCreate(['name' => 'Custom Invoice Viewer', 'guard_name' => 'web'], ['role_id' => 'R99']);
        $noReplicateRole->syncPermissions(['view_any_invoice', 'view_invoice', 'create_invoice']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $limitedUser = $this->makeUser('LIM01', 'Limited User', $noReplicateRole, 'limited.inv@photomate.id', '9100000199');

        $this->flushSession();
        $this->actingAs($limitedUser);
        Livewire::test(ListInvoices::class)->assertTableActionHidden('duplicate', $source);
        $this->get($dupUrl)->assertForbidden();
    }

    public function test_duplicating_lunas_or_cancelled_invoice_with_custom_number_always_generates_unique_new_number_and_draft_status(): void
    {
        $this->actingAs($this->admin);

        // Buat invoice Lunas dengan invoice_number kustom (berakhiran non-numerik)
        // untuk memverifikasi generateNextInvoiceNumber tidak bentrok dengan invoice yang sudah ada.
        Invoice::create([
            'invoice_number' => 'INV-PMT-2026-001',
            'client_name' => 'Klien Satu',
            'event_name' => 'Event Satu',
            'event_location' => 'Malang',
            'person_in_charge' => 'A',
            'event_date' => '2026-12-20',
            'invoice_date' => '2026-12-01',
            'due_date' => '2026-12-15',
            'subtotal' => 1000000,
            'discount' => 0,
            'total' => 1000000,
            'status' => 'Lunas',
        ]);

        $customInvoice = Invoice::create([
            'invoice_number' => 'INV-ADM-CUSTOM-XYZ',
            'cabang_id' => $this->cabangSelfRun->cabang_id,
            'client_name' => 'Klien Custom',
            'event_name' => 'Event Custom Lunas',
            'event_location' => 'Surabaya',
            'person_in_charge' => 'B',
            'event_date' => '2026-12-21',
            'invoice_date' => '2026-11-15',
            'due_date' => '2026-12-16',
            'subtotal' => 2000000,
            'discount' => 100000,
            'total' => 1900000,
            'status' => 'Lunas',
            'notes' => null,
        ]);

        InvoiceItem::create([
            'invoice_id' => $customInvoice->id,
            'item_type' => 'service',
            'service_description' => 'Self Run Photobooth Paket Gold',
            'time_range' => 'TBA',
            'duration' => 'TBA',
            'price' => 2000000,
            'device_count' => 1,
            'amount' => 2000000,
        ]);

        $dupTest = Livewire::withQueryParams(['duplicate_from' => $customInvoice->getKey()])
            ->test(CreateInvoice::class)
            ->assertSet('data.status', 'Draft')
            ->assertSet('data.invoice_number', 'INV-PMT-2026-002');

        $this->assertSame('2026-12-02', Carbon::parse($dupTest->get('data.invoice_date'))->toDateString());

        $dupTest->call('create')
            ->assertHasNoFormErrors();

        $created = Invoice::where('invoice_number', 'INV-PMT-2026-002')->firstOrFail();
        $this->assertSame('Draft', $created->status);
        $this->assertSame(1900000.0, (float) $created->total);
        $this->assertTrue((bool) $created->invoiceItems()->sole()->is_tba);
        $this->assertSame(2, FinancialTransaction::where('source_type', InvoiceFinancialService::SOURCE)->count());
    }

    protected function makeUser(string $id, string $name, Role $role, string $email, string $nik): Karyawan
    {
        $user = Karyawan::create([
            'karyawan_id' => $id,
            'role_id' => $role->role_id,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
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

        return $user->fresh();
    }
}
