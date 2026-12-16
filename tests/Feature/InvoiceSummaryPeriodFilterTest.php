<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Cabang;
use App\Models\Invoice;
use App\Models\Karyawan;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Models\Schedule;
use App\Services\InvoiceSummaryService;
use App\Utils\MonthHelper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceSummaryPeriodFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_default_filter_menggunakan_bulan_dan_tahun_saat_ini_timezone_jakarta(): void
    {
        // 2026-11-30 18:30 UTC = 2026-12-01 01:30 Asia/Jakarta (Desember 2026)
        Carbon::setTestNow(Carbon::parse('2026-11-30 18:30:00', 'UTC'));

        $nov = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-NOV01',
            'event_name' => 'Event November',
            'invoice_date' => '2026-12-01',
            'event_date' => '2026-11-28',
            'event_end_date' => '2026-11-28',
            'total' => 1500000,
            'status' => 'Belum Dibayar',
        ]);

        $decUnpaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-DEC01',
            'event_name' => 'Event Desember Belum',
            'invoice_date' => '2026-11-20',
            'event_date' => '2026-12-01',
            'event_end_date' => '2026-12-01',
            'total' => 2000000,
            'status' => 'Belum Dibayar',
        ]);

        $decPartial = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-DEC02',
            'event_name' => 'Event Desember DP',
            'invoice_date' => '2026-12-02',
            'event_date' => '2026-12-15',
            'event_end_date' => '2026-12-15',
            'total' => 5000000,
            'down_payment' => 1500000,
            'dp_date' => '2026-12-03',
            'status' => 'Sebagian Dibayar',
        ]);

        $decPaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-DEC03',
            'event_name' => 'Event Desember Lunas',
            'invoice_date' => '2026-12-05',
            'event_date' => '2026-12-20',
            'event_end_date' => '2026-12-20',
            'total' => 3200000,
            'status' => 'Lunas',
        ]);

        $janNext = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2027-JAN01',
            'event_name' => 'Event Januari Depan',
            'invoice_date' => '2026-12-08',
            'event_date' => '2027-01-05',
            'event_end_date' => '2027-01-05',
            'total' => 4000000,
            'status' => 'Lunas',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        $component = Livewire::test(ListInvoices::class)
            ->assertSet('showAllPeriods', false)
            ->assertSet('summaryMonth', 12)
            ->assertSet('summaryYear', 2026)
            ->assertSee('Periode: Desember 2026')
            ->assertSee('Berdasarkan Tanggal Acara')
            ->assertCanSeeTableRecords([$decPaid, $decPartial, $decUnpaid])
            ->assertCanNotSeeTableRecords([$nov, $janNext]);

        $cards = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');

        $this->assertSame(1, $cards['Belum Dibayar']['count']);
        $this->assertSame(2000000, $cards['Belum Dibayar']['total_amount']);

        $this->assertSame(1, $cards['Sebagian Dibayar']['count']);
        $this->assertSame(5000000, $cards['Sebagian Dibayar']['total_amount']);
        $this->assertSame(3500000, $cards['Sebagian Dibayar']['remaining_amount']);

        $this->assertSame(1, $cards['Lunas']['count']);
        $this->assertSame(3200000, $cards['Lunas']['total_amount']);
    }

    public function test_filter_periode_berdasarkan_tanggal_acara_bukan_tanggal_invoice_atau_jatuh_tempo(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Asia/Jakarta'));

        // event_date November 2026 (lintas bulan 30 Nov - 2 Des), invoice_date dan due_date di Desember 2026
        $invNovEventDate = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-EVT-NOV',
            'event_name' => 'Acara November Terbit Desember',
            'invoice_date' => '2026-12-01',
            'event_date' => '2026-11-30',
            'event_end_date' => '2026-12-02',
            'due_date' => '2026-12-18',
            'total' => 2400000,
            'status' => 'Belum Dibayar',
        ]);

        // event_date Desember 2026, namun invoice_date di November 2026 dan due_date di Januari 2027
        $invDecEventDate = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-EVT-DEC',
            'event_name' => 'Acara Desember Terbit November',
            'invoice_date' => '2026-11-25',
            'event_date' => '2026-12-18',
            'event_end_date' => '2026-12-18',
            'due_date' => '2027-01-10',
            'total' => 3500000,
            'down_payment' => 1000000,
            'dp_date' => '2026-11-26',
            'status' => 'Sebagian Dibayar',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        // Default Desember 2026 hanya menghitung & menampilkan invDecEventDate (tidak double-count event lintas bulan dari Nov)
        $component = Livewire::test(ListInvoices::class)
            ->assertSee('Periode: Desember 2026')
            ->assertSee('Acara Desember Terbit November')
            ->assertCanSeeTableRecords([$invDecEventDate])
            ->assertCanNotSeeTableRecords([$invNovEventDate]);

        $decCards = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(0, $decCards['Belum Dibayar']['count']);
        $this->assertSame(1, $decCards['Sebagian Dibayar']['count']);
        $this->assertSame(3500000, $decCards['Sebagian Dibayar']['total_amount']);
        $this->assertSame(2500000, $decCards['Sebagian Dibayar']['remaining_amount']);

        // Pindah ke November 2026 langsung memperbarui kartu & tabel sesuai event_date November
        $component->set('summaryMonth', 11)
            ->set('summaryYear', 2026)
            ->assertSee('Periode: November 2026')
            ->assertCanSeeTableRecords([$invNovEventDate])
            ->assertCanNotSeeTableRecords([$invDecEventDate]);

        $novCards = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(1, $novCards['Belum Dibayar']['count']);
        $this->assertSame(2400000, $novCards['Belum Dibayar']['total_amount']);
        $this->assertSame(0, $novCards['Sebagian Dibayar']['count']);
    }

    public function test_semua_periode_dan_modal_konsisten_serta_mengecualikan_draft_dan_dibatalkan(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));

        $novUnpaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-NOV-U1',
            'event_name' => 'Gala Dinner Nov',
            'invoice_date' => '2026-12-01',
            'event_date' => '2026-11-10',
            'event_end_date' => '2026-11-10',
            'total' => 2000000,
            'status' => 'Belum Dibayar',
        ]);

        $novPartial = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-NOV-P1',
            'event_name' => 'Expo Nov',
            'invoice_date' => '2026-12-01',
            'event_date' => '2026-11-18',
            'event_end_date' => '2026-11-18',
            'total' => 4500000,
            'down_payment' => 1500000,
            'status' => 'Sebagian Dibayar',
        ]);

        $decUnpaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-DEC-U1',
            'event_name' => 'Konser Des',
            'invoice_date' => '2026-11-15',
            'event_date' => '2026-12-02',
            'event_end_date' => '2026-12-02',
            'total' => 3000000,
            'status' => 'Belum Dibayar',
        ]);

        $decPaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-DEC-L1',
            'event_name' => 'Wedding Des',
            'invoice_date' => '2026-11-20',
            'event_date' => '2026-12-14',
            'event_end_date' => '2026-12-14',
            'total' => 6000000,
            'status' => 'Lunas',
        ]);

        $old2025Paid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2025-L1',
            'event_name' => 'Event 2025',
            'invoice_date' => '2025-07-01',
            'event_date' => '2025-07-12',
            'event_end_date' => '2025-07-12',
            'total' => 2500000,
            'status' => 'Lunas',
        ]);

        $decDraft = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-DEC-DRF',
            'event_name' => 'Draft Des',
            'invoice_date' => '2026-12-05',
            'event_date' => '2026-12-22',
            'event_end_date' => '2026-12-22',
            'total' => 9900000,
            'status' => 'Draft',
        ]);

        $novCancelled = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-NOV-CAN',
            'event_name' => 'Batal Nov',
            'invoice_date' => '2026-11-21',
            'event_date' => '2026-11-25',
            'event_end_date' => '2026-11-25',
            'total' => 8800000,
            'status' => 'Dibatalkan',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        $component = Livewire::test(ListInvoices::class);

        // Buka modal Belum Dibayar di periode default (Desember 2026): hanya tampil decUnpaid
        $component->call('openStatusModal', 'Belum Dibayar')
            ->assertSeeHtml('data-modal-invoice="INV-PMT-2026-DEC-U1"')
            ->assertDontSeeHtml('data-modal-invoice="INV-PMT-2026-NOV-U1"');

        // Pindah ke November 2026 saat modal masih terbuka: isi modal & kartu langsung mengikuti November 2026
        $component->set('summaryMonth', 11)
            ->assertSee('Periode: November 2026')
            ->assertSeeHtml('data-modal-invoice="INV-PMT-2026-NOV-U1"')
            ->assertDontSeeHtml('data-modal-invoice="INV-PMT-2026-DEC-U1"')
            ->assertCanSeeTableRecords([$novUnpaid, $novPartial, $novCancelled])
            ->assertCanNotSeeTableRecords([$decUnpaid, $decPaid, $old2025Paid, $decDraft]);

        $novCards = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(1, $novCards['Belum Dibayar']['count']);
        $this->assertSame(1, $novCards['Sebagian Dibayar']['count']);
        $this->assertSame(3000000, $novCards['Sebagian Dibayar']['remaining_amount']);
        $this->assertSame(0, $novCards['Lunas']['count']);

        // Klik "Semua Periode": seluruh periode terakumulasi (kecuali Draft & Dibatalkan) dan tabel menampilkan semuanya
        $component->call('setAllPeriods')
            ->assertSet('showAllPeriods', true)
            ->assertSee('Periode: Semua Periode')
            ->assertSeeHtml('data-modal-invoice="INV-PMT-2026-NOV-U1"')
            ->assertSeeHtml('data-modal-invoice="INV-PMT-2026-DEC-U1"')
            ->assertCanSeeTableRecords([$novUnpaid, $novPartial, $decUnpaid, $decPaid, $old2025Paid, $decDraft, $novCancelled]);

        $allCards = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(2, $allCards['Belum Dibayar']['count']);
        $this->assertSame(5000000, $allCards['Belum Dibayar']['total_amount']);
        $this->assertSame(1, $allCards['Sebagian Dibayar']['count']);
        $this->assertSame(4500000, $allCards['Sebagian Dibayar']['total_amount']);
        $this->assertSame(3000000, $allCards['Sebagian Dibayar']['remaining_amount']);
        $this->assertSame(2, $allCards['Lunas']['count']);
        $this->assertSame(8500000, $allCards['Lunas']['total_amount']);

        // Tombol "Bulan Ini" mengembalikan ke periode bulan berjalan (Desember 2026)
        $component->call('selectCurrentPeriod')
            ->assertSet('showAllPeriods', false)
            ->assertSet('summaryMonth', 12)
            ->assertSet('summaryYear', 2026)
            ->assertSee('Periode: Desember 2026')
            ->assertCanSeeTableRecords([$decUnpaid, $decPaid, $decDraft])
            ->assertCanNotSeeTableRecords([$novUnpaid, $old2025Paid]);
    }

    public function test_daftar_tahun_dinamis_diambil_dari_tanggal_acara_dan_pilihan_bulan_lengkap(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));

        // event_date di 2024 dan 2027, sedangkan invoice_date di 2025 & 2026 -> tahun tersedia harus berdasar event_date (2027, 2026 berjalan, 2024; 2025 tidak ada)
        $inv2024 = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2024-001',
            'event_name' => 'Festival 2024',
            'invoice_date' => '2025-01-05',
            'event_date' => '2024-03-10',
            'event_end_date' => '2024-03-10',
            'total' => 2750000,
            'status' => 'Lunas',
        ]);

        $inv2027 = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2027-001',
            'event_name' => 'Festival 2027',
            'invoice_date' => '2026-12-01',
            'event_date' => '2027-02-14',
            'event_end_date' => '2027-02-14',
            'total' => 3100000,
            'status' => 'Belum Dibayar',
        ]);

        $service = app(InvoiceSummaryService::class);
        $years = $service->getAvailableInvoiceYears();

        $this->assertSame([2027 => 2027, 2026 => 2026, 2024 => 2024], $years);
        $this->assertSame(MonthHelper::getMonthOptions(), [
            1 => 'Januari',
            2 => 'Februari',
            3 => 'Maret',
            4 => 'April',
            5 => 'Mei',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'Agustus',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        $component = Livewire::test(ListInvoices::class)
            ->assertSeeHtml('<option value="2027">2027</option>')
            ->assertSeeHtml('<option value="2026">2026</option>')
            ->assertSeeHtml('<option value="2024">2024</option>')
            ->assertDontSeeHtml('<option value="2025">2025</option>')
            ->assertSeeHtml('<option value="1">Januari</option>')
            ->assertSeeHtml('<option value="12">Desember</option>')
            ->assertSee('Semua Periode')
            ->set('summaryYear', 2024)
            ->set('summaryMonth', 3)
            ->assertSee('Periode: Maret 2024')
            ->assertCanSeeTableRecords([$inv2024])
            ->assertCanNotSeeTableRecords([$inv2027]);

        $cards2024 = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(1, $cards2024['Lunas']['count']);
        $this->assertSame(2750000, $cards2024['Lunas']['total_amount']);

        $component->set('summaryYear', 2027)
            ->set('summaryMonth', 2)
            ->assertSee('Periode: Februari 2027')
            ->assertCanSeeTableRecords([$inv2027])
            ->assertCanNotSeeTableRecords([$inv2024]);
    }

    public function test_interaksi_konsisten_dengan_filter_status_pencarian_dan_otorisasi(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));

        $novAlphaPaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-ALPHA',
            'client_name' => 'Alpha Konser Management',
            'event_name' => 'Konser Alpha',
            'invoice_date' => '2026-12-01',
            'event_date' => '2026-11-10',
            'event_end_date' => '2026-11-10',
            'total' => 2000000,
            'status' => 'Lunas',
        ]);

        $novBetaPaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-BETA',
            'client_name' => 'Beta Wedding Organizer',
            'event_name' => 'Wedding Beta',
            'invoice_date' => '2026-12-02',
            'event_date' => '2026-11-12',
            'event_end_date' => '2026-11-12',
            'total' => 3000000,
            'status' => 'Lunas',
        ]);

        $novUnpaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-UNP',
            'client_name' => 'Unpaid Konser Organizer',
            'event_name' => 'Konser Unpaid',
            'invoice_date' => '2026-12-02',
            'event_date' => '2026-11-15',
            'event_end_date' => '2026-11-15',
            'total' => 1500000,
            'status' => 'Belum Dibayar',
        ]);

        $decGammaPaid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-GAMMA',
            'client_name' => 'Gamma Konser Agency',
            'event_name' => 'Konser Gamma',
            'invoice_date' => '2026-11-15',
            'event_date' => '2026-12-18',
            'event_end_date' => '2026-12-18',
            'total' => 4000000,
            'status' => 'Lunas',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        $component = Livewire::test(ListInvoices::class)
            ->set('summaryMonth', 11)
            ->set('summaryYear', 2026)
            ->filterTable('status', 'Lunas')
            ->searchTable('Konser')
            ->assertCanSeeTableRecords([$novAlphaPaid])
            ->assertCanNotSeeTableRecords([$novBetaPaid, $novUnpaid, $decGammaPaid]);

        // Pastikan summary cards November tetap akurat tanpa double counting saat tabel sedang difilter/dicari
        DB::enableQueryLog();
        DB::flushQueryLog();
        $cardsNov = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $summaryQueries = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains($q['query'], 'invoice_count'))
            ->count();
        DB::disableQueryLog();

        $this->assertSame(1, $summaryQueries);
        $this->assertSame(1, $cardsNov['Belum Dibayar']['count']);
        $this->assertSame(2, $cardsNov['Lunas']['count']);
        $this->assertSame(5000000, $cardsNov['Lunas']['total_amount']);

        // Pindah ke Semua Periode tidak menghapus status/pencarian tabel dan langsung menampilkan Alpha + Gamma
        $component->call('setAllPeriods')
            ->assertCanSeeTableRecords([$novAlphaPaid, $decGammaPaid])
            ->assertCanNotSeeTableRecords([$novBetaPaid, $novUnpaid]);

        $cardsAll = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(3, $cardsAll['Lunas']['count']);
        $this->assertSame(9000000, $cardsAll['Lunas']['total_amount']);

        // Role Karyawan tanpa hak akses invoice tetap diblokir 403
        $crewRole = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R03']);
        $crew = Karyawan::create([
            'karyawan_id' => 'K0009',
            'role_id' => $crewRole->role_id,
            'perusahaan_id' => 'P0001',
            'nik' => '999999999909',
            'nama_lengkap' => 'Crew Uji',
            'email' => 'crew@photomate.id',
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1995-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
        ]);

        $this->flushSession();
        $this->actingAs($crew->refresh());

        Livewire::test(ListInvoices::class)->assertForbidden();
    }

    public function test_daftar_event_dan_modal_detail_mengikuti_filter_periode_bulanan_serta_mendukung_jadwal_non_invoice(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'Asia/Jakarta'));

        $cabangSharing = Cabang::create([
            'cabang_id' => 'C0007',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Express Sharing Profit',
        ]);

        // Event November (bulan lalu, sudah selesai)
        $novInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-NOV-EVT',
            'event_name' => 'Gala Dinner November',
            'client_name' => 'PT November Jaya',
            'event_date' => '2026-11-18',
            'event_end_date' => '2026-11-18',
            'total' => 2800000,
            'status' => 'Lunas',
        ]);

        // Event Desember awal (sudah selesai dalam bulan berjalan) & Desember mendatang
        $decPastInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-DEC-PAST',
            'event_name' => 'Seminar Awal Desember',
            'client_name' => 'Kampus Malang',
            'event_date' => '2026-12-05',
            'event_end_date' => '2026-12-05',
            'total' => 1900000,
            'status' => 'Lunas',
        ]);

        $decUpcomingInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-DEC-UP',
            'event_name' => 'Year End Party Desember',
            'client_name' => 'Bank Jatim',
            'event_date' => '2026-12-26',
            'event_end_date' => '2026-12-26',
            'total' => 4500000,
            'status' => 'Belum Dibayar',
        ]);

        // Event Januari 2027 (bulan depan, tetap masih dalam 30 hari kalender dari 16 Des,
        // namun pada periode bulanan Desember 2026 TIDAK boleh tampil di Desember!)
        $janInvoice = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2027-JAN-EVT',
            'event_name' => 'Kickoff Januari 2027',
            'client_name' => 'PT Januari Maju',
            'event_date' => '2027-01-05',
            'event_end_date' => '2027-01-05',
            'total' => 3600000,
            'status' => 'Belum Dibayar',
        ]);

        // Schedule Non-Invoice Sharing Profit di tahun 2028 -> memastikan tahun 2028 tersedia & muncul di Februari 2028
        $futureSharingSchedule = Schedule::create([
            'cabang_id' => $cabangSharing->cabang_id,
            'service_category' => Schedule::CATEGORY_EXPRESS,
            'express_service_type' => Schedule::EXPRESS_SHARING_PROFIT,
            'client_name' => 'Mitra Bazar 2028',
            'title' => 'Bazar Sharing Profit 2028',
            'start_date' => '2028-02-14',
            'end_date' => '2028-02-14',
            'used' => 1,
            'capacity' => 2,
            'agreed_revenue' => 3000000,
            'is_active' => true,
            'sync_status' => Schedule::SYNC_STATUS_MANUAL,
        ]);

        $this->actingAs($this->makeSuperAdmin());

        // 1. Default Desember 2026: hanya event Desember (baik yang sudah selesai 5 Des maupun yang akan datang 26 Des),
        //    event 5 Jan 2027 (walaupun < 30 hari dari 16 Des) tidak boleh muncul di Desember 2026!
        $component = Livewire::test(ListInvoices::class)
            ->assertSeeInOrder([
                'Periode Invoices',
                'Periode: Desember 2026',
                'Event Periode Bulanan',
                '2 Event',
                '1–31 Desember 2026',
                'Belum Dibayar',
            ])
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2026-DEC-PAST"')
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2026-DEC-UP"')
            ->assertSee('Selesai')
            ->assertDontSeeHtml('data-upcoming-event="INV-PMT-2026-NOV-EVT"')
            ->assertDontSeeHtml('data-upcoming-event="INV-PMT-2027-JAN-EVT"')
            ->assertSeeHtml('<option value="2028">2028</option>');

        // 2. Pindah ke November 2026: event section menampilkan event November & modal detail tetap bisa dibuka
        $component->set('summaryMonth', 11)
            ->set('summaryYear', 2026)
            ->assertSee('Event Periode Bulanan')
            ->assertSee('1 Event')
            ->assertSee('1–30 November 2026')
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2026-NOV-EVT"')
            ->assertDontSeeHtml('data-upcoming-event="INV-PMT-2026-DEC-UP"')
            ->call('openEventDetailModal', 'inv-' . $novInvoice->id)
            ->assertSet('selectedUpcomingEventKey', 'inv-' . $novInvoice->id)
            ->assertSeeHtml('data-testid="event-detail-modal"')
            ->assertSee('Gala Dinner November')
            ->call('closeEventDetailModal');

        // 3. Pindah ke Januari 2027: hanya event Januari 2027 yang muncul
        $component->set('summaryMonth', 1)
            ->set('summaryYear', 2027)
            ->assertSee('1–31 Januari 2027')
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2027-JAN-EVT"')
            ->assertDontSeeHtml('data-upcoming-event="INV-PMT-2026-DEC-UP"');

        // 4. Pindah ke Februari 2028: jadwal non-invoice Sharing Profit 2028 tampil sesuai periode
        $component->set('summaryMonth', 2)
            ->set('summaryYear', 2028)
            ->assertSee('1–29 Februari 2028')
            ->assertSeeHtml('data-upcoming-event="sch-' . $futureSharingSchedule->id . '"')
            ->assertSee('Bazar Sharing Profit 2028');

        // 5. Klik Semua Periode: heading menjadi Daftar Event, seluruh 5 event tampil
        $component->call('setAllPeriods')
            ->assertSee('Daftar Event')
            ->assertSee('5 Event')
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2026-NOV-EVT"')
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2026-DEC-PAST"')
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2026-DEC-UP"')
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2027-JAN-EVT"')
            ->assertSeeHtml('data-upcoming-event="sch-' . $futureSharingSchedule->id . '"');

        // 6. Kembali ke Bulan Ini (Desember 2026)
        $component->call('selectCurrentPeriod')
            ->assertSee('Event Periode Bulanan')
            ->assertSee('2 Event')
            ->assertSeeHtml('data-upcoming-event="INV-PMT-2026-DEC-UP"')
            ->assertDontSeeHtml('data-upcoming-event="INV-PMT-2027-JAN-EVT"');
    }

    protected function makeSuperAdmin(): Karyawan
    {
        $role = Role::firstOrCreate(
            ['name' => 'Super Admin', 'guard_name' => 'web'],
            ['role_id' => 'R01'],
        );

        $user = Karyawan::create([
            'karyawan_id' => 'K0001',
            'role_id' => $role->role_id,
            'perusahaan_id' => 'P0001',
            'nik' => '999999999999',
            'nama_lengkap' => 'Super Admin Uji',
            'email' => 'superadmin@photomate.id',
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
        ]);

        return $user->refresh();
    }

    protected function makeInvoice(array $attributes = []): Invoice
    {
        return Invoice::create(array_merge([
            'client_name' => 'Keluarga Uji',
            'event_name' => 'Wedding Uji',
            'event_location' => 'Malang',
            'person_in_charge' => 'PIC Uji',
            'event_date' => '2026-12-20',
            'event_end_date' => '2026-12-20',
            'invoice_date' => '2026-12-01',
            'due_date' => '2026-12-15',
            'subtotal' => 2500000,
            'discount' => 0,
            'total' => 2500000,
            'down_payment' => 0,
            'status' => 'Belum Dibayar',
            'notes' => null,
        ], $attributes));
    }
}
