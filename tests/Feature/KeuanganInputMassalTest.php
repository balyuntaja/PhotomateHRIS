<?php

namespace Tests\Feature;

use App\Filament\Pages\KeuanganInputTransaksi;
use App\Filament\Pages\KeuanganReport;
use App\Filament\Resources\FinancialTransactionResource\Pages\ListFinancialTransactions;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialParty;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Services\KeuanganService;
use App\Services\RekapPerbulanService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class KeuanganInputMassalTest extends TestCase
{
    use RefreshDatabase;

    protected Karyawan $managerFinance;

    protected FinancialCategory $incomeCategory;

    protected FinancialCategory $expenseCategory;

    protected FinancialParentCategory $incomeParentCategory;

    protected FinancialParentCategory $expenseParentCategory;

    protected FinancialParentCategory $boxParentCategory;

    protected FinancialAccount $express;

    protected FinancialAccount $golio;

    protected FinancialAccount $janus;

    protected FinancialParty $pihakUtama;

    protected FinancialParty $pihakKedua;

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

        $this->incomeCategory = FinancialCategory::where('name', 'Pelunasan')
            ->where('transaction_type', FinancialCategory::TYPE_INCOME)
            ->firstOrFail();

        $this->expenseCategory = FinancialCategory::where('name', 'Tinta')
            ->where('transaction_type', FinancialCategory::TYPE_EXPENSE)
            ->firstOrFail();

        $this->incomeParentCategory = $this->incomeCategory->parentCategory;
        $this->expenseParentCategory = $this->expenseCategory->parentCategory;
        $this->boxParentCategory = FinancialParentCategory::where('name', 'Box')->firstOrFail();

        $this->express = FinancialAccount::where('name', 'Photomate Express')->firstOrFail();
        $this->golio = FinancialAccount::where('name', 'Golio')->firstOrFail();
        $this->janus = FinancialAccount::where('name', 'Janus')->firstOrFail();

        $this->pihakUtama = FinancialParty::where('name', 'Balyun')->firstOrFail();
        $this->pihakKedua = FinancialParty::where('name', '!=', 'Balyun')->first()
            ?? FinancialParty::create(['name' => 'Operasional Booth', 'type' => FinancialParty::TYPE_OTHER]);

        $this->managerFinance = $this->makeUser('K0001', 'Manager Finance', 'R04', 'manager.finance@photomate.id', [
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
            'create_keuangan_transaction',
            'update_keuangan_transaction',
            'delete_keuangan_transaction',
            'view_keuangan_report',
            'view_keuangan_dashboard',
        ]);
    }

    public function test_dapat_berpindah_ke_mode_input_massal_dan_mewarisi_akun_tanggal_satuan(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->assertSet('mode', KeuanganInputTransaksi::MODE_SINGLE)
            ->assertFormFieldDoesNotExist('period')
            ->fillForm([
                'account_id' => $this->janus->id,
                'transaction_date' => '2026-11-15',
            ])
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->assertSet('mode', KeuanganInputTransaksi::MODE_BULK)
            ->assertSet('bulkAccountId', $this->janus->id)
            ->assertSet('bulkRows.0.transaction_date', '2026-11-15')
            ->assertSee('1. Pengaturan Batch (Default Akun)')
            ->assertDontSee('Default Akun & Tanggal')
            ->assertDontSeeHtml('id="bulk-transaction-date"')
            ->assertSeeHtml('wire:model.live="bulkRows.0.transaction_date"')
            ->assertSee('Periode Otomatis: November 2026')
            ->assertSee('Simpan Semua Transaksi');
    }

    public function test_input_massal_mendukung_tambah_duplikat_dan_hapus_baris_dengan_default_terjaga(): void
    {
        Storage::fake('public');
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->express->id)
            ->set('bulkRows.0.transaction_date', '2026-10-08')
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.0.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.0.category_id', $this->expenseCategory->id)
            ->set('bulkRows.0.amount', '150.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id)
            ->set('bulkRows.0.description', 'Isi ulang tinta');

        $firstRowKey = $component->get('bulkRows.0.key');
        $component->set("bulkUploads.{$firstRowKey}", UploadedFile::fake()->image('nota-1.png'));

        // Duplikat baris 0 -> menyalin data termasuk tanggal transaksi, membuat key baru & tidak menyalin lampiran
        $component->call('duplicateBulkRow', 0);

        $rowsAfterDup = $component->get('bulkRows');
        $this->assertCount(2, $rowsAfterDup);
        $this->assertNotSame($firstRowKey, $rowsAfterDup[1]['key']);
        $this->assertSame('2026-10-08', $rowsAfterDup[1]['transaction_date']);
        $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $rowsAfterDup[1]['transaction_type']);
        $this->assertSame($this->expenseParentCategory->id, $rowsAfterDup[1]['parent_category_id']);
        $this->assertSame($this->expenseCategory->id, $rowsAfterDup[1]['category_id']);
        $this->assertSame('150.000', $rowsAfterDup[1]['amount']);
        $this->assertSame('Isi ulang tinta', $rowsAfterDup[1]['description']);
        $this->assertArrayNotHasKey($rowsAfterDup[1]['key'], $component->get('bulkUploads'));

        // Ubah tanggal baris 1 agar berbeda dari baris 0, lalu tambah 2 baris setelah baris 1
        // -> mewarisi tanggal & jenis transaksi baris 1 tanpa mengubah baris 0
        $component->set('bulkRows.1.transaction_date', '2026-10-11');
        $component->call('addBulkRow', 2, 1);
        $rowsAfterAdd = $component->get('bulkRows');
        $this->assertCount(4, $rowsAfterAdd);
        $this->assertSame('2026-10-08', $rowsAfterAdd[0]['transaction_date']);
        $this->assertSame('2026-10-11', $rowsAfterAdd[1]['transaction_date']);
        $this->assertSame('2026-10-11', $rowsAfterAdd[2]['transaction_date']);
        $this->assertSame('2026-10-11', $rowsAfterAdd[3]['transaction_date']);
        $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $rowsAfterAdd[2]['transaction_type']);
        $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $rowsAfterAdd[3]['transaction_type']);

        // Hapus semua baris satu per satu -> tetap menyisakan 1 baris kosong agar UI selalu siap
        $component->call('removeBulkRow', 3)
            ->call('removeBulkRow', 2)
            ->call('removeBulkRow', 1)
            ->call('removeBulkRow', 0);

        $this->assertCount(1, $component->get('bulkRows'));
        $this->assertSame(now()->toDateString(), $component->get('bulkRows.0.transaction_date'));
        $this->assertSame([], $component->get('bulkUploads'));
    }

    public function test_input_massal_mewarisi_tanggal_baris_sebelumnya_saat_tambah_baris_dan_5_baris_serta_duplikat(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK);

        // Baris awal terisi tanggal hari ini
        $this->assertSame(now()->toDateString(), $component->get('bulkRows.0.transaction_date'));

        // Ubah tanggal baris 0, lalu klik Tambah Baris (1) -> baris 1 mengikuti tanggal baris 0
        $component
            ->set('bulkRows.0.transaction_date', '2026-09-12')
            ->call('addBulkRow', 1)
            ->assertSet('bulkRows.1.transaction_date', '2026-09-12');

        // Ubah tanggal baris 1, lalu klik +5 Baris -> seluruh 5 baris baru mengikuti baris 1
        $component
            ->set('bulkRows.1.transaction_date', '2026-09-25')
            ->call('addBulkRow', 5);

        $rowsAfterFive = $component->get('bulkRows');
        $this->assertCount(7, $rowsAfterFive);
        $this->assertSame('2026-09-12', $rowsAfterFive[0]['transaction_date']);
        for ($i = 1; $i <= 6; $i++) {
            $this->assertSame('2026-09-25', $rowsAfterFive[$i]['transaction_date']);
        }

        // Ubah tanggal baris 3, lalu duplikat baris 3 (Alt+D) -> salinan menyalin tanggal baris 3
        $component
            ->set('bulkRows.3.transaction_date', '2026-10-02')
            ->call('duplicateBulkRow', 3);

        $rowsAfterDup = $component->get('bulkRows');
        $this->assertCount(8, $rowsAfterDup);
        $this->assertSame('2026-10-02', $rowsAfterDup[3]['transaction_date']);
        $this->assertSame('2026-10-02', $rowsAfterDup[4]['transaction_date']);
        $this->assertSame('2026-09-25', $rowsAfterDup[5]['transaction_date']);
    }

    public function test_input_massal_mereset_subkategori_dan_detail_utang_serta_statistik_realtime(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->golio->id)
            ->set('bulkRows.0.transaction_date', '2026-10-12')
            // Baris 0: Income lengkap
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->set('bulkRows.0.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.0.category_id', $this->incomeCategory->id)
            ->set('bulkRows.0.amount', '450.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id)
            ->call('addBulkRow', 1);

        // Baris 1: Utang lengkap, lalu ubah ke Lunas -> due_date & counterparty harus terhapus
        $component
            ->set('bulkRows.1.transaction_date', '2026-10-13')
            ->set('bulkRows.1.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.1.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.1.category_id', $this->expenseCategory->id)
            ->set('bulkRows.1.amount', '150.000')
            ->set('bulkRows.1.party_id', $this->pihakKedua->id)
            ->set('bulkRows.1.payment_status', FinancialTransaction::PAYMENT_STATUS_UTANG)
            ->set('bulkRows.1.due_date', '2026-10-30')
            ->set('bulkRows.1.counterparty', 'Vendor Kertas');

        $statsBefore = $component->instance()->bulkStats;
        $this->assertSame(2, $statsBefore['total_rows']);
        $this->assertSame(2, $statsBefore['ready_count']);
        $this->assertSame(0, $statsBefore['incomplete_count']);
        $this->assertSame(450000, $statsBefore['income_total']);
        $this->assertSame(150000, $statsBefore['expense_total']);
        $this->assertSame(300000, $statsBefore['net_total']);
        $this->assertSame(1, $statsBefore['utang_count']);

        // Kosongkan tanggal baris 0 -> status baris 0 menjadi incomplete dengan missing Tanggal Transaksi
        $component->set('bulkRows.0.transaction_date', '');
        $statsMissingDate = $component->instance()->bulkStats;
        $this->assertSame(1, $statsMissingDate['ready_count']);
        $this->assertSame(1, $statsMissingDate['incomplete_count']);
        $this->assertContains('Tanggal Transaksi', $statsMissingDate['row_missing_fields'][0]);
        $component->set('bulkRows.0.transaction_date', '2026-10-12');

        // Ubah status pembayaran Utang -> Lunas
        $component->set('bulkRows.1.payment_status', FinancialTransaction::PAYMENT_STATUS_LUNAS)
            ->assertSet('bulkRows.1.due_date', null)
            ->assertSet('bulkRows.1.counterparty', null);

        // Ubah parent category -> sub kategori reset menjadi null
        $component->set('bulkRows.0.parent_category_id', $this->boxParentCategory->id)
            ->assertSet('bulkRows.0.category_id', null);

        // Tambah baris baru belum lengkap -> indikator incomplete meningkat
        $component->call('addBulkRow', 1);
        $statsIncomplete = $component->instance()->bulkStats;
        $this->assertSame(3, $statsIncomplete['total_rows']);
        $this->assertSame(2, $statsIncomplete['ready_count']);
        $this->assertSame(1, $statsIncomplete['incomplete_count']);
        $this->assertSame('incomplete', $statsIncomplete['row_statuses'][2]);
    }

    public function test_input_massal_dapat_menambah_pihak_baru_langsung_dari_baris(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->mountAction('createBulkParty', ['rowIndex' => 0])
            ->setActionData([
                'name' => 'Vendor Massal Baru',
                'type' => FinancialParty::TYPE_OTHER,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $party = FinancialParty::where('name', 'Vendor Massal Baru')->firstOrFail();
        $this->assertSame($party->id, $component->get('bulkRows.0.party_id'));
    }

    public function test_input_massal_menolak_nominal_tidak_valid_utang_tanpa_detail_tanggal_kosong_dan_relasi_kategori_salah(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', null)
            // Baris 0: tanggal kosong, nominal 0, category_id salah tipe (incomeCategory dipakai di expense)
            ->set('bulkRows.0.transaction_date', '')
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.0.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.0.category_id', $this->incomeCategory->id)
            ->set('bulkRows.0.amount', '0')
            ->set('bulkRows.0.party_id', null)
            ->set('bulkRows.0.payment_status', FinancialTransaction::PAYMENT_STATUS_UTANG)
            ->set('bulkRows.0.due_date', null)
            ->set('bulkRows.0.counterparty', '')
            ->call('addBulkRow', 1)
            // Baris 1: tanggal kalender tidak valid & nominal negatif
            ->set('bulkRows.1.transaction_date', '2026-02-30')
            ->set('bulkRows.1.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.1.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.1.category_id', $this->expenseCategory->id)
            ->set('bulkRows.1.amount', '-25000')
            ->set('bulkRows.1.party_id', $this->pihakUtama->id)
            ->call('prepareBulkSave')
            ->assertSet('showBulkConfirmModal', false)
            ->assertNotified();

        $headerErrors = $component->get('bulkHeaderErrors');
        $rowErrors = $component->get('bulkRowErrors');

        $this->assertArrayHasKey('account_id', $headerErrors);
        $this->assertArrayNotHasKey('transaction_date', $headerErrors);
        $this->assertArrayHasKey('transaction_date', $rowErrors[0]);
        $this->assertArrayHasKey('category_id', $rowErrors[0]);
        $this->assertArrayHasKey('amount', $rowErrors[0]);
        $this->assertArrayHasKey('party_id', $rowErrors[0]);
        $this->assertArrayHasKey('due_date', $rowErrors[0]);
        $this->assertArrayHasKey('counterparty', $rowErrors[0]);
        $this->assertArrayHasKey('transaction_date', $rowErrors[1]);
        $this->assertArrayHasKey('amount', $rowErrors[1]);

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_input_massal_wajib_isi_tanggal_transaksi_sebelum_simpan(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->express->id)
            ->set('bulkRows.0.transaction_date', '2026-10-10')
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->set('bulkRows.0.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.0.category_id', $this->incomeCategory->id)
            ->set('bulkRows.0.amount', '100.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id)
            ->call('addBulkRow', 1)
            ->set('bulkRows.1.transaction_date', '')
            ->set('bulkRows.1.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.1.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.1.category_id', $this->expenseCategory->id)
            ->set('bulkRows.1.amount', '50.000')
            ->set('bulkRows.1.party_id', $this->pihakKedua->id)
            ->call('prepareBulkSave')
            ->assertSet('showBulkConfirmModal', false);

        $this->assertSame('Tanggal transaksi wajib diisi.', $component->get('bulkRowErrors.1.transaction_date'));
        $this->assertDatabaseCount('financial_transactions', 0);

        // Langsung memanggil simpanMassal() tanpa prepareBulkSave juga harus ditolak
        $component->call('simpanMassal')
            ->assertSet('showBulkConfirmModal', false)
            ->assertNotified();

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_input_massal_menyimpan_25_transaksi_sekaligus_serta_konsisten_jurnal_saldo_dan_laporan(): void
    {
        Storage::fake('public');
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->express->id)
            ->set('bulkRows.0.transaction_date', '2026-10-20')
            ->call('addBulkRow', 24); // Total 25 baris (indeks 0..24), seluruh baris mewarisi 2026-10-20

        $this->assertCount(25, $component->get('bulkRows'));

        $expectedIncomeTotal = 0;
        $expectedExpenseTotal = 0;

        for ($i = 0; $i < 25; $i++) {
            $isIncome = $i % 2 === 0;
            $isUtang = ! $isIncome && $i % 5 === 0; // baris 5, 15
            $amount = ($i + 1) * 10000;
            $formattedAmount = number_format($amount, 0, ',', '.');

            if ($isIncome) {
                $expectedIncomeTotal += $amount;
                $component
                    ->set("bulkRows.{$i}.transaction_type", FinancialTransaction::TYPE_INCOME)
                    ->set("bulkRows.{$i}.parent_category_id", $this->incomeParentCategory->id)
                    ->set("bulkRows.{$i}.category_id", $this->incomeCategory->id)
                    ->set("bulkRows.{$i}.party_id", $this->pihakUtama->id);
            } else {
                $expectedExpenseTotal += $amount;
                $useBoxWithoutSub = $i % 3 === 0;
                $component
                    ->set("bulkRows.{$i}.transaction_type", FinancialTransaction::TYPE_EXPENSE)
                    ->set(
                        "bulkRows.{$i}.parent_category_id",
                        $useBoxWithoutSub ? $this->boxParentCategory->id : $this->expenseParentCategory->id,
                    )
                    ->set("bulkRows.{$i}.category_id", $useBoxWithoutSub ? null : $this->expenseCategory->id)
                    ->set("bulkRows.{$i}.party_id", $this->pihakKedua->id);
            }

            $component
                ->set("bulkRows.{$i}.amount", $formattedAmount)
                ->set("bulkRows.{$i}.description", "Transaksi massal #{$i}");

            if ($isUtang) {
                $component
                    ->set("bulkRows.{$i}.payment_status", FinancialTransaction::PAYMENT_STATUS_UTANG)
                    ->set("bulkRows.{$i}.due_date", '2026-11-05')
                    ->set("bulkRows.{$i}.counterparty", "Supplier #{$i}");
            }
        }

        // Lampirkan bukti pada baris 0 dan baris 5
        $row0Key = $component->get('bulkRows.0.key');
        $row5Key = $component->get('bulkRows.5.key');
        $component
            ->set("bulkUploads.{$row0Key}", UploadedFile::fake()->image('bukti-0.jpg'))
            ->set("bulkUploads.{$row5Key}", UploadedFile::fake()->create('bukti-5.pdf', 120, 'application/pdf'));

        // Langkah 1: Tampilkan ringkasan pra-simpan terlebih dahulu
        $component->call('prepareBulkSave')
            ->assertSet('showBulkConfirmModal', true)
            ->assertSet('bulkPreviewSummary.total_rows', 25)
            ->assertSet('bulkPreviewSummary.income_total', $expectedIncomeTotal)
            ->assertSet('bulkPreviewSummary.expense_total', $expectedExpenseTotal)
            ->assertSet('bulkPreviewSummary.attachments_count', 2)
            ->assertSee('Ringkasan Sebelum Penyimpanan');

        // Langkah 2: Konfirmasi dan simpan seluruh batch
        $component->call('simpanMassal')
            ->assertSet('showBulkConfirmModal', false)
            ->assertSet('bulkAccountId', $this->express->id)
            ->assertSet('bulkRows.0.transaction_date', '2026-10-20')
            ->assertSet('bulkUploads', [])
            ->assertCount('bulkRows', 1)
            ->assertNotified('25 transaksi berhasil disimpan.');

        $this->assertDatabaseCount('financial_transactions', 25);
        $this->assertDatabaseCount('financial_audit_logs', 25);

        $transactions = FinancialTransaction::query()->orderBy('id')->get();
        $this->assertCount(25, $transactions);

        // Semua periode diturunkan otomatis dari 2026-10-20
        $this->assertTrue($transactions->every(fn (FinancialTransaction $tx): bool => $tx->period_year === 2026
            && $tx->period_month === 10
            && $tx->transaction_date->toDateString() === '2026-10-20'
            && $tx->account_id === $this->express->id
            && $tx->submitted_by === $this->managerFinance->karyawan_id));

        // Bukti baris 0 dan baris 5 tersimpan di disk
        $this->assertNotNull($transactions[0]->evidence_path);
        $this->assertNotNull($transactions[5]->evidence_path);
        Storage::disk('public')->assertExists($transactions[0]->evidence_path);
        Storage::disk('public')->assertExists($transactions[5]->evidence_path);
        $this->assertNull($transactions[1]->evidence_path);

        // Konsistensi Utang pada baris 5 dan 15
        $this->assertSame(FinancialTransaction::PAYMENT_STATUS_UTANG, $transactions[5]->payment_status);
        $this->assertSame('2026-11-05', $transactions[5]->due_date->toDateString());
        $this->assertSame('Supplier #5', $transactions[5]->counterparty);

        // Konsistensi Audit Log CREATE per transaksi
        $this->assertSame(
            25,
            FinancialAuditLog::query()->where('action', FinancialTransaction::ACTION_CREATED)->count(),
        );

        // Konsistensi dengan KeuanganService, Laba Rugi, Dashboard RekapPerbulan, dan Jurnal Umum
        $start = Carbon::create(2026, 10, 1)->startOfMonth();
        $end = Carbon::create(2026, 10, 1)->endOfMonth();

        $service = app(KeuanganService::class);
        $summary = $service->summary($start, $end);
        $this->assertSame($expectedIncomeTotal, (int) $summary['income']);
        $this->assertSame($expectedExpenseTotal, (int) $summary['expense']);
        $this->assertSame($expectedIncomeTotal - $expectedExpenseTotal, (int) $summary['balance']);

        $labaRugi = $service->labaRugiReport($start, $end);
        $this->assertSame($expectedIncomeTotal, (int) $labaRugi['ringkasan']['total_pendapatan']);
        $this->assertSame($expectedExpenseTotal, (int) $labaRugi['ringkasan']['total_beban']);

        $rekap = app(RekapPerbulanService::class)->getReportData(2026, 10);
        $rekapIncome = collect($rekap['summary'])->firstWhere('key', 'income');
        $this->assertSame($expectedIncomeTotal, (int) ($rekapIncome['nominal'] ?? 0));

        Livewire::test(ListFinancialTransactions::class)
            ->filterTable('periode', [
                'preset' => KeuanganService::PRESET_CUSTOM,
                'dari' => '2026-10-01',
                'sampai' => '2026-10-31',
            ])
            ->set('tableRecordsPerPage', 50)
            ->assertCanSeeTableRecords([$transactions[0], $transactions[5], $transactions[24]]);

        Livewire::test(KeuanganReport::class)
            ->fillForm([
                'periode' => KeuanganService::PRESET_CUSTOM,
                'dari' => '2026-10-01',
                'sampai' => '2026-10-31',
            ])
            ->set('tableRecordsPerPage', 50)
            ->assertCanSeeTableRecords([$transactions[0], $transactions[24]]);
    }

    public function test_input_massal_menyimpan_satu_batch_dengan_tanggal_dan_periode_berbeda_secara_akurat(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->golio->id)
            ->call('addBulkRow', 3)
            // Baris 0: Oktober 2026 (Income 300.000)
            ->set('bulkRows.0.transaction_date', '2026-10-05')
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->set('bulkRows.0.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.0.category_id', $this->incomeCategory->id)
            ->set('bulkRows.0.amount', '300.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id)
            ->set('bulkRows.0.description', 'Pelunasan Oktober')
            // Baris 1: Oktober 2026 (Expense 100.000)
            ->set('bulkRows.1.transaction_date', '2026-10-28')
            ->set('bulkRows.1.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.1.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.1.category_id', $this->expenseCategory->id)
            ->set('bulkRows.1.amount', '100.000')
            ->set('bulkRows.1.party_id', $this->pihakKedua->id)
            ->set('bulkRows.1.description', 'Tinta Oktober')
            // Baris 2: November 2026 (Income 500.000)
            ->set('bulkRows.2.transaction_date', '2026-11-03')
            ->set('bulkRows.2.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->set('bulkRows.2.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.2.category_id', $this->incomeCategory->id)
            ->set('bulkRows.2.amount', '500.000')
            ->set('bulkRows.2.party_id', $this->pihakUtama->id)
            ->set('bulkRows.2.description', 'Pelunasan November')
            // Baris 3: November 2026 (Expense Utang 200.000)
            ->set('bulkRows.3.transaction_date', '2026-11-19')
            ->set('bulkRows.3.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.3.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.3.category_id', $this->expenseCategory->id)
            ->set('bulkRows.3.amount', '200.000')
            ->set('bulkRows.3.party_id', $this->pihakKedua->id)
            ->set('bulkRows.3.payment_status', FinancialTransaction::PAYMENT_STATUS_UTANG)
            ->set('bulkRows.3.due_date', '2026-12-01')
            ->set('bulkRows.3.counterparty', 'Vendor November')
            ->set('bulkRows.3.description', 'Tinta November');

        $component->call('prepareBulkSave')
            ->assertSet('showBulkConfirmModal', true)
            ->assertSet('bulkPreviewSummary.min_date', '2026-10-05')
            ->assertSet('bulkPreviewSummary.max_date', '2026-11-19')
            ->assertSet('bulkPreviewSummary.unique_dates_count', 4)
            ->assertSet('bulkPreviewSummary.period_label', 'Oktober 2026, November 2026')
            ->assertSee('2026-10-05 s/d 2026-11-19');

        $component->call('simpanMassal')
            ->assertSet('showBulkConfirmModal', false)
            ->assertNotified('4 transaksi berhasil disimpan.');

        $transactions = FinancialTransaction::query()->orderBy('id')->get();
        $this->assertCount(4, $transactions);

        $expectedDates = [
            ['date' => '2026-10-05', 'year' => 2026, 'month' => 10, 'label' => 'Oktober 2026'],
            ['date' => '2026-10-28', 'year' => 2026, 'month' => 10, 'label' => 'Oktober 2026'],
            ['date' => '2026-11-03', 'year' => 2026, 'month' => 11, 'label' => 'November 2026'],
            ['date' => '2026-11-19', 'year' => 2026, 'month' => 11, 'label' => 'November 2026'],
        ];

        foreach ($expectedDates as $idx => $expected) {
            $tx = $transactions[$idx];
            $this->assertSame($expected['date'], $tx->transaction_date->toDateString());
            $this->assertSame($expected['year'], $tx->period_year);
            $this->assertSame($expected['month'], $tx->period_month);
            $this->assertSame($expected['label'], $tx->period_label);

            $auditLog = FinancialAuditLog::query()
                ->where('financial_transaction_id', $tx->id)
                ->where('action', FinancialTransaction::ACTION_CREATED)
                ->firstOrFail();
            $this->assertSame($expected['date'], $auditLog->new_data['transaction_date'] ?? null);
            $this->assertSame($expected['month'], $auditLog->new_data['period_month'] ?? null);
            $this->assertSame($expected['year'], $auditLog->new_data['period_year'] ?? null);
        }

        $service = app(KeuanganService::class);

        // Ringkasan & Laba Rugi Oktober 2026 hanya memuat baris 0 & 1
        $octStart = Carbon::create(2026, 10, 1)->startOfMonth();
        $octEnd = Carbon::create(2026, 10, 1)->endOfMonth();
        $octSummary = $service->summary($octStart, $octEnd);
        $this->assertSame(300000, (int) $octSummary['income']);
        $this->assertSame(100000, (int) $octSummary['expense']);

        // Ringkasan & Laba Rugi November 2026 hanya memuat baris 2 & 3
        $novStart = Carbon::create(2026, 11, 1)->startOfMonth();
        $novEnd = Carbon::create(2026, 11, 1)->endOfMonth();
        $novSummary = $service->summary($novStart, $novEnd);
        $this->assertSame(500000, (int) $novSummary['income']);
        $this->assertSame(200000, (int) $novSummary['expense']);

        // RekapPerbulan terpisah akurat per bulan
        $rekapOct = app(RekapPerbulanService::class)->getReportData(2026, 10);
        $rekapNov = app(RekapPerbulanService::class)->getReportData(2026, 11);
        $this->assertSame(300000, (int) (collect($rekapOct['summary'])->firstWhere('key', 'income')['nominal'] ?? 0));
        $this->assertSame(500000, (int) (collect($rekapNov['summary'])->firstWhere('key', 'income')['nominal'] ?? 0));

        // Jurnal & Laporan Keuangan memfilter transaksi tepat berdasarkan periode tanggal masing-masing
        Livewire::test(ListFinancialTransactions::class)
            ->filterTable('periode', [
                'preset' => KeuanganService::PRESET_CUSTOM,
                'dari' => '2026-10-01',
                'sampai' => '2026-10-31',
            ])
            ->assertCanSeeTableRecords([$transactions[0], $transactions[1]])
            ->assertCanNotSeeTableRecords([$transactions[2], $transactions[3]]);

        Livewire::test(KeuanganReport::class)
            ->fillForm([
                'periode' => KeuanganService::PRESET_CUSTOM,
                'dari' => '2026-11-01',
                'sampai' => '2026-11-30',
            ])
            ->assertCanSeeTableRecords([$transactions[2], $transactions[3]])
            ->assertCanNotSeeTableRecords([$transactions[0], $transactions[1]]);
    }

    public function test_penyimpanan_massal_atomik_rollback_semua_baris_dan_bersihkan_bukti_jika_gagal_di_tengah(): void
    {
        Storage::fake('public');
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->express->id)
            ->call('addBulkRow', 1)
            ->set('bulkRows.0.transaction_date', '2026-10-21')
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->set('bulkRows.0.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.0.category_id', $this->incomeCategory->id)
            ->set('bulkRows.0.amount', '100.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id)
            ->set('bulkRows.1.transaction_date', '2026-10-22')
            ->set('bulkRows.1.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.1.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.1.category_id', $this->expenseCategory->id)
            ->set('bulkRows.1.amount', '50.000')
            ->set('bulkRows.1.party_id', $this->pihakKedua->id);

        $row0Key = $component->get('bulkRows.0.key');
        $component->set("bulkUploads.{$row0Key}", UploadedFile::fake()->image('rollback-bukti.png'));

        // Simulasikan kegagalan DB pada record kedua di tengah DB::transaction()
        $simulateActive = true;
        $insertAttempt = 0;
        FinancialTransaction::creating(function () use (&$simulateActive, &$insertAttempt): void {
            if (! $simulateActive) {
                return;
            }

            $insertAttempt++;
            if ($insertAttempt === 2) {
                throw new \RuntimeException('Simulasi kegagalan DB pada transaksi ke-2.');
            }
        });

        try {
            $component->call('simpanMassal')
                ->assertSet('showBulkConfirmModal', false)
                ->assertNotified('Penyimpanan massal gagal. Tidak ada transaksi yang disimpan.');
        } finally {
            $simulateActive = false;
        }

        // Tidak boleh ada penyimpanan parsial sama sekali
        $this->assertDatabaseCount('financial_transactions', 0);
        $this->assertDatabaseCount('financial_audit_logs', 0);

        // Berkas bukti yang sempat terunggah ke storage ikut dibersihkan saat rollback
        $this->assertSame([], Storage::disk('public')->files('keuangan/evidence'));

        // Baris di UI tidak hilang agar user bisa mencoba simpan ulang
        $this->assertCount(2, $component->get('bulkRows'));
        $this->assertSame('2026-10-21', $component->get('bulkRows.0.transaction_date'));
        $this->assertSame('2026-10-22', $component->get('bulkRows.1.transaction_date'));
    }

    public function test_input_massal_menolak_berkas_bukti_format_tidak_valid(): void
    {
        Storage::fake('public');
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->express->id)
            ->set('bulkRows.0.transaction_date', '2026-10-21')
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.0.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.0.category_id', $this->expenseCategory->id)
            ->set('bulkRows.0.amount', '75.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id);

        $row0Key = $component->get('bulkRows.0.key');
        $component->set("bulkUploads.{$row0Key}", UploadedFile::fake()->create('lampiran.txt', 10, 'text/plain'));

        $rowErrors = $component->get('bulkRowErrors');
        $this->assertArrayHasKey('evidence_upload', $rowErrors[0]);
        $this->assertArrayNotHasKey($row0Key, $component->get('bulkUploads'));
    }

    public function test_input_massal_menolak_user_tanpa_permission_create(): void
    {
        $viewer = $this->makeUser('K0099', 'Viewer Keuangan', 'R09', 'viewer.keuangan@photomate.id', [
            'view_any_keuangan_transaction',
        ]);

        $this->actingAs($viewer);

        Livewire::test(KeuanganInputTransaksi::class)->assertForbidden();

        $page = app(KeuanganInputTransaksi::class);
        $page->mode = KeuanganInputTransaksi::MODE_BULK;
        $page->bulkAccountId = $this->express->id;

        try {
            $page->simpanMassal();
            $this->fail('Seharusnya melempar AuthorizationException untuk user tanpa izin create.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    protected function makeUser(
        string $karyawanId,
        string $roleName,
        string $roleId,
        string $email,
        array $permissions,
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
