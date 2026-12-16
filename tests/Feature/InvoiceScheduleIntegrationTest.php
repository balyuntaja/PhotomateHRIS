<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\ScheduleResource;
use App\Filament\Resources\ScheduleResource\Pages\CreateSchedule;
use App\Filament\Resources\ScheduleResource\Pages\EditSchedule;
use App\Filament\Resources\ScheduleResource\Pages\ListSchedules;
use App\Models\Cabang;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Models\Schedule;
use App\Models\SessionReport;
use App\Models\SessionReportCompensation;
use App\Services\InvoiceScheduleSyncService;
use App\Services\InvoiceSummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InvoiceScheduleIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const SCHEDULE_PERMISSIONS = [
        'view_any_schedule',
        'view_schedule',
        'create_schedule',
        'update_schedule',
        'delete_schedule',
        'delete_any_schedule',
        'force_delete_schedule',
        'force_delete_any_schedule',
        'restore_schedule',
        'restore_any_schedule',
        'replicate_schedule',
        'reorder_schedule',
    ];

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

    protected Cabang $cabangSelfRun;

    protected Cabang $cabangSewa;

    protected Cabang $cabangSharingProfit;

    protected Karyawan $admin;

    protected Karyawan $superAdmin;

    protected Karyawan $crew;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-10 09:00:00', 'Asia/Jakarta'));

        $this->perusahaan = Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);

        $this->cabangSelfRun = Cabang::create([
            'cabang_id' => 'C0005',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Express Self Run',
        ]);

        $this->cabangSewa = Cabang::create([
            'cabang_id' => 'C0006',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Express Sewa',
        ]);

        $this->cabangSharingProfit = Cabang::create([
            'cabang_id' => 'C0007',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Express Sharing Profit',
        ]);

        foreach (array_merge(self::INVOICE_PERMISSIONS, self::SCHEDULE_PERMISSIONS) as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R00']);
        $crewRole = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);

        $adminRole->syncPermissions(array_merge(self::INVOICE_PERMISSIONS, self::SCHEDULE_PERMISSIONS));
        $superAdminRole->syncPermissions(array_merge(self::INVOICE_PERMISSIONS, self::SCHEDULE_PERMISSIONS));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->admin = $this->makeUser('ADM01', 'Admin Photomate', $adminRole, 'admin@photomate.id', '9100000001');
        $this->superAdmin = $this->makeUser('SUP01', 'Super Admin Photomate', $superAdminRole, 'superadmin@photomate.id', '9100000002');
        $this->crew = $this->makeUser('CRW01', 'Karyawan Crew', $crewRole, 'crew@photomate.id', '9100000003');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_1_and_14_invoice_draft_tidak_masuk_cms_schedules_dan_tidak_muncul_di_event_30_hari_ke_depan(): void
    {
        $this->actingAs($this->admin);

        $draftInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-DRAFT-001',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'event_name' => 'Event Draft Rahasia',
            'event_date' => '2026-10-15',
            'event_end_date' => '2026-10-15',
            'status' => 'Draft',
        ]);

        // 1. Tidak otomatis masuk CMS Schedules
        $this->assertSame(0, Schedule::count());

        // 2. Tidak tersedia dalam opsi pemilihan invoice di CreateSchedule
        $eligible = ScheduleResource::getEligibleInvoiceOptions();
        $this->assertArrayNotHasKey($draftInvoice->id, $eligible);

        // 3. Backend menolak linking paksa dari invoice Draft
        try {
            app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($draftInvoice);
            $this->fail('Invoice Draft seharusnya ditolak saat dihubungkan ke CMS Schedules.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Draft', $e->getMessage());
        }

        // 4. Penolakan backend juga berlaku pada form CreateSchedule jika invoice_id Draft dikirim langsung
        Livewire::test(CreateSchedule::class)
            ->fillForm([
                'invoice_id' => $draftInvoice->id,
                'service_category' => Schedule::CATEGORY_EXPRESS,
                'express_service_type' => Schedule::EXPRESS_SEWA,
                'title' => 'Manipulasi Draft',
                'start_date' => '2026-10-15',
                'end_date' => '2026-10-15',
                'used' => 1,
                'capacity' => 2,
            ])
            ->call('create')
            ->assertHasFormErrors(['invoice_id']);

        $this->assertSame(0, Schedule::count());

        // 5. Tidak muncul di Event 30 Hari ke Depan
        Livewire::test(ListInvoices::class)
            ->assertDontSee('Event Draft Rahasia')
            ->assertDontSeeHtml('data-upcoming-event="INV-DRAFT-001"');
    }

    public function test_2_mengubah_invoice_draft_menjadi_aktif_memungkinkan_penghubungan_ke_schedules(): void
    {
        $this->actingAs($this->admin);

        $invoice = $this->makeInvoice([
            'invoice_number' => 'INV-ACT-001',
            'cabang_id' => $this->cabangSelfRun->cabang_id,
            'event_name' => 'Aktivasi Event Kampus',
            'client_name' => 'BEM Kampus Malang',
            'event_location' => 'Dome UMM',
            'person_in_charge' => 'Rama',
            'event_date' => '2026-10-18',
            'event_end_date' => '2026-10-19',
            'status' => 'Draft',
        ]);

        $this->assertArrayNotHasKey($invoice->id, ScheduleResource::getEligibleInvoiceOptions());

        // Ubah status Draft -> Belum Dibayar
        $invoice->update(['status' => 'Belum Dibayar']);

        $this->assertSame(0, Schedule::count()); // Belum duplikat / auto-create tanpa aksi atau sebelum dihubungkan
        $this->assertArrayHasKey($invoice->id, ScheduleResource::getEligibleInvoiceOptions());

        // Hubungkan lewat halaman CreateSchedule?invoice_id=... (auto-fill tanpa input ulang)
        Livewire::withQueryParams(['invoice_id' => $invoice->id])
            ->test(CreateSchedule::class)
            ->assertSet('data.invoice_id', $invoice->id)
            ->assertSet('data.invoice_number', 'INV-ACT-001')
            ->assertSet('data.title', 'Aktivasi Event Kampus')
            ->assertSet('data.client_name', 'BEM Kampus Malang')
            ->assertSet('data.event_location', 'Dome UMM')
            ->assertSet('data.person_in_charge', 'Rama')
            ->assertSet('data.service_category', Schedule::CATEGORY_EXPRESS)
            ->assertSet('data.express_service_type', Schedule::EXPRESS_SELF_RUN)
            ->call('create')
            ->assertHasNoFormErrors();

        $schedule = Schedule::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(Schedule::EXPRESS_SELF_RUN, $schedule->express_service_type);
        $this->assertSame($this->cabangSelfRun->cabang_id, $schedule->cabang_id);
        $this->assertTrue($schedule->is_active);
    }

    public function test_3_4_5_6_membuat_schedule_dari_ketiga_jenis_express_memvalidasi_kesesuaian_dan_filter(): void
    {
        $this->actingAs($this->superAdmin);

        $invSelfRun = $this->makeInvoice([
            'invoice_number' => 'INV-SR-001',
            'cabang_id' => $this->cabangSelfRun->cabang_id,
            'event_name' => 'Expo Self Run UB',
            'client_name' => 'BEM UB',
            'event_date' => '2026-10-14',
            'event_end_date' => '2026-10-14',
            'total' => 3000000,
            'status' => 'Belum Dibayar',
        ]);

        $invSewa = $this->makeInvoice([
            'invoice_number' => 'INV-SW-001',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'event_name' => 'Wedding Nadia & Farhan',
            'client_name' => 'Keluarga Nadia',
            'event_date' => '2026-10-16',
            'event_end_date' => '2026-10-16',
            'total' => 2699000,
            'status' => 'Sebagian Dibayar',
            'down_payment' => 1000000,
        ]);

        $invSharing = $this->makeInvoice([
            'invoice_number' => 'INV-SP-001',
            'cabang_id' => $this->cabangSharingProfit->cabang_id,
            'event_name' => 'Festival Kuliner Sharing',
            'client_name' => 'EO Kuliner Jaya',
            'event_date' => '2026-10-20',
            'event_end_date' => '2026-10-21',
            'total' => 4500000,
            'status' => 'Lunas',
        ]);

        // Tolak jika jenis layanan Schedule tidak sesuai Cabang Layanan pada Invoice (backend validation)
        Livewire::test(CreateSchedule::class)
            ->fillForm([
                'invoice_id' => $invSelfRun->id,
                'service_category' => Schedule::CATEGORY_EXPRESS,
                'express_service_type' => Schedule::EXPRESS_SEWA,
                'title' => 'Expo Self Run UB',
                'start_date' => '2026-10-14',
                'end_date' => '2026-10-14',
                'used' => 1,
                'capacity' => 2,
            ])
            ->call('create')
            ->assertHasFormErrors(['express_service_type']);

        // Tolak jika layanan Express dipilih tapi jenis layanan Express dikosongkan
        Livewire::test(CreateSchedule::class)
            ->fillForm([
                'service_category' => Schedule::CATEGORY_EXPRESS,
                'express_service_type' => null,
                'title' => 'Jadwal Express Tanpa Tipe',
                'start_date' => '2026-10-22',
                'end_date' => '2026-10-22',
                'used' => 1,
                'capacity' => 2,
            ])
            ->call('create')
            ->assertHasFormErrors(['express_service_type']);

        // Buat schedule dari masing-masing invoice Express (via CreateSchedule & modal ListInvoices)
        Livewire::withQueryParams(['invoice_id' => $invSelfRun->id])
            ->test(CreateSchedule::class)
            ->call('create')
            ->assertHasNoFormErrors();

        Livewire::withQueryParams([]);

        Livewire::test(ListInvoices::class)
            ->call('openScheduleLinkModal', $invSewa->id)
            ->assertSet('scheduleTargetInvoiceId', $invSewa->id)
            ->call('saveScheduleLink')
            ->assertHasNoErrors();

        Livewire::test(ListInvoices::class)
            ->call('openScheduleLinkModal', $invSharing->id)
            ->set('scheduleFormAgreementInfo', 'Bagi hasil 70:30 · Min garansi 200 lembar')
            ->call('saveScheduleLink')
            ->assertHasNoErrors();

        // Buat juga 1 jadwal Non-Express (mempertahankan mekanisme lama)
        Livewire::test(CreateSchedule::class)
            ->fillForm([
                'service_category' => Schedule::CATEGORY_NON_EXPRESS,
                'title' => 'Agenda Internal Studio Reguler',
                'start_date' => '2026-10-25',
                'end_date' => '2026-10-25',
                'used' => 1,
                'capacity' => 2,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $sSelfRun = Schedule::where('invoice_id', $invSelfRun->id)->firstOrFail();
        $sSewa = Schedule::where('invoice_id', $invSewa->id)->firstOrFail();
        $sSharing = Schedule::where('invoice_id', $invSharing->id)->firstOrFail();
        $sNonExpress = Schedule::where('title', 'Agenda Internal Studio Reguler')->firstOrFail();

        $this->assertSame(Schedule::EXPRESS_SELF_RUN, $sSelfRun->express_service_type);
        $this->assertSame(Schedule::EXPRESS_SEWA, $sSewa->express_service_type);
        $this->assertSame(Schedule::EXPRESS_SHARING_PROFIT, $sSharing->express_service_type);
        $this->assertSame('Bagi hasil 70:30 · Min garansi 200 lembar', $sSharing->agreement_info);
        $this->assertNull($sNonExpress->express_service_type);
        $this->assertSame(Schedule::CATEGORY_NON_EXPRESS, $sNonExpress->service_category);

        // Uji tampilan & filter jenis layanan pada ListSchedules CMS
        Livewire::test(ListSchedules::class)
            ->assertCanSeeTableRecords([$sSelfRun, $sSewa, $sSharing, $sNonExpress])
            ->filterTable('express_service_type', Schedule::EXPRESS_SHARING_PROFIT)
            ->assertCanSeeTableRecords([$sSharing])
            ->assertCanNotSeeTableRecords([$sSelfRun, $sSewa, $sNonExpress])
            ->resetTableFilters()
            ->filterTable('service_category', Schedule::CATEGORY_NON_EXPRESS)
            ->assertCanSeeTableRecords([$sNonExpress])
            ->assertCanNotSeeTableRecords([$sSelfRun, $sSewa, $sSharing]);
    }

    public function test_7_8_9_event_30_hari_membedakan_3_desain_card_status_pembayaran_navigasi_dan_sharing_profit_non_invoice(): void
    {
        $this->actingAs($this->admin);

        $invSelfRun = $this->makeInvoice([
            'invoice_number' => 'INV-CARD-SR',
            'cabang_id' => $this->cabangSelfRun->cabang_id,
            'event_name' => 'Self Run Campus Expo',
            'client_name' => 'Klien Self Run',
            'event_date' => '2026-10-12',
            'event_end_date' => '2026-10-12',
            'total' => 3500000,
            'status' => 'Belum Dibayar',
        ]);
        app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($invSelfRun);

        $invSewa = $this->makeInvoice([
            'invoice_number' => 'INV-CARD-SW',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'event_name' => 'Sewa Gala Dinner',
            'client_name' => 'Klien Sewa',
            'event_date' => '2026-10-15',
            'event_end_date' => '2026-10-15',
            'total' => 5200000,
            'down_payment' => 2000000,
            'status' => 'Sebagian Dibayar',
        ]);
        // Sengaja biarkan $invSewa BELUM punya schedule untuk verifikasi indikator "Belum Terjadwal" + tombol "Buat Schedule"

        // Sharing Profit non-invoice dibuat langsung di CMS Schedules + data kompensasi/pendapatan terkait
        $sharingSchedule = Schedule::create([
            'cabang_id' => $this->cabangSharingProfit->cabang_id,
            'service_category' => Schedule::CATEGORY_EXPRESS,
            'express_service_type' => Schedule::EXPRESS_SHARING_PROFIT,
            'client_name' => 'Mitra Bazar Malang',
            'title' => 'Bazar Sharing Profit Non-Invoice',
            'event_location' => 'Mall Olympic Garden',
            'person_in_charge' => 'Dina',
            'start_date' => '2026-10-18',
            'end_date' => '2026-10-19',
            'used' => 2,
            'capacity' => 2,
            'agreed_revenue' => 4200000,
            'agreement_info' => 'Bagi hasil 65:35 · 2 Booth',
            'is_active' => true,
            'sync_status' => Schedule::SYNC_STATUS_MANUAL,
        ]);

        // Juga siapkan Rekap Sesi Express Sharing Profit dengan kompensasi terkait untuk menguji info pendapatan terkait
        $srSharing = SessionReport::create([
            'report_number' => 'SR-SP-20261018',
            'report_date' => '2026-10-18',
            'event_date' => '2026-10-18',
            'event_note' => 'Bazar Sharing Profit Non-Invoice',
            'cabang_id' => $this->cabangSharingProfit->cabang_id,
            'status' => SessionReport::STATUS_APPROVED,
            'grand_total_amount' => 4800000,
            'submitted_by' => $this->crew->karyawan_id,
            'approved_by' => $this->admin->karyawan_id,
            'approved_at' => now(),
        ]);
        SessionReportCompensation::create([
            'session_report_id' => $srSharing->id,
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_revenue' => 5000000,
            'agreed_compensation_amount' => 200000,
            'agreement_notes' => 'Garansi minimum omzet 5jt',
        ]);

        $component = Livewire::test(ListInvoices::class)
            ->assertSee('3 Event')
            // Baris A: Express Self Run (aksen navy Photomate + Terjadwal + link Invoice & Schedule)
            ->assertSeeHtml('data-service-type="express_self_run"')
            ->assertSeeHtml('border-l-primary-600')
            ->assertSee('Self Run Campus Expo')
            ->assertSee('INV-CARD-SR')
            ->assertSee('Rp 3.500.000')
            ->assertSee('Terjadwal')
            ->assertSeeHtml('href="' . ScheduleResource::getUrl('edit', ['record' => $invSelfRun->schedule->id]) . '"')
            // Baris B: Express Sewa (aksen cyan + Belum Terjadwal + Buat Schedule action)
            ->assertSeeHtml('data-service-type="express_sewa"')
            ->assertSeeHtml('border-l-cyan-500')
            ->assertSee('Sewa Gala Dinner')
            ->assertSee('INV-CARD-SW')
            ->assertSee('Sebagian Dibayar')
            ->assertSee('Rp 5.200.000')
            ->assertSee('Belum Terjadwal')
            ->assertSee('Buat Schedule')
            ->assertSeeHtml('href="' . InvoiceResource::getUrl('edit', ['record' => $invSewa->id]) . '"')
            // Card C: Express Sharing Profit Non-Invoice (aksen ungu + keterangan Sharing Profit sederhana tanpa nominal invoice)
            ->assertSeeHtml('data-service-type="express_sharing_profit"')
            ->assertSeeHtml('border-l-purple-500')
            ->assertSee('Bazar Sharing Profit Non-Invoice')
            ->assertSee('Mitra Bazar Malang')
            ->assertSee('Jadwal Non-Invoice')
            ->assertSee('Sharing Profit')
            ->assertDontSee('Rp 4.800.000')
            ->assertSee('Bagi hasil 65:35')
            ->assertSee('Garansi minimum omzet 5jt');

        // Verifikasi spesifik pada HTML card non-invoice tidak ada nominal Rp 0 / nominal invoice
        $renderedHtml = $component->html();
        $cardStart = strpos($renderedHtml, 'data-service-type="express_sharing_profit"');
        $this->assertNotFalse($cardStart);
        $cardEnd = strpos($renderedHtml, '</article>', $cardStart);
        $this->assertNotFalse($cardEnd);
        $sharingCardHtml = substr($renderedHtml, $cardStart, $cardEnd - $cardStart + 10);
        $this->assertStringContainsString('Sharing Profit', $sharingCardHtml);
        $this->assertStringNotContainsString('Rp 0', $sharingCardHtml);
        $this->assertStringNotContainsString('Rp 4.800.000', $sharingCardHtml);

        // Modal detail event untuk Sharing Profit Non-Invoice tetap memuat informasi pendapatan & kesepakatan terkait
        $component->call('openEventDetailModal', 'sch-' . $sharingSchedule->id)
            ->assertSet('selectedUpcomingEventKey', 'sch-' . $sharingSchedule->id)
            ->assertSeeHtml('data-testid="event-detail-modal"')
            ->assertSee('Rp 4.800.000')
            ->call('closeEventDetailModal');

        // Filter jenis layanan pada Event 30 Hari ke Depan bekerja interaktif tanpa merusak data
        $component->call('setUpcomingServiceFilter', Schedule::EXPRESS_SELF_RUN)
            ->assertSee('Self Run Campus Expo')
            ->assertDontSee('Sewa Gala Dinner')
            ->assertDontSee('Bazar Sharing Profit Non-Invoice')
            ->call('setUpcomingServiceFilter', Schedule::EXPRESS_SHARING_PROFIT)
            ->assertSee('Bazar Sharing Profit Non-Invoice')
            ->assertDontSee('Self Run Campus Expo')
            ->call('setUpcomingServiceFilter', 'all')
            ->assertSee('Self Run Campus Expo')
            ->assertSee('Sewa Gala Dinner')
            ->assertSee('Bazar Sharing Profit Non-Invoice');

        // Klik card untuk membuka modal detail event & verifikasi navigasi detail
        $component->call('openEventDetailModal', 'inv-' . $invSelfRun->id)
            ->assertSet('selectedUpcomingEventKey', 'inv-' . $invSelfRun->id)
            ->assertSeeHtml('data-testid="event-detail-modal"')
            ->assertSee('Sudah Memiliki Schedule CMS')
            ->assertSee('Buka Invoice')
            ->assertSee('Buka Schedule CMS');

        // Ubah status pembayaran invoice Self Run -> Lunas, pastikan card ikut terupdate
        $invSelfRun->update(['status' => 'Lunas']);
        Livewire::test(ListInvoices::class)
            ->assertSeeHtml('data-upcoming-event="INV-CARD-SR"')
            ->assertSee('Lunas');
    }

    public function test_10_11_12_sinkronisasi_dua_arah_perubahan_tanggal_dan_info_invoice_tanpa_duplikasi(): void
    {
        $this->actingAs($this->admin);

        $invoice = $this->makeInvoice([
            'invoice_number' => 'INV-SYNC-001',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'event_name' => 'Wedding Awal',
            'client_name' => 'Klien Awal',
            'event_location' => 'Lokasi Awal',
            'person_in_charge' => 'PIC Awal',
            'event_date' => '2026-10-14',
            'event_end_date' => '2026-10-15',
            'total' => 2699000,
            'status' => 'Belum Dibayar',
        ]);

        $schedule = app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($invoice);

        // Panggil berulang (idempotent) + refresh halaman ListInvoices berkali-kali -> tetap 1 schedule dan 1 invoice
        app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($invoice);
        Livewire::test(ListInvoices::class)->assertSee('1 Event');
        Livewire::test(ListInvoices::class)->assertSee('1 Event');
        $this->assertSame(1, Schedule::count());
        $this->assertSame(1, Invoice::count());

        // 1. Ubah informasi & tanggal pada Invoice -> Schedule otomatis mengikuti
        Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
            ->fillForm([
                'cabang_id' => $this->cabangSelfRun->cabang_id,
                'client_name' => 'Klien Diperbarui',
                'event_name' => 'Event Self Run Diperbarui',
                'event_location' => 'Grand Mercure Malang',
                'person_in_charge' => 'PIC Baru',
                'event_date' => '2026-10-20',
                'event_end_date' => '2026-10-21',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $schedule->refresh();
        $this->assertSame(1, Schedule::count());
        $this->assertSame(1, Invoice::count());
        $this->assertSame('Event Self Run Diperbarui', $schedule->title);
        $this->assertSame('Klien Diperbarui', $schedule->client_name);
        $this->assertSame('Grand Mercure Malang', $schedule->event_location);
        $this->assertSame('PIC Baru', $schedule->person_in_charge);
        $this->assertSame('2026-10-20', $schedule->start_date->toDateString());
        $this->assertSame('2026-10-21', $schedule->end_date->toDateString());
        $this->assertSame(Schedule::EXPRESS_SELF_RUN, $schedule->express_service_type);
        $this->assertSame($this->cabangSelfRun->cabang_id, $schedule->cabang_id);

        // 2. Ubah tanggal & nama event pada CMS Schedule -> Invoice & Event 30 Hari ke Depan ikut diperbarui
        Livewire::test(EditSchedule::class, ['record' => $schedule->getKey()])
            ->fillForm([
                'title' => 'Event Self Run Geser Jadwal',
                'start_date' => '2026-10-24',
                'end_date' => '2026-10-25',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $invoice->refresh();
        $this->assertSame(1, Schedule::count());
        $this->assertSame(1, Invoice::count());
        $this->assertSame('Event Self Run Geser Jadwal', $invoice->event_name);
        $this->assertSame('2026-10-24', $invoice->event_date->toDateString());
        $this->assertSame('2026-10-25', $invoice->event_end_date->toDateString());

        Livewire::test(ListInvoices::class)
            ->assertSee('1 Event')
            ->assertSee('Event Self Run Geser Jadwal')
            ->assertSee('24–25 Okt 2026');
    }

    public function test_13_14_15_event_lewat_30_hari_kembali_draft_hapus_invoice_aman_dan_kompatibilitas_data_lama(): void
    {
        $this->actingAs($this->admin);

        // Event sudah lewat kemarin (9 Okt)
        $pastInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-OLD-PAST',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'event_name' => 'Event Sudah Lewat',
            'event_date' => '2026-10-08',
            'event_end_date' => '2026-10-09',
            'status' => 'Lunas',
        ]);
        app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($pastInvoice);

        // Event > 30 hari ke depan (H+35 = 14 Nov)
        $farInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-FAR-001',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'event_name' => 'Event Jauh Bulan Depan',
            'event_date' => '2026-11-14',
            'event_end_date' => '2026-11-14',
            'status' => 'Belum Dibayar',
        ]);
        app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($farInvoice);

        // Event aktif terjadwal lalu dikembalikan menjadi Draft
        $revertedInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-REVERT-001',
            'cabang_id' => $this->cabangSewa->cabang_id,
            'event_name' => 'Event Dikembalikan Ke Draft',
            'event_date' => '2026-10-16',
            'event_end_date' => '2026-10-16',
            'status' => 'Belum Dibayar',
        ]);
        $revertedSchedule = app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($revertedInvoice, [
            'notes' => 'Histori operasional penting tidak boleh terhapus otomatis',
        ]);

        // Data CMS & invoice lama (schedule legacy tanpa invoice + invoice legacy tanpa cabang_id)
        $legacySchedule = Schedule::create([
            'title' => 'Ruang Riang Legacy CMS',
            'start_date' => '2026-10-22',
            'end_date' => '2026-10-23',
            'used' => 1,
            'capacity' => 2,
        ]);
        $legacyInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-LEGACY-001',
            'cabang_id' => null,
            'event_name' => 'Wedding Legacy Tanpa Cabang',
            'event_date' => '2026-10-19',
            'event_end_date' => '2026-10-19',
            'status' => 'Belum Dibayar',
        ]);

        // Kembalikan $revertedInvoice ke Draft -> Schedule dinonaktifkan dengan aman & histori tetap utuh!
        $revertedInvoice->update(['status' => 'Draft']);
        $revertedSchedule->refresh();
        $this->assertFalse($revertedSchedule->is_active);
        $this->assertSame(Schedule::SYNC_STATUS_INVOICE_DRAFT, $revertedSchedule->sync_status);
        $this->assertNull($revertedSchedule->deleted_at);
        $this->assertSame('Histori operasional penting tidak boleh terhapus otomatis', $revertedSchedule->notes);

        // Pastikan tidak muncul di Event 30 Hari ke Depan maupun CMS_DATA publik
        $upcoming = app(InvoiceSummaryService::class)->getUpcomingEvents();
        $upcomingNames = $upcoming->pluck('event_name')->all();

        $this->assertNotContains('Event Sudah Lewat', $upcomingNames);
        $this->assertNotContains('Event Jauh Bulan Depan', $upcomingNames);
        $this->assertNotContains('Event Dikembalikan Ke Draft', $upcomingNames);
        $this->assertContains('Wedding Legacy Tanpa Cabang', $upcomingNames);
        $this->assertContains('Ruang Riang Legacy CMS', $upcomingNames);

        // Pada periode bulanan Oktober 2026: event Oktober yang sudah lewat tetap tampil dengan label Selesai,
        // sedangkan event November 2026 baru tampil saat memilih periode November 2026.
        $octoberEvents = app(InvoiceSummaryService::class)->getPeriodEvents(2026, 10);
        $octoberNames = $octoberEvents->pluck('event_name')->all();
        $this->assertContains('Event Sudah Lewat', $octoberNames);
        $this->assertNotContains('Event Jauh Bulan Depan', $octoberNames);
        $this->assertNotContains('Event Dikembalikan Ke Draft', $octoberNames);
        $this->assertContains('Wedding Legacy Tanpa Cabang', $octoberNames);
        $this->assertContains('Ruang Riang Legacy CMS', $octoberNames);
        $this->assertSame('Selesai', $octoberEvents->firstWhere('event_name', 'Event Sudah Lewat')['relative_day_label']);

        $novemberNames = app(InvoiceSummaryService::class)->getPeriodEvents(2026, 11)->pluck('event_name')->all();
        $this->assertContains('Event Jauh Bulan Depan', $novemberNames);
        $this->assertNotContains('Event Sudah Lewat', $novemberNames);

        $activePublicTitles = Schedule::active()->pluck('title')->all();
        $this->assertNotContains('Event Dikembalikan Ke Draft', $activePublicTitles);
        $this->assertContains('Ruang Riang Legacy CMS', $activePublicTitles);

        // Jika invoice dengan jadwal yang punya histori operasional dihapus -> histori jadwal tetap selamat!
        $revertedInvoice->update(['status' => 'Belum Dibayar']);
        $this->assertTrue($revertedSchedule->fresh()->is_active);

        $revertedInvoice->delete();
        $revertedSchedule->refresh();
        $this->assertNull($revertedSchedule->invoice_id);
        $this->assertFalse($revertedSchedule->is_active);
        $this->assertSame(Schedule::SYNC_STATUS_INVOICE_DELETED, $revertedSchedule->sync_status);
        $this->assertNull($revertedSchedule->deleted_at);
        $this->assertSame('INV-REVERT-001', $revertedSchedule->invoice_number);

        // Re-check legacy invoice tetap aman & tidak merusak data
        $this->assertSame('Express Sewa', $legacyInvoice->fresh()->express_type_label);
        $this->assertSame('Selain Express', $legacySchedule->fresh()->service_type_label);
    }

    public function test_hak_akses_admin_super_admin_view_only_dan_role_terbatas_diterapkan_di_backend(): void
    {
        $invoice = $this->makeInvoice([
            'invoice_number' => 'INV-AUTH-001',
            'cabang_id' => $this->cabangSelfRun->cabang_id,
            'event_name' => 'Event Uji Otorisasi',
            'event_date' => '2026-10-15',
            'event_end_date' => '2026-10-15',
            'status' => 'Belum Dibayar',
        ]);

        // 1. Role Karyawan diblokir total dari Invoices maupun CMS Schedules
        $this->actingAs($this->crew);
        $this->assertFalse(ScheduleResource::canAccess());
        $this->get('/admin/schedules')->assertForbidden();
        $this->get('/admin/schedules/create')->assertForbidden();
        Livewire::test(CreateSchedule::class)->assertForbidden();
        Livewire::test(ListInvoices::class)->assertForbidden();

        // 2. Role dengan izin lihat-saja (view_any_invoice + view_invoice + view_any_schedule + view_schedule)
        // Boleh melihat Event 30 Hari ke Depan, namun DITOLAK backend saat mencoba membuat/menghubungkan schedule
        $viewerRole = Role::firstOrCreate(['name' => 'Invoice Schedule Viewer', 'guard_name' => 'web'], ['role_id' => 'R15']);
        $viewerRole->syncPermissions(['view_any_invoice', 'view_invoice', 'view_any_schedule', 'view_schedule']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $viewer = $this->makeUser('VIW01', 'Viewer Only', $viewerRole, 'viewer@photomate.id', '9100000015');

        $this->flushSession();
        $this->actingAs($viewer);

        $this->assertTrue(ScheduleResource::canAccess());
        $this->assertFalse(ScheduleResource::canCreate());
        $this->get('/admin/schedules/create')->assertForbidden();

        Livewire::test(ListInvoices::class)
            ->assertOk()
            ->assertSee('Event Uji Otorisasi')
            ->assertDontSee('Buat Schedule')
            ->call('openScheduleLinkModal', $invoice->id)
            ->assertForbidden();

        // 3. Admin (bahkan tanpa Spatie permissions tersinkron) & Super Admin dapat mengelola penuh
        $adminNoSpatieRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $adminNoSpatie = $this->makeUser('ADM99', 'Admin Tanpa Spatie', $adminNoSpatieRole, 'admin.nospatie@photomate.id', '9100000099', assignSpatieRole: false);

        foreach ([$adminNoSpatie, $this->superAdmin] as $actor) {
            $this->flushSession();
            $this->actingAs($actor);

            $this->assertTrue(ScheduleResource::canAccess());
            $this->assertTrue(ScheduleResource::canCreate());
            $this->get('/admin/schedules')->assertOk();
            $this->get('/admin/schedules/create')->assertOk();
        }
    }

    public function test_migrasi_cabang_sharing_profit_dan_permission_schedule_berjalan_idempoten(): void
    {
        // Hapus dulu Express Sharing Profit untuk menguji migrasi seed cabang
        Cabang::where('nama_cabang', 'Express Sharing Profit')->forceDelete();

        $cabangMigration = require database_path('migrations/2026_12_08_100000_seed_express_sharing_profit_cabang.php');
        $cabangMigration->up();
        $cabangMigration->up();

        $this->assertSame(1, Cabang::where('nama_cabang', 'Express Sharing Profit')->count());

        $permMigration = require database_path('migrations/2026_12_08_100200_sync_schedule_permissions_for_admin_and_super_admin.php');
        $permMigration->up();
        $permMigration->up();

        $roleAdmin = Role::where('name', 'Admin')->firstOrFail();
        $roleSuperAdmin = Role::where('name', 'Super Admin')->firstOrFail();

        foreach (self::SCHEDULE_PERMISSIONS as $permName) {
            $permission = Permission::where('name', $permName)->where('guard_name', 'web')->firstOrFail();
            $this->assertTrue(
                DB::table('role_has_permissions')
                    ->where('role_id', $roleAdmin->role_id)
                    ->where('permission_id', $permission->permission_id)
                    ->exists()
            );
            $this->assertTrue(
                DB::table('role_has_permissions')
                    ->where('role_id', $roleSuperAdmin->role_id)
                    ->where('permission_id', $permission->permission_id)
                    ->exists()
            );
        }
    }

    protected function makeUser(
        string $id,
        string $name,
        Role $role,
        string $email,
        string $nik,
        bool $assignSpatieRole = true
    ): Karyawan {
        $user = Karyawan::create([
            'karyawan_id' => $id,
            'role_id' => $role->role_id,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nik' => $nik,
            'nama_lengkap' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1992-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
        ]);

        if ($assignSpatieRole) {
            $user->assignRole($role);
        }

        return $user->refresh();
    }

    protected function makeInvoice(array $attributes = []): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'client_name' => 'Klien Uji',
            'event_name' => 'Event Uji',
            'event_location' => 'Malang',
            'person_in_charge' => 'PIC Uji',
            'event_date' => '2026-10-15',
            'event_end_date' => '2026-10-15',
            'invoice_date' => '2026-10-01',
            'due_date' => '2026-10-12',
            'subtotal' => 2699000,
            'discount' => 0,
            'total' => 2699000,
            'down_payment' => 0,
            'status' => 'Belum Dibayar',
            'notes' => null,
        ], $attributes));

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'item_type' => 'service',
            'service_description' => 'Paket Photobooth',
            'start_time' => '10:00',
            'end_time' => '13:00',
            'duration' => '3 Jam',
            'price' => $invoice->total,
            'device_count' => 1,
            'amount' => $invoice->total,
        ]);

        return $invoice->refresh();
    }
}
