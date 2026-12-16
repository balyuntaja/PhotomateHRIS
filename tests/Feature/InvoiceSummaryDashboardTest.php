<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\FinancialTransaction;
use App\Models\Invoice;
use App\Models\Karyawan;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Services\InvoiceSummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceSummaryDashboardTest extends TestCase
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

    public function test_halaman_invoices_menampilkan_dashboard_ringkasan_di_bawah_judul_dan_di_atas_tabel(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-05 10:00:00', 'Asia/Jakarta'));

        $admin = $this->makeSuperAdmin();
        $invoice = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-101',
            'event_name' => 'Muhammadiyah Musyda XXIV',
            'client_name' => 'PDM Malang',
            'event_date' => '2026-10-10',
            'event_end_date' => '2026-10-10',
            'total' => 2699000,
            'status' => 'Belum Dibayar',
        ]);

        $response = $this->actingAs($admin)->get('/admin/invoices');

        $response->assertOk();
        $response->assertSeeInOrder([
            'Invoices',
            'Event Periode Bulanan',
            'Muhammadiyah Musyda XXIV',
            'Belum Dibayar',
            'Sebagian Dibayar',
            'Lunas',
            $invoice->invoice_number,
        ]);
    }

    public function test_event_30_hari_ke_depan_menggunakan_timezone_jakarta_diurutkan_terdekat_dan_tanpa_duplikasi_multi_hari(): void
    {
        // 2026-10-09 18:30 UTC adalah 2026-10-10 01:30 WIB (hari ini di Asia/Jakarta = 10 Oktober 2026)
        Carbon::setTestNow(Carbon::parse('2026-10-09 18:30:00', 'UTC'));

        // Sudah lewat di WIB (9 Oktober 2026), walaupun di UTC masih tanggal 9 Oktober
        $lewat = $this->makeInvoice([
            'invoice_number' => 'INV-PAST-001',
            'event_name' => 'Event Kemarin WIB',
            'event_date' => '2026-10-09',
            'event_end_date' => '2026-10-09',
        ]);

        // Multi-hari yang sudah selesai kemarin (7-9 Oktober 2026) -> harus tidak tampil
        $multiLewat = $this->makeInvoice([
            'invoice_number' => 'INV-PAST-002',
            'event_name' => 'Festival Lampau Multi Hari',
            'event_date' => '2026-10-07',
            'event_end_date' => '2026-10-09',
        ]);

        // Multi-hari sedang berlangsung hari ini (9-11 Oktober 2026) -> tampil 1 kali & paling atas
        $sedangBerlangsung = $this->makeInvoice([
            'invoice_number' => 'INV-NOW-001',
            'event_name' => 'Expo Malang Raya',
            'client_name' => 'Pemkot Malang',
            'event_date' => '2026-10-09',
            'event_end_date' => '2026-10-11',
            'total' => 4500000,
            'status' => 'Sebagian Dibayar',
            'down_payment' => 2000000,
        ]);

        // Event 10 hari lagi
        $tengah = $this->makeInvoice([
            'invoice_number' => 'INV-UP-002',
            'event_name' => 'Gathering PT Sampoerna 2026',
            'client_name' => 'PT HM Sampoerna',
            'event_date' => '2026-10-20',
            'event_end_date' => '2026-10-20',
            'total' => 3200000,
            'status' => 'Belum Dibayar',
        ]);

        // Event multi-hari 19-21 hari lagi -> tampil hanya 1 kali dengan rentang tanggal penuh
        $multiMendatang = $this->makeInvoice([
            'invoice_number' => 'INV-UP-003',
            'event_name' => 'Halloween Blockparty 2026',
            'client_name' => 'Blockparty Organizer',
            'event_date' => '2026-10-29',
            'event_end_date' => '2026-10-31',
            'total' => 5400000,
            'status' => 'Lunas',
        ]);

        // Tepat batas H+30 dari 10 Oktober 2026 = 9 November 2026 -> masih masuk
        $batas30Hari = $this->makeInvoice([
            'invoice_number' => 'INV-UP-004',
            'event_name' => 'Konser Akhir Periode 30 Hari',
            'event_date' => '2026-11-09',
            'event_end_date' => '2026-11-09',
        ]);

        // H+31 (10 November 2026) -> di luar 30 hari ke depan
        $luarRentang = $this->makeInvoice([
            'invoice_number' => 'INV-OUT-005',
            'event_name' => 'Event Bulan Depan Lewat 30 Hari',
            'event_date' => '2026-11-10',
            'event_end_date' => '2026-11-10',
        ]);

        // Dibatalkan -> tidak ditampilkan pada agenda event mendatang
        $dibatalkan = $this->makeInvoice([
            'invoice_number' => 'INV-CAN-006',
            'event_name' => 'Event Batal Dilaksanakan',
            'event_date' => '2026-10-15',
            'event_end_date' => '2026-10-15',
            'status' => 'Dibatalkan',
        ]);

        $service = app(InvoiceSummaryService::class);
        $events = $service->getUpcomingEvents();

        $this->assertCount(4, $events);
        $this->assertSame([
            $sedangBerlangsung->id,
            $tengah->id,
            $multiMendatang->id,
            $batas30Hari->id,
        ], $events->pluck('id')->all());

        // Pastikan multi-hari muncul satu kali dengan seluruh rentang tanggal
        $this->assertSame(1, $events->where('event_name', 'Halloween Blockparty 2026')->count());
        $this->assertSame('29–31 Oktober 2026', $events->firstWhere('id', $multiMendatang->id)['event_date_label']);
        $this->assertSame('9–11 Oktober 2026', $events->firstWhere('id', $sedangBerlangsung->id)['event_date_label']);
        $this->assertSame('20 Oktober 2026', $events->firstWhere('id', $tengah->id)['event_date_label']);

        // Pastikan event lewat, H+31, dan dibatalkan tidak masuk
        $ids = $events->pluck('id')->all();
        $this->assertNotContains($lewat->id, $ids);
        $this->assertNotContains($multiLewat->id, $ids);
        $this->assertNotContains($luarRentang->id, $ids);
        $this->assertNotContains($dibatalkan->id, $ids);
    }

    public function test_event_periode_bulanan_menggunakan_timezone_jakarta_dan_menangani_event_selesai_serta_multi_hari(): void
    {
        // 2026-10-09 18:30 UTC = 2026-10-10 01:30 WIB (Oktober 2026)
        Carbon::setTestNow(Carbon::parse('2026-10-09 18:30:00', 'UTC'));

        // Event awal bulan Oktober yang sudah selesai (8-9 Oktober 2026) -> tetap masuk periode Oktober 2026 dengan status "Selesai"
        $selesaiAwalBulan = $this->makeInvoice([
            'invoice_number' => 'INV-OCT-PAST',
            'event_name' => 'Event Awal Oktober Selesai',
            'event_date' => '2026-10-08',
            'event_end_date' => '2026-10-09',
        ]);

        // Event akhir bulan September (29-30 September 2026) -> di luar Oktober 2026
        $september = $this->makeInvoice([
            'invoice_number' => 'INV-SEP-001',
            'event_name' => 'Event Bulan Lalu',
            'event_date' => '2026-09-29',
            'event_end_date' => '2026-09-30',
        ]);

        // Multi-hari sedang berlangsung (9-11 Oktober 2026) -> tampil 1 kali
        $sedangBerlangsung = $this->makeInvoice([
            'invoice_number' => 'INV-OCT-NOW',
            'event_name' => 'Expo Malang Raya',
            'event_date' => '2026-10-09',
            'event_end_date' => '2026-10-11',
        ]);

        // Akhir Oktober (29-31 Oktober 2026) -> tampil 1 kali
        $akhirOktober = $this->makeInvoice([
            'invoice_number' => 'INV-OCT-END',
            'event_name' => 'Halloween Blockparty 2026',
            'event_date' => '2026-10-29',
            'event_end_date' => '2026-10-31',
        ]);

        // Awal November (2 November 2026) -> tidak masuk Oktober 2026, tapi masuk November 2026
        $november = $this->makeInvoice([
            'invoice_number' => 'INV-NOV-001',
            'event_name' => 'Event November Awal',
            'event_date' => '2026-11-02',
            'event_end_date' => '2026-11-02',
        ]);

        // Dibatalkan di Oktober -> tidak ditampilkan
        $dibatalkan = $this->makeInvoice([
            'invoice_number' => 'INV-OCT-CAN',
            'event_name' => 'Event Oktober Batal',
            'event_date' => '2026-10-15',
            'event_end_date' => '2026-10-15',
            'status' => 'Dibatalkan',
        ]);

        $service = app(InvoiceSummaryService::class);
        $octoberEvents = $service->getPeriodEvents(2026, 10);

        $this->assertSame([
            $selesaiAwalBulan->id,
            $sedangBerlangsung->id,
            $akhirOktober->id,
        ], $octoberEvents->pluck('id')->all());

        $this->assertSame('Selesai', $octoberEvents->firstWhere('id', $selesaiAwalBulan->id)['relative_day_label']);
        $this->assertTrue($octoberEvents->firstWhere('id', $selesaiAwalBulan->id)['is_past']);
        $this->assertSame('Sedang berlangsung', $octoberEvents->firstWhere('id', $sedangBerlangsung->id)['relative_day_label']);
        $this->assertFalse($octoberEvents->firstWhere('id', $sedangBerlangsung->id)['is_past']);
        $this->assertNotContains($september->id, $octoberEvents->pluck('id')->all());
        $this->assertNotContains($november->id, $octoberEvents->pluck('id')->all());
        $this->assertNotContains($dibatalkan->id, $octoberEvents->pluck('id')->all());

        $novemberEvents = $service->getPeriodEvents(2026, 11);
        $this->assertSame([$november->id], $novemberEvents->pluck('id')->all());

        // Mode Semua Periode mengurutkan event mendatang/berlangsung terlebih dulu, lalu event lampau terbaru dulu
        $allEvents = $service->getPeriodEvents(null, null);
        $this->assertSame([
            $sedangBerlangsung->id,
            $akhirOktober->id,
            $november->id,
            $selesaiAwalBulan->id,
            $september->id,
        ], $allEvents->pluck('id')->all());
    }

    public function test_empty_state_tampil_jika_tidak_ada_event_dalam_periode_bulanan(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 09:00:00', 'Asia/Jakarta'));

        // Hanya ada invoice di luar periode Oktober 2026
        $this->makeInvoice([
            'event_name' => 'Wedding Masa Lalu',
            'event_date' => '2026-08-01',
            'event_end_date' => '2026-08-01',
            'status' => 'Lunas',
        ]);
        $this->makeInvoice([
            'event_name' => 'Wedding Tahun Depan',
            'event_date' => '2027-01-15',
            'event_end_date' => '2027-01-15',
            'status' => 'Belum Dibayar',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        Livewire::test(ListInvoices::class)
            ->assertSee('Event Periode Bulanan')
            ->assertSee('Tidak ada event pada periode Oktober 2026')
            ->assertSee('1–31 Oktober 2026');
    }

    public function test_ringkasan_status_pembayaran_menghitung_seluruh_invoice_tanpa_draft_dan_dengan_satu_query_agregat(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 09:00:00', 'Asia/Jakarta'));

        // Belum Dibayar: 1 masa lalu + 1 masa depan > 30 hari (tetap harus terhitung = 2)
        $this->makeInvoice(['event_date' => '2026-05-01', 'total' => 1500000, 'status' => 'Belum Dibayar']);
        $this->makeInvoice(['event_date' => '2026-12-25', 'total' => 2500000, 'status' => 'Belum Dibayar']);

        // Sebagian Dibayar: 1 invoice (total 3.000.000, DP 1.000.000 -> sisa 2.000.000)
        $this->makeInvoice([
            'event_date' => '2026-10-20',
            'total' => 3000000,
            'down_payment' => 1000000,
            'status' => 'Sebagian Dibayar',
        ]);

        // Lunas: 3 invoice
        $this->makeInvoice(['event_date' => '2026-01-10', 'total' => 2000000, 'status' => 'Lunas']);
        $this->makeInvoice(['event_date' => '2026-10-15', 'total' => 2200000, 'status' => 'Lunas']);
        $this->makeInvoice(['event_date' => '2026-11-30', 'total' => 1800000, 'status' => 'Lunas']);

        // Draft & Dibatalkan: TIDAK BOLEH masuk ke 3 kartu ringkasan
        $this->makeInvoice(['event_date' => '2026-10-18', 'total' => 9999000, 'status' => 'Draft']);
        $this->makeInvoice(['event_date' => '2026-10-19', 'total' => 8888000, 'status' => 'Dibatalkan']);

        $service = app(InvoiceSummaryService::class);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $cards = $service->getPaymentStatusSummary();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Pastikan hanya 1 query SQL agregat untuk seluruh 3 kartu (tanpa query berulang per kartu)
        $this->assertCount(1, $queries);
        $this->assertCount(3, $cards);

        $byStatus = collect($cards)->keyBy('status');

        $this->assertSame(2, $byStatus['Belum Dibayar']['count']);
        $this->assertSame(4000000, $byStatus['Belum Dibayar']['total_amount']);
        $this->assertSame(4000000, $byStatus['Belum Dibayar']['remaining_amount']);

        $this->assertSame(1, $byStatus['Sebagian Dibayar']['count']);
        $this->assertSame(3000000, $byStatus['Sebagian Dibayar']['total_amount']);
        $this->assertSame(1000000, $byStatus['Sebagian Dibayar']['paid_amount']);
        $this->assertSame(2000000, $byStatus['Sebagian Dibayar']['remaining_amount']);

        $this->assertSame(3, $byStatus['Lunas']['count']);
        $this->assertSame(6000000, $byStatus['Lunas']['total_amount']);
        $this->assertSame(0, $byStatus['Lunas']['remaining_amount']);
    }

    public function test_klik_kartu_status_menampilkan_modal_detail_invoice_aktual_dan_tautan_detail(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00', 'Asia/Jakarta'));

        $unpaid1 = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-201',
            'event_name' => 'Muhammadiyah Musyda XXIV',
            'client_name' => 'PDM Kota Malang',
            'event_date' => '2026-10-10',
            'event_end_date' => '2026-10-10',
            'total' => 2699000,
            'status' => 'Belum Dibayar',
        ]);

        $unpaid2 = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-202',
            'event_name' => 'Halloween Blockparty 2026',
            'client_name' => 'Blockparty ID',
            'event_date' => '2026-10-29',
            'event_end_date' => '2026-10-31',
            'total' => 5000000,
            'status' => 'Belum Dibayar',
        ]);

        $partial = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-203',
            'event_name' => 'Gathering PT Sampoerna 2026',
            'client_name' => 'PT HM Sampoerna',
            'event_date' => '2026-10-20',
            'event_end_date' => '2026-10-20',
            'total' => 3500000,
            'down_payment' => 1500000,
            'dp_date' => '2026-10-02',
            'status' => 'Sebagian Dibayar',
        ]);

        $paid = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-204',
            'event_name' => 'Gala Dinner Bank Jatim',
            'client_name' => 'Bank Jatim',
            'event_date' => '2026-10-25',
            'event_end_date' => '2026-10-25',
            'total' => 4200000,
            'status' => 'Lunas',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        // 1. Klik kartu Belum Dibayar
        $component = Livewire::test(ListInvoices::class)
            ->call('openStatusModal', 'Belum Dibayar')
            ->assertSet('selectedPaymentStatus', 'Belum Dibayar')
            ->assertSee('Daftar Event — Belum Dibayar')
            ->assertSee('Muhammadiyah Musyda XXIV')
            ->assertSee('10 Oktober 2026')
            ->assertSee('Halloween Blockparty 2026')
            ->assertSee('29–31 Oktober 2026')
            ->assertSeeHtml('data-modal-invoice="INV-PMT-2026-201"')
            ->assertSeeHtml('data-modal-invoice="INV-PMT-2026-202"')
            ->assertDontSeeHtml('data-modal-invoice="INV-PMT-2026-203"')
            ->assertDontSeeHtml('data-modal-invoice="INV-PMT-2026-204"')
            ->assertSee('PDM Kota Malang')
            ->assertSee('Rp 2.699.000')
            ->assertSee(InvoiceResource::getUrl('edit', ['record' => $unpaid1->id]))
            ->assertSee(InvoiceResource::getUrl('edit', ['record' => $unpaid2->id]));

        // Uji pencarian cepat di dalam modal Belum Dibayar
        $component->set('statusModalSearch', 'Halloween')
            ->assertSeeHtml('data-modal-invoice="INV-PMT-2026-202"')
            ->assertDontSeeHtml('data-modal-invoice="INV-PMT-2026-201"');

        // 2. Klik kartu Sebagian Dibayar -> nominal DP & sisa pembayaran tampil akurat
        $component->call('openStatusModal', 'Sebagian Dibayar')
            ->assertSet('selectedPaymentStatus', 'Sebagian Dibayar')
            ->assertSee('Daftar Event — Sebagian Dibayar')
            ->assertSee('Gathering PT Sampoerna 2026')
            ->assertSee('INV-PMT-2026-203')
            ->assertSee('Rp 3.500.000')
            ->assertSee('Rp 1.500.000')
            ->assertSee('Rp 2.000.000')
            ->assertSee(InvoiceResource::getUrl('edit', ['record' => $partial->id]));

        // 3. Klik kartu Lunas
        $component->call('openStatusModal', 'Lunas')
            ->assertSet('selectedPaymentStatus', 'Lunas')
            ->assertSee('Daftar Event — Lunas')
            ->assertSee('Gala Dinner Bank Jatim')
            ->assertSee('INV-PMT-2026-204')
            ->assertSee('Rp 4.200.000')
            ->assertSee(InvoiceResource::getUrl('edit', ['record' => $paid->id]));

        // 4. Tutup modal
        $component->call('closeStatusModal')
            ->assertSet('selectedPaymentStatus', null)
            ->assertDontSee('Daftar Event — Lunas');
    }

    public function test_perubahan_pembayaran_dan_invoice_baru_otomatis_memperbarui_ringkasan_tanpa_mengubah_transaksi_keuangan(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00', 'Asia/Jakarta'));

        $invoice = $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-301',
            'event_name' => 'Wedding Rina & Budi',
            'event_date' => '2026-10-18',
            'event_end_date' => '2026-10-18',
            'total' => 2599000,
            'status' => 'Belum Dibayar',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        $component = Livewire::test(ListInvoices::class);

        $initialCards = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(1, $initialCards['Belum Dibayar']['count']);
        $this->assertSame(0, $initialCards['Lunas']['count']);

        // Tandai lunas lewat aksi tabel yang sudah ada (markAsPaid)
        $component->callTableAction('markAsPaid', $invoice);

        $updatedCards = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(0, $updatedCards['Belum Dibayar']['count']);
        $this->assertSame(1, $updatedCards['Lunas']['count']);
        $this->assertSame(2599000, $updatedCards['Lunas']['total_amount']);

        // Pastikan mekanisme transaksi keuangan yang sudah berjalan tetap utuh
        $this->assertDatabaseCount('financial_transactions', 1);
        $this->assertSame(2599000, FinancialTransaction::firstOrFail()->amount);

        // Tambahkan invoice baru Sebagian Dibayar -> langsung masuk perhitungan
        $this->makeInvoice([
            'invoice_number' => 'INV-PMT-2026-302',
            'event_name' => 'Corporate Gathering Baru',
            'event_date' => '2026-10-22',
            'event_end_date' => '2026-10-23',
            'total' => 4000000,
            'down_payment' => 1500000,
            'status' => 'Sebagian Dibayar',
        ]);

        $afterCreateCards = collect($component->instance()->getDashboardViewData()['paymentSummaryCards'])->keyBy('status');
        $this->assertSame(1, $afterCreateCards['Sebagian Dibayar']['count']);
        $this->assertSame(4000000, $afterCreateCards['Sebagian Dibayar']['total_amount']);
        $this->assertSame(2500000, $afterCreateCards['Sebagian Dibayar']['remaining_amount']);
    }

    public function test_format_rentang_tanggal_lintas_bulan_dan_lintas_tahun(): void
    {
        $this->assertSame(
            '30 Oktober – 2 November 2026',
            InvoiceSummaryService::formatEventDateRange(
                Carbon::parse('2026-10-30'),
                Carbon::parse('2026-11-02'),
            )
        );

        $this->assertSame(
            '30 Desember 2026 – 2 Januari 2027',
            InvoiceSummaryService::formatEventDateRange(
                Carbon::parse('2026-12-30'),
                Carbon::parse('2027-01-02'),
            )
        );

        $this->assertSame(
            '08 Des 2026',
            InvoiceSummaryService::formatCompactEventDateRange(Carbon::parse('2026-12-08'))
        );
        $this->assertSame(
            '09–11 Okt 2026',
            InvoiceSummaryService::formatCompactEventDateRange(
                Carbon::parse('2026-10-09'),
                Carbon::parse('2026-10-11'),
            )
        );
        $this->assertSame(
            '30 Okt – 02 Nov 2026',
            InvoiceSummaryService::formatCompactEventDateRange(
                Carbon::parse('2026-10-30'),
                Carbon::parse('2026-11-02'),
            )
        );
        $this->assertSame(
            '30 Des 2026 – 02 Jan 2027',
            InvoiceSummaryService::formatCompactEventDateRange(
                Carbon::parse('2026-12-30'),
                Carbon::parse('2027-01-02'),
            )
        );
    }

    public function test_date_badge_agenda_mendukung_satu_hari_dan_multi_hari(): void
    {
        $single = InvoiceSummaryService::formatDateBadge(Carbon::parse('2026-10-10'));
        $this->assertSame(['month_label' => 'Okt', 'day_label' => '10', 'is_multi_day' => false], $single);

        $sameMonth = InvoiceSummaryService::formatDateBadge(
            Carbon::parse('2026-10-29'),
            Carbon::parse('2026-10-31'),
        );
        $this->assertSame(['month_label' => 'Okt', 'day_label' => '29–31', 'is_multi_day' => true], $sameMonth);

        $crossMonth = InvoiceSummaryService::formatDateBadge(
            Carbon::parse('2026-10-30'),
            Carbon::parse('2026-11-02'),
        );
        $this->assertSame(['month_label' => 'Okt–Nov', 'day_label' => '30–2', 'is_multi_day' => true], $crossMonth);
    }

    public function test_agenda_grid_card_menampilkan_hierarki_informasi_limit_enam_dan_tombol_lihat_semua(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00', 'Asia/Jakarta'));

        $statuses = ['Belum Dibayar', 'Sebagian Dibayar', 'Lunas'];

        for ($i = 1; $i <= 8; $i++) {
            $day = str_pad((string) (9 + $i), 2, '0', STR_PAD_LEFT);
            $status = $statuses[($i - 1) % count($statuses)];

            $this->makeInvoice([
                'invoice_number' => "INV-AGENDA-00{$i}",
                'event_name' => "Agenda Event Ke-{$i}",
                'client_name' => "Klien Agenda {$i}",
                'event_date' => "2026-10-{$day}",
                'event_end_date' => "2026-10-{$day}",
                'total' => 2500000 + ($i * 100000),
                'down_payment' => $status === 'Sebagian Dibayar' ? 1000000 : 0,
                'status' => $status,
            ]);
        }

        // Invoice berstatus Draft tidak boleh muncul pada Event 30 Hari ke Depan
        $this->makeInvoice([
            'invoice_number' => 'INV-DRAFT-EXCLUDED',
            'event_name' => 'Agenda Draft Tersembunyi',
            'client_name' => 'Klien Draft',
            'event_date' => '2026-10-12',
            'event_end_date' => '2026-10-12',
            'total' => 9999000,
            'status' => 'Draft',
        ]);

        $this->actingAs($this->makeSuperAdmin());

        $component = Livewire::test(ListInvoices::class)
            ->assertSee('Event Periode Bulanan')
            ->assertSee('8 Event')
            ->assertSeeHtml('data-testid="upcoming-events-grid"')
            ->assertSeeHtml('data-testid="upcoming-service-filter"')
            ->assertSeeHtml('grid-cols-1 gap-3 md:grid-cols-2')
            ->assertSeeInOrder([
                '10 Okt 2026',
                '5 hari lagi',
                'Express Sewa',
                'Agenda Event Ke-1',
                'Klien Agenda 1',
                'INV-AGENDA-001',
                'Belum Dibayar',
                'Rp 2.600.000',
                'Belum Terjadwal',
                'Detail',
                'Invoice',
                'Buat Schedule',
            ])
            ->assertSeeHtml('break-words')
            ->assertSee('Sebagian Dibayar')
            ->assertSee('Lunas')
            ->assertDontSee('Agenda Draft Tersembunyi')
            ->assertDontSeeHtml('data-upcoming-event="INV-DRAFT-EXCLUDED"')
            ->assertSeeHtml('data-upcoming-event="INV-AGENDA-001"')
            ->assertSeeHtml('data-upcoming-event="INV-AGENDA-006"')
            ->assertDontSeeHtml('data-upcoming-event="INV-AGENDA-007"')
            ->assertDontSeeHtml('data-upcoming-event="INV-AGENDA-008"')
            ->assertSee('Lihat Semua Event (8)');

        $firstInvoiceId = Invoice::where('invoice_number', 'INV-AGENDA-001')->value('id');
        $component->assertSeeHtml('href="' . InvoiceResource::getUrl('edit', ['record' => $firstInvoiceId]) . '"');

        // Klik Lihat Semua Event -> menampilkan seluruh 8 event tanpa duplikasi
        $component->call('toggleUpcomingEvents')
            ->assertSet('showAllUpcomingEvents', true)
            ->assertSeeHtml('data-upcoming-event="INV-AGENDA-007"')
            ->assertSeeHtml('data-upcoming-event="INV-AGENDA-008"')
            ->assertSee('Sembunyikan Daftar Event');

        // Klik kembali untuk meringkas tampilan menjadi 6 card
        $component->call('toggleUpcomingEvents')
            ->assertSet('showAllUpcomingEvents', false)
            ->assertSeeHtml('data-upcoming-event="INV-AGENDA-006"')
            ->assertDontSeeHtml('data-upcoming-event="INV-AGENDA-007"')
            ->assertDontSeeHtml('data-upcoming-event="INV-AGENDA-008"');
    }

    public function test_tombol_lihat_semua_tidak_tampil_jika_event_maksimal_enam(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00', 'Asia/Jakarta'));

        for ($i = 1; $i <= 6; $i++) {
            $day = str_pad((string) (9 + $i), 2, '0', STR_PAD_LEFT);
            $this->makeInvoice([
                'invoice_number' => "INV-SIX-00{$i}",
                'event_name' => "Event Enam Ke-{$i}",
                'event_date' => "2026-10-{$day}",
                'event_end_date' => "2026-10-{$day}",
                'status' => 'Belum Dibayar',
            ]);
        }

        $this->actingAs($this->makeSuperAdmin());

        Livewire::test(ListInvoices::class)
            ->assertSee('6 Event')
            ->assertSeeHtml('data-upcoming-event="INV-SIX-001"')
            ->assertSeeHtml('data-upcoming-event="INV-SIX-006"')
            ->assertDontSeeHtml('data-testid="toggle-upcoming-events"')
            ->assertDontSee('Lihat Semua Event');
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
            'event_date' => '2026-10-12',
            'event_end_date' => '2026-10-12',
            'invoice_date' => '2026-10-05',
            'due_date' => '2026-10-05',
            'subtotal' => 2599000,
            'discount' => 0,
            'total' => 2599000,
            'down_payment' => 0,
            'status' => 'Belum Dibayar',
            'notes' => null,
        ], $attributes));
    }
}
