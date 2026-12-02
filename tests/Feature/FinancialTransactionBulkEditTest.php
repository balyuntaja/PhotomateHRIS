<?php

namespace Tests\Feature;

use App\Exceptions\BulkEditValidationException;
use App\Filament\Pages\KeuanganReport;
use App\Filament\Resources\FinancialTransactionResource;
use App\Filament\Resources\FinancialTransactionResource\Pages\ListFinancialTransactions;
use App\Models\Cabang;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\FinancialBulkEditLog;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialParty;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Services\BoothHppAccountingService;
use App\Services\ExpressEventAccountingService;
use App\Services\FinancialTransactionBulkEditService;
use App\Services\InvoiceFinancialService;
use App\Services\KeuanganService;
use App\Services\LuminashImportService;
use App\Services\RekapPerbulanService;
use App\Services\SessionCompensationFinancialService;
use App\Services\SessionReportFinancialService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FinancialTransactionBulkEditTest extends TestCase
{
    use RefreshDatabase;

    protected Karyawan $admin;

    protected Karyawan $superAdmin;

    protected Karyawan $managerFinance;

    protected Karyawan $accountPayment;

    protected Karyawan $staffHrd;

    protected FinancialAccount $expressAccount;

    protected FinancialAccount $janusAccount;

    protected FinancialAccount $golioAccount;

    protected FinancialParentCategory $gajiParent;

    protected FinancialParentCategory $persediaanParent;

    protected FinancialParentCategory $boxParent;

    protected FinancialParentCategory $pendapatanParent;

    protected FinancialCategory $gajiSub;

    protected FinancialCategory $feeCrewSub;

    protected FinancialCategory $tintaSub;

    protected FinancialCategory $pelunasanSub;

    protected FinancialCategory $pendapatanBoothSub;

    protected FinancialParty $party;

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

        Cabang::create([
            'cabang_id' => 'C0004',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Newspaper Janus',
        ]);

        Cabang::create([
            'cabang_id' => 'C0005',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Photomate Express',
        ]);

        $this->expressAccount = FinancialAccount::where('name', 'Photomate Express')->firstOrFail();
        $this->janusAccount = FinancialAccount::where('name', 'Janus')->firstOrFail();
        $this->golioAccount = FinancialAccount::where('name', 'Golio')->firstOrFail();

        $this->gajiParent = FinancialParentCategory::where('name', 'Gaji')->firstOrFail();
        $this->persediaanParent = FinancialParentCategory::where('name', 'Persediaan')->firstOrFail();
        $this->boxParent = FinancialParentCategory::where('name', 'Box')->firstOrFail();
        $this->pendapatanParent = FinancialParentCategory::where('name', FinancialParentCategory::NAME_INCOME)->firstOrFail();

        $this->gajiSub = FinancialCategory::where('name', 'Gaji')->where('transaction_type', FinancialCategory::TYPE_EXPENSE)->firstOrFail();
        $this->feeCrewSub = FinancialCategory::where('name', 'Fee Crew')->where('transaction_type', FinancialCategory::TYPE_EXPENSE)->firstOrFail();
        $this->tintaSub = FinancialCategory::where('name', 'Tinta')->where('transaction_type', FinancialCategory::TYPE_EXPENSE)->firstOrFail();
        $this->pelunasanSub = FinancialCategory::where('name', 'Pelunasan')->where('transaction_type', FinancialCategory::TYPE_INCOME)->firstOrFail();
        $this->pendapatanBoothSub = FinancialCategory::where('name', SessionReportFinancialService::CATEGORY_NAME)
            ->where('transaction_type', FinancialCategory::TYPE_INCOME)
            ->firstOrFail();

        $this->party = FinancialParty::where('name', 'Balyun')->firstOrFail();

        $this->admin = $this->makeUser('K0001', 'Admin', 'R01', 'admin.bulk@photomate.id', []);
        $this->superAdmin = $this->makeUser('K0002', 'Super Admin', 'R09', 'superadmin.bulk@photomate.id', []);
        $this->managerFinance = $this->makeUser('K0003', 'Manager Finance', 'R04', 'finance.bulk@photomate.id', [
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
            'create_keuangan_transaction',
            'update_keuangan_transaction',
            'view_keuangan_report',
            'view_keuangan_dashboard',
        ]);
        $this->accountPayment = $this->makeUser('K0004', 'Account Payment', 'R05', 'ap.bulk@photomate.id', [
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
            'create_keuangan_transaction',
            'update_own_keuangan_transaction',
        ]);
        $this->staffHrd = $this->makeUser('K0005', 'Staff HRD', 'R02', 'hrd.bulk@photomate.id', [
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
        ]);
    }

    public function test_otorisasi_bulk_edit_hanya_diizinkan_untuk_admin_super_admin_dan_pemilik_izin(): void
    {
        $this->assertTrue(Gate::forUser($this->admin)->allows('bulkUpdate', FinancialTransaction::class));
        $this->assertTrue(Gate::forUser($this->superAdmin)->allows('bulkUpdate', FinancialTransaction::class));
        $this->assertTrue(Gate::forUser($this->managerFinance)->allows('bulkUpdate', FinancialTransaction::class));
        $this->assertFalse(Gate::forUser($this->accountPayment)->allows('bulkUpdate', FinancialTransaction::class));
        $this->assertFalse(Gate::forUser($this->staffHrd)->allows('bulkUpdate', FinancialTransaction::class));

        $tx = $this->makeManualTransaction(['created_by' => $this->accountPayment->karyawan_id]);

        $this->actingAs($this->admin);
        Livewire::test(ListFinancialTransactions::class)
            ->assertTableBulkActionExists('bulk_edit')
            ->assertTableBulkActionVisible('bulk_edit')
            ->assertTableBulkActionHasLabel('bulk_edit', 'Bulk Edit')
            ->assertSeeHtml('fi-ta-page-checkbox')
            ->assertSeeHtml('fi-ta-selection-indicator')
            ->assertSee('Batalkan Pilihan')
            ->assertSee('transaksi dipilih');

        $this->actingAs($this->accountPayment);
        Livewire::test(ListFinancialTransactions::class)
            ->assertTableBulkActionHidden('bulk_edit');

        $this->actingAs($this->staffHrd);
        Livewire::test(ListFinancialTransactions::class)
            ->assertTableBulkActionHidden('bulk_edit');

        // Keamanan level service langsung menolak user tidak berhak meskipun memiliki transaksi pribadi
        $this->expectException(AuthorizationException::class);
        app(FinancialTransactionBulkEditService::class)->apply(
            collect([$tx]),
            ['payment_status' => FinancialTransaction::PAYMENT_STATUS_UTANG],
            $this->accountPayment
        );
    }

    public function test_skenario_1_2_dan_6_7_9_10_bulk_edit_15_transaksi_hanya_ubah_kategori_utama_dan_pertahankan_field_lain(): void
    {
        $this->actingAs($this->admin);

        // Buat parent kategori baru "Fee Crew" untuk menguji skenario perpindahan Kategori Utama: Gaji -> Fee Crew
        $feeCrewParent = FinancialParentCategory::create([
            'name' => 'Fee Crew',
            'is_active' => true,
        ]);

        $selectedRecords = collect();
        $today = Carbon::today()->toDateString();

        for ($i = 1; $i <= 15; $i++) {
            $selectedRecords->push($this->makeManualTransaction([
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'amount' => 100000 * $i,
                'parent_category_id' => $this->gajiParent->id,
                'category_id' => null,
                'account_id' => $this->expressAccount->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                'transaction_date' => $today,
                'description' => "Honor crew sesi #{$i}",
                'evidence_path' => "keuangan/evidence/bukti-{$i}.png",
                'party_id' => $this->party->id,
                'submitted_by' => $this->admin->karyawan_id,
                'submitted_by_name' => 'Admin Bulk Uji',
            ]));
        }

        // 3 transaksi tidak dipilih harus tetap utuh
        $unselected = collect();
        for ($i = 1; $i <= 3; $i++) {
            $unselected->push($this->makeManualTransaction([
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'amount' => 50000 * $i,
                'parent_category_id' => $this->gajiParent->id,
                'category_id' => null,
                'account_id' => $this->expressAccount->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                'transaction_date' => $today,
                'description' => "Tidak dipilih #{$i}",
            ]));
        }

        // Verifikasi preview/konfirmasi perubahan sebelum disimpan + langkah Wizard
        $mount = Livewire::test(ListFinancialTransactions::class)
            ->mountTableBulkAction('bulk_edit', $selectedRecords)
            ->assertTableBulkActionMounted('bulk_edit')
            ->assertSee('15 transaksi dipilih')
            ->assertSee('Tinjau Perubahan')
            ->setTableBulkActionData([
                'parent_category_id' => $feeCrewParent->id,
            ])
            ->call('dispatchFormEvent', 'wizard::nextStep', 'mountedTableBulkActionData', 0)
            ->assertDispatched('next-wizard-step')
            ->assertSee('15 transaksi akan diperbarui.')
            ->assertSee('Gaji')
            ->assertSee('Fee Crew')
            ->assertSee('Tidak berubah');

        // Eksekusi simpan perubahan
        $mount->callMountedTableBulkAction()
            ->assertHasNoTableBulkActionErrors()
            ->assertNotified('Bulk Edit Berhasil');

        foreach ($selectedRecords as $index => $original) {
            $fresh = $original->fresh();
            $expectedAmount = 100000 * ($index + 1);

            // Hanya Kategori Utama yang berubah
            $this->assertSame($feeCrewParent->id, $fresh->parent_category_id);

            // Field lain dipertahankan 100%
            $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $fresh->transaction_type);
            $this->assertNull($fresh->category_id);
            $this->assertSame($this->expressAccount->id, $fresh->account_id);
            $this->assertSame(FinancialTransaction::PAYMENT_STATUS_LUNAS, $fresh->payment_status);
            $this->assertSame($expectedAmount, $fresh->amount);
            $this->assertSame($today, $fresh->transaction_date->toDateString());
            $this->assertSame("Honor crew sesi #" . ($index + 1), $fresh->description);
            $this->assertSame("keuangan/evidence/bukti-" . ($index + 1) . '.png', $fresh->evidence_path);
            $this->assertSame($this->party->id, $fresh->party_id);
            $this->assertSame('Admin Bulk Uji', $fresh->submitted_by_name);

            // Audit log per transaksi tercatat dengan BULK_UPDATED
            $audit = FinancialAuditLog::query()
                ->where('financial_transaction_id', $fresh->id)
                ->where('action', FinancialTransaction::ACTION_BULK_UPDATED)
                ->first();

            $this->assertNotNull($audit);
            $this->assertSame($this->admin->karyawan_id, $audit->user_id);
            $this->assertSame(['parent_category_id' => $this->gajiParent->id], $audit->old_data);
            $this->assertSame(['parent_category_id' => $feeCrewParent->id], $audit->new_data);
        }

        // Transaksi tidak dipilih tetap tidak berubah dan tidak mendapat audit log bulk edit
        foreach ($unselected as $other) {
            $this->assertSame($this->gajiParent->id, $other->fresh()->parent_category_id);
            $this->assertSame(
                0,
                FinancialAuditLog::where('financial_transaction_id', $other->id)
                    ->where('action', FinancialTransaction::ACTION_BULK_UPDATED)
                    ->count()
            );
        }

        // Audit log batch menyimpan daftar transaksi, field diubah, user, waktu, nilai sebelum & sesudah
        $batchLog = FinancialBulkEditLog::query()->firstOrFail();
        $this->assertSame($this->admin->karyawan_id, $batchLog->user_id);
        $this->assertSame($this->admin->nama_lengkap, $batchLog->user_name);
        $this->assertSame(15, $batchLog->transaction_count);
        $this->assertEqualsCanonicalizing($selectedRecords->pluck('id')->all(), $batchLog->transaction_ids);
        $this->assertSame(['parent_category_id'], $batchLog->changed_fields);
        $this->assertCount(15, $batchLog->before_data);
        $this->assertSame($this->gajiParent->id, $batchLog->before_data[(string) $selectedRecords->first()->id]['parent_category_id']);
        $this->assertSame($feeCrewParent->id, $batchLog->after_data['requested']['parent_category_id']);
        $this->assertNotNull($batchLog->created_at);

        // Modal Riwayat menampilkan label Bulk Edit
        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('riwayat', $selectedRecords->first()->fresh())
            ->assertSee('Transaksi diubah (Bulk Edit)')
            ->assertSee('Kategori Utama');
    }

    public function test_skenario_3_dan_8_ubah_akun_express_ke_janus_tersinkron_ke_jurnal_laba_rugi_dan_dashboard(): void
    {
        $this->actingAs($this->superAdmin);

        $today = Carbon::today();
        $tx1 = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 400000,
            'parent_category_id' => $this->boxParent->id,
            'category_id' => null,
            'account_id' => $this->expressAccount->id,
            'cabang_id' => 'C0005', // Simulasikan transaksi historis yang masih membawa cabang_id Express
            'transaction_date' => $today->toDateString(),
            'description' => 'Pembelian box #1',
        ]);

        $tx2 = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 600000,
            'parent_category_id' => $this->boxParent->id,
            'category_id' => null,
            'account_id' => $this->expressAccount->id,
            'cabang_id' => null, // Transaksi V2 tanpa cabang_id
            'transaction_date' => $today->toDateString(),
            'description' => 'Pembelian box #2',
        ]);

        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx1, $tx2], [
                'account_id' => $this->janusAccount->id,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame($this->janusAccount->id, $tx1->fresh()->account_id);
        $this->assertSame('C0004', $tx1->fresh()->cabang_id);
        $this->assertSame($this->janusAccount->id, $tx2->fresh()->account_id);
        $this->assertNull($tx2->fresh()->cabang_id);

        // Konsistensi Jurnal Umum (filter Akun Janus vs Express)
        Livewire::test(KeuanganReport::class)
            ->set('data.account_id', $this->janusAccount->id)
            ->assertCanSeeTableRecords([$tx1->fresh(), $tx2->fresh()])
            ->set('data.account_id', $this->expressAccount->id)
            ->assertCanNotSeeTableRecords([$tx1->fresh(), $tx2->fresh()]);

        // Konsistensi agregasi Laba Rugi & Dashboard Keuangan (Rekap Perbulan)
        $start = $today->copy()->startOfMonth();
        $end = $today->copy()->endOfMonth();
        $keuanganService = app(KeuanganService::class);

        $expressSummary = $keuanganService->summary($start, $end, null, $this->expressAccount->id);
        $janusSummary = $keuanganService->summary($start, $end, null, $this->janusAccount->id);
        $this->assertSame(0, $expressSummary['expense']);
        $this->assertSame(1000000, $janusSummary['expense']);

        $rekap = app(RekapPerbulanService::class)->getReportData((int) $today->year, (int) $today->month);
        $this->assertSame(1000000, $rekap['expense_matrix']['matrix']['Box']['Janus']);
        $this->assertSame(0, $rekap['expense_matrix']['matrix']['Box']['Express']);
        $this->assertSame(2, FinancialTransaction::count()); // Tidak ada transaksi duplikat
    }

    public function test_skenario_4_validasi_kompatibilitas_subkategori_ketika_kategori_utama_berubah(): void
    {
        $this->actingAs($this->managerFinance);

        $tx1 = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 300000,
            'parent_category_id' => $this->gajiParent->id,
            'category_id' => $this->gajiSub->id,
            'account_id' => $this->expressAccount->id,
        ]);

        $tx2 = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 200000,
            'parent_category_id' => $this->gajiParent->id,
            'category_id' => $this->feeCrewSub->id,
            'account_id' => $this->expressAccount->id,
        ]);

        // 1. Mengubah Kategori Utama ke Persediaan TANPA mengubah Subkategori yang masih milik Gaji harus ditolak di Wizard Step 1 & saat submit
        Livewire::test(ListFinancialTransactions::class)
            ->mountTableBulkAction('bulk_edit', [$tx1, $tx2])
            ->setTableBulkActionData([
                'parent_category_id' => $this->persediaanParent->id,
                'category_id' => null,
            ])
            ->call('dispatchFormEvent', 'wizard::nextStep', 'mountedTableBulkActionData', 0)
            ->assertNotDispatched('next-wizard-step')
            ->assertHasTableBulkActionErrors(['category_id']);

        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx1, $tx2], [
                'parent_category_id' => $this->persediaanParent->id,
                'category_id' => null,
            ])
            ->assertTableBulkActionMounted('bulk_edit')
            ->assertHasTableBulkActionErrors(['category_id'])
            ->assertNotified('Bulk Edit Dibatalkan');

        // Data tidak berubah secara parsial
        $this->assertSame($this->gajiParent->id, $tx1->fresh()->parent_category_id);
        $this->assertSame($this->gajiSub->id, $tx1->fresh()->category_id);
        $this->assertSame($this->gajiParent->id, $tx2->fresh()->parent_category_id);
        $this->assertSame($this->feeCrewSub->id, $tx2->fresh()->category_id);
        $this->assertSame(0, FinancialBulkEditLog::count());

        // 2. Mengubah Kategori Utama ke Persediaan DENGAN Subkategori valid (Tinta) berhasil
        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx1, $tx2], [
                'parent_category_id' => $this->persediaanParent->id,
                'category_id' => $this->tintaSub->id,
            ])
            ->assertHasNoTableBulkActionErrors()
            ->assertNotified('Bulk Edit Berhasil');

        $this->assertSame($this->persediaanParent->id, $tx1->fresh()->parent_category_id);
        $this->assertSame($this->tintaSub->id, $tx1->fresh()->category_id);
        $this->assertSame($this->persediaanParent->id, $tx2->fresh()->parent_category_id);
        $this->assertSame($this->tintaSub->id, $tx2->fresh()->category_id);

        // 3. Mengubah ke Kategori Utama Box sambil mengosongkan Subkategori ("Tanpa Subkategori") berhasil
        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx1, $tx2], [
                'parent_category_id' => $this->boxParent->id,
                'category_id' => FinancialTransactionBulkEditService::CLEAR_CATEGORY,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame($this->boxParent->id, $tx1->fresh()->parent_category_id);
        $this->assertNull($tx1->fresh()->category_id);
        $this->assertSame($this->boxParent->id, $tx2->fresh()->parent_category_id);
        $this->assertNull($tx2->fresh()->category_id);
    }

    public function test_hanya_ubah_subkategori_pada_transaksi_sejenis_dan_validasi_minimal_satu_field(): void
    {
        $this->actingAs($this->admin);

        $tx1 = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 500000,
            'parent_category_id' => $this->gajiParent->id,
            'category_id' => $this->gajiSub->id,
        ]);

        $tx2 = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 750000,
            'parent_category_id' => $this->gajiParent->id,
            'category_id' => $this->gajiSub->id,
        ]);

        // Submit tanpa memilih satu pun field harus gagal
        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx1, $tx2], [])
            ->assertTableBulkActionMounted('bulk_edit')
            ->assertNotified('Bulk Edit Dibatalkan');

        // Ubah Subkategori saja ke Fee Crew pada transaksi yang sama-sama berada di Kategori Utama Gaji
        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx1, $tx2], [
                'category_id' => $this->feeCrewSub->id,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame($this->feeCrewSub->id, $tx1->fresh()->category_id);
        $this->assertSame($this->gajiParent->id, $tx1->fresh()->parent_category_id);
        $this->assertSame($this->feeCrewSub->id, $tx2->fresh()->category_id);
        $this->assertSame($this->gajiParent->id, $tx2->fresh()->parent_category_id);
    }

    public function test_skenario_5_dan_8_ubah_status_pembayaran_secara_massal_dan_sinkron_ke_rekap_utang(): void
    {
        $this->actingAs($this->admin);

        $today = Carbon::today();

        $tx1 = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 450000,
            'parent_category_id' => $this->boxParent->id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => $today->toDateString(),
            'description' => 'Pembelian box tempo A',
        ]);

        $tx2 = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 550000,
            'parent_category_id' => $this->boxParent->id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => $today->toDateString(),
            'description' => 'Pembelian box tempo B',
        ]);

        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx1, $tx2], [
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_UTANG,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame(FinancialTransaction::PAYMENT_STATUS_UTANG, $tx1->fresh()->payment_status);
        $this->assertSame(FinancialTransaction::PAYMENT_STATUS_UTANG, $tx2->fresh()->payment_status);
        $this->assertSame($this->boxParent->id, $tx1->fresh()->parent_category_id);

        $rekapService = app(RekapPerbulanService::class);
        $reportUtang = $rekapService->getReportData((int) $today->year, (int) $today->month);
        $this->assertSame(1000000, $reportUtang['utang_table']['total_utang']);

        // Ubah kembali ke Lunas secara massal
        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx1, $tx2], [
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            ])
            ->assertHasNoTableBulkActionErrors();

        $reportLunas = $rekapService->getReportData((int) $today->year, (int) $today->month);
        $this->assertSame(0, $reportLunas['utang_table']['total_utang']);
    }

    public function test_ubah_jenis_transaksi_memvalidasi_dan_memperbarui_laporan_laba_rugi_konsisten(): void
    {
        $this->actingAs($this->admin);

        $today = Carbon::today();
        $tx = $this->makeManualTransaction([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 1200000,
            'parent_category_id' => $this->gajiParent->id,
            'category_id' => $this->gajiSub->id,
            'account_id' => $this->expressAccount->id,
            'transaction_date' => $today->toDateString(),
        ]);

        // Mengubah Jenis Transaksi ke Pemasukan tanpa menyesuaikan kategori harus ditolak
        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx], [
                'transaction_type' => FinancialTransaction::TYPE_INCOME,
            ])
            ->assertTableBulkActionMounted('bulk_edit')
            ->assertNotified('Bulk Edit Dibatalkan');

        $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $tx->fresh()->transaction_type);

        // Mengubah ke Pemasukan disertai Kategori Utama & Subkategori Pemasukan yang valid berhasil
        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$tx], [
                'transaction_type' => FinancialTransaction::TYPE_INCOME,
                'parent_category_id' => $this->pendapatanParent->id,
                'category_id' => $this->pelunasanSub->id,
            ])
            ->assertHasNoTableBulkActionErrors();

        $fresh = $tx->fresh();
        $this->assertSame(FinancialTransaction::TYPE_INCOME, $fresh->transaction_type);
        $this->assertSame($this->pendapatanParent->id, $fresh->parent_category_id);
        $this->assertSame($this->pelunasanSub->id, $fresh->category_id);

        $labaRugi = app(KeuanganService::class)->labaRugiReport(
            $today->copy()->startOfMonth(),
            $today->copy()->endOfMonth()
        );
        $this->assertSame(1200000, $labaRugi['pendapatan']['rows']['Express']);
        $this->assertSame(0, $labaRugi['beban']['total']);
    }

    public function test_transaksi_integrasi_otomatis_dan_posting_jurnal_dilindungi_serta_rollback_atomik(): void
    {
        $this->actingAs($this->admin);

        $manual1 = $this->makeManualTransaction([
            'parent_category_id' => $this->gajiParent->id,
            'account_id' => $this->expressAccount->id,
            'description' => 'Manual Aman #1',
        ]);
        $manual2 = $this->makeManualTransaction([
            'parent_category_id' => $this->gajiParent->id,
            'account_id' => $this->expressAccount->id,
            'description' => 'Manual Aman #2',
        ]);

        $protectedSources = [
            [
                'source_type' => BoothHppAccountingService::SOURCE_TYPE,
                'source_id' => '901',
                'type' => FinancialTransaction::TYPE_EXPENSE,
                'cat' => $this->tintaSub->id,
                'parent' => $this->persediaanParent->id,
            ],
            [
                'source_type' => ExpressEventAccountingService::SOURCE_TYPE,
                'source_id' => '12-2026-12',
                'type' => FinancialTransaction::TYPE_EXPENSE,
                'cat' => $this->tintaSub->id,
                'parent' => $this->persediaanParent->id,
            ],
            [
                'source_type' => SessionReportFinancialService::SOURCE,
                'source_id' => '77',
                'type' => FinancialTransaction::TYPE_INCOME,
                'cat' => $this->pendapatanBoothSub->id,
                'parent' => $this->pendapatanParent->id,
            ],
            [
                'source_type' => InvoiceFinancialService::SOURCE,
                'source_id' => '88',
                'type' => FinancialTransaction::TYPE_INCOME,
                'cat' => $this->pelunasanSub->id,
                'parent' => $this->pendapatanParent->id,
            ],
            [
                'source_type' => LuminashImportService::SOURCE,
                'source_id' => 'REKAP-2026-12-01',
                'type' => FinancialTransaction::TYPE_INCOME,
                'cat' => $this->pendapatanBoothSub->id,
                'parent' => $this->pendapatanParent->id,
            ],
            [
                'source_type' => SessionCompensationFinancialService::SOURCE,
                'source_id' => '66',
                'type' => FinancialTransaction::TYPE_INCOME,
                'cat' => $this->pendapatanBoothSub->id,
                'parent' => $this->pendapatanParent->id,
            ],
        ];

        $service = app(FinancialTransactionBulkEditService::class);

        foreach ($protectedSources as $idx => $spec) {
            $autoTx = FinancialTransaction::create([
                'transaction_type' => $spec['type'],
                'amount' => 500000,
                'category_id' => $spec['cat'],
                'parent_category_id' => $spec['parent'],
                'account_id' => $this->expressAccount->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                'transaction_date' => Carbon::today()->toDateString(),
                'description' => "Otomatis #{$idx}",
                'source_type' => $spec['source_type'],
                'source_id' => $spec['source_id'],
            ]);

            try {
                $service->apply(
                    collect([$manual1, $autoTx, $manual2]),
                    ['account_id' => $this->janusAccount->id],
                    $this->admin
                );

                $this->fail("Seharusnya sumber {$spec['source_type']} ditolak oleh Bulk Edit.");
            } catch (BulkEditValidationException $e) {
                $this->assertNotEmpty($e->failures());
                $this->assertSame((int) $autoTx->id, $e->failures()[0]['id']);
            }

            // Pastikan seluruh transaksi manual tidak ikut berubah secara parsial (atomik rollback)
            $this->assertSame($this->expressAccount->id, $manual1->fresh()->account_id);
            $this->assertSame($this->expressAccount->id, $manual2->fresh()->account_id);
            $this->assertSame($this->expressAccount->id, $autoTx->fresh()->account_id);
            $this->assertSame(0, FinancialBulkEditLog::count());
        }

        // Uji juga via Livewire modal UI bahwa kegagalan menghentikan proses & menampilkan alasan transaksi gagal
        $hppPosted = FinancialTransaction::where('source_type', BoothHppAccountingService::SOURCE_TYPE)->firstOrFail();

        Livewire::test(ListFinancialTransactions::class)
            ->callTableBulkAction('bulk_edit', [$manual1, $hppPosted], [
                'account_id' => $this->golioAccount->id,
            ])
            ->assertTableBulkActionMounted('bulk_edit')
            ->assertNotified('Bulk Edit Dibatalkan');

        $this->assertSame($this->expressAccount->id, $manual1->fresh()->account_id);
        $this->assertSame($this->expressAccount->id, $hppPosted->fresh()->account_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeManualTransaction(array $overrides = []): FinancialTransaction
    {
        return FinancialTransaction::create(array_merge([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 250000,
            'parent_category_id' => $this->gajiParent->id,
            'category_id' => null,
            'account_id' => $this->expressAccount->id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Transaksi manual uji bulk edit',
            'party_id' => $this->party->id,
        ], $overrides));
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
            'perusahaan_id' => 'P0001',
            'nik' => str_pad((string) crc32($karyawanId), 12, '0', STR_PAD_LEFT),
            'nama_lengkap' => $roleName.' Uji',
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Jakarta',
        ]);

        $user->assignRole($role);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }
}
