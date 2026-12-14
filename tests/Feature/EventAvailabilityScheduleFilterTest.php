<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Schedule;
use App\Services\InvoiceScheduleSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EventAvailabilityScheduleFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_halaman_ketersediaan_hanya_menampilkan_event_mendatang_dan_sedang_berlangsung_sesuai_timezone_jakarta(): void
    {
        // 2026-12-08 18:30 UTC == 2026-12-09 01:30 Asia/Jakarta (hari ini = 2026-12-09)
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:30:00', 'UTC'));

        // 1. Event bulan Agustus 2026 (sudah selesai jauh sebelumnya) -> tetap di DB, tidak tampil
        $augustPast = Schedule::create([
            'title' => 'Event Agustus 2026 Lampau',
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-12',
            'used' => 2,
            'capacity' => 2,
        ]);

        // 2. Event selesai tepat kemarin di WIB (2026-12-08) -> tidak tampil
        $yesterdayEnded = Schedule::create([
            'title' => 'Event Selesai Kemarin WIB',
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-08',
            'used' => 1,
            'capacity' => 2,
        ]);

        // 3. Event yang tanggal selesainya TEPAT hari ini di WIB (2026-12-09) -> tetap tampil
        $endsToday = Schedule::create([
            'title' => 'Event Berakhir Hari Ini',
            'start_date' => '2026-12-09',
            'end_date' => '2026-12-09',
            'used' => 1,
            'capacity' => 2,
        ]);

        // 4. Event multi-hari yang sedang berlangsung (2026-12-08 s/d 2026-12-10) -> tampil 1 kali
        $ongoing = Schedule::create([
            'title' => 'Event Sedang Berlangsung Multi Hari',
            'start_date' => '2026-12-08',
            'end_date' => '2026-12-10',
            'used' => 1,
            'capacity' => 2,
        ]);

        // 5. Dua event mendatang di tanggal sama untuk menguji urutan & tidak ada deduplikasi/penghapusan
        $upcomingLater = Schedule::create([
            'title' => 'Event Tahun Baru 2027',
            'start_date' => '2027-01-02',
            'end_date' => '2027-01-03',
            'used' => 1,
            'capacity' => 2,
        ]);
        $upcomingSooner = Schedule::create([
            'title' => 'Event Pertengahan Desember',
            'start_date' => '2026-12-15',
            'end_date' => '2026-12-15',
            'used' => 1,
            'capacity' => 2,
        ]);

        // 6. Invoice berstatus Draft terhubung ke schedule nonaktif tidak boleh bocor ke daftar publik
        $draftInvoice = Invoice::create([
            'client_name' => 'Klien Draft',
            'event_name' => 'Event Draft Tertahan',
            'event_location' => 'Malang',
            'person_in_charge' => 'PIC',
            'event_date' => '2026-12-20',
            'event_end_date' => '2026-12-20',
            'invoice_date' => '2026-12-01',
            'due_date' => '2026-12-10',
            'subtotal' => 2000000,
            'discount' => 0,
            'total' => 2000000,
            'status' => 'Belum Dibayar',
        ]);
        app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($draftInvoice);
        $draftInvoice->update(['status' => 'Draft']);

        $response = $this->get('/availability');
        $response->assertOk();

        $cmsData = $response->viewData('cmsData');
        $this->assertSame('2026-12-09', $cmsData['today']);

        $returnedTitles = collect($cmsData['schedules'])->pluck('title')->all();

        // Diurutkan berdasarkan Tanggal Mulai paling dekat (2026-12-08, 2026-12-09, 2026-12-15, 2027-01-02)
        $this->assertSame([
            'Event Sedang Berlangsung Multi Hari',
            'Event Berakhir Hari Ini',
            'Event Pertengahan Desember',
            'Event Tahun Baru 2027',
        ], $returnedTitles);

        // Event masa lalu & draft tidak tampil
        $this->assertNotContains('Event Agustus 2026 Lampau', $returnedTitles);
        $this->assertNotContains('Event Selesai Kemarin WIB', $returnedTitles);
        $this->assertNotContains('Event Draft Tertahan', $returnedTitles);

        // Histori database tetap utuh (tidak dihapus)
        $this->assertDatabaseHas('schedules', ['id' => $augustPast->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('schedules', ['id' => $yesterdayEnded->id, 'deleted_at' => null]);
        $this->assertSame(7, Schedule::count());
    }

    public function test_kembali_kosong_ketika_hanya_ada_event_historis_tanpa_menghapus_database(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));

        Schedule::create([
            'title' => 'Event Historis Oktober',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-03',
            'used' => 2,
            'capacity' => 2,
        ]);

        $response = $this->get('/availability');
        $response->assertOk();

        $cmsData = $response->viewData('cmsData');
        $this->assertSame([], $cmsData['schedules']->all());
        $this->assertSame(1, Schedule::count());
    }

    public function test_halaman_ketersediaan_tetap_berfungsi_ketika_kolom_deleted_at_dan_is_active_belum_dimigrasi(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 15:30:00', 'Asia/Jakarta'));

        $migration = require database_path('migrations/2026_12_08_100100_add_invoice_and_service_fields_to_schedules_table.php');
        $migration->down();

        $this->assertFalse(Schema::hasColumn('schedules', 'deleted_at'));
        $this->assertFalse(Schema::hasColumn('schedules', 'is_active'));

        DB::table('schedules')->insert([
            [
                'title' => 'Event Lampau Sebelum Migrasi',
                'start_date' => '2026-12-10',
                'end_date' => '2026-12-11',
                'used' => 1,
                'capacity' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'title' => 'Event Aktif Sebelum Migrasi',
                'start_date' => '2026-12-15',
                'end_date' => '2026-12-16',
                'used' => 1,
                'capacity' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $response = $this->get('/availability');
        $response->assertOk();

        $cmsData = $response->viewData('cmsData');
        $returnedTitles = collect($cmsData['schedules'])->pluck('title')->all();

        $this->assertSame(['Event Aktif Sebelum Migrasi'], $returnedTitles);
    }
}
