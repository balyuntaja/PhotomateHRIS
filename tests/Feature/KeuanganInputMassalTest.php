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
            ->assertSet('bulkTransactionDate', '2026-11-15')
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
            ->set('bulkTransactionDate', '2026-10-08')
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.0.parent_category_id', $this->expenseParentCategory->id)
            ->set('bulkRows.0.category_id', $this->expenseCategory->id)
            ->set('bulkRows.0.amount', '150.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id)
            ->set('bulkRows.0.description', 'Isi ulang tinta');

        $firstRowKey = $component->get('bulkRows.0.key');
        $component->set("bulkUploads.{$firstRowKey}", UploadedFile::fake()->image('nota-1.png'));

        // Duplikat baris 0 -> menyalin data tetapi membuat key baru & tidak menyalin lampiran
        $component->call('duplicateBulkRow', 0);

        $rowsAfterDup = $component->get('bulkRows');
        $this->assertCount(2, $rowsAfterDup);
        $this->assertNotSame($firstRowKey, $rowsAfterDup[1]['key']);
        $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $rowsAfterDup[1]['transaction_type']);
        $this->assertSame($this->expenseParentCategory->id, $rowsAfterDup[1]['parent_category_id']);
        $this->assertSame($this->expenseCategory->id, $rowsAfterDup[1]['category_id']);
        $this->assertSame('150.000', $rowsAfterDup[1]['amount']);
        $this->assertSame('Isi ulang tinta', $rowsAfterDup[1]['description']);
        $this->assertArrayNotHasKey($rowsAfterDup[1]['key'], $component->get('bulkUploads'));

        // Tambah 2 baris baru setelah baris 1 -> mewarisi jenis transaksi baris sebelumnya
        $component->call('addBulkRow', 2, 1);
        $rowsAfterAdd = $component->get('bulkRows');
        $this->assertCount(4, $rowsAfterAdd);
        $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $rowsAfterAdd[2]['transaction_type']);
        $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $rowsAfterAdd[3]['transaction_type']);

        // Hapus semua baris satu per satu -> tetap menyisakan 1 baris kosong agar UI selalu siap
        $component->call('removeBulkRow', 3)
            ->call('removeBulkRow', 2)
            ->call('removeBulkRow', 1)
            ->call('removeBulkRow', 0);

        $this->assertCount(1, $component->get('bulkRows'));
        $this->assertSame([], $component->get('bulkUploads'));
    }

    public function test_input_massal_mereset_subkategori_dan_detail_utang_serta_statistik_realtime(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->golio->id)
            ->set('bulkTransactionDate', '2026-10-12')
            // Baris 0: Income lengkap
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->set('bulkRows.0.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.0.category_id', $this->incomeCategory->id)
            ->set('bulkRows.0.amount', '450.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id)
            ->call('addBulkRow', 1);

        // Baris 1: Utang lengkap, lalu ubah ke Lunas -> due_date & counterparty harus terhapus
        $component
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

    public function test_input_massal_menolak_nominal_tidak_valid_utang_tanpa_detail_dan_relasi_kategori_salah(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', null)
            ->set('bulkTransactionDate', '')
            // Baris 0: nominal 0, category_id salah tipe (incomeCategory dipakai di expense)
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->set('bulkRows.0.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.0.category_id', $this->incomeCategory->id)
            ->set('bulkRows.0.amount', '0')
            ->set('bulkRows.0.party_id', null)
            ->set('bulkRows.0.payment_status', FinancialTransaction::PAYMENT_STATUS_UTANG)
            ->set('bulkRows.0.due_date', null)
            ->set('bulkRows.0.counterparty', '')
            ->call('addBulkRow', 1)
            // Baris 1: nominal negatif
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
        $this->assertArrayHasKey('transaction_date', $headerErrors);
        $this->assertArrayHasKey('category_id', $rowErrors[0]);
        $this->assertArrayHasKey('amount', $rowErrors[0]);
        $this->assertArrayHasKey('party_id', $rowErrors[0]);
        $this->assertArrayHasKey('due_date', $rowErrors[0]);
        $this->assertArrayHasKey('counterparty', $rowErrors[0]);
        $this->assertArrayHasKey('amount', $rowErrors[1]);

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_input_massal_menyimpan_25_transaksi_sekaligus_serta_konsisten_jurnal_saldo_dan_laporan(): void
    {
        Storage::fake('public');
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->express->id)
            ->set('bulkTransactionDate', '2026-10-20')
            ->call('addBulkRow', 24); // Total 25 baris (indeks 0..24)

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
            ->assertSet('bulkTransactionDate', '2026-10-20')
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

    public function test_penyimpanan_massal_atomik_rollback_semua_baris_dan_bersihkan_bukti_jika_gagal_di_tengah(): void
    {
        Storage::fake('public');
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->express->id)
            ->set('bulkTransactionDate', '2026-10-21')
            ->call('addBulkRow', 1)
            ->set('bulkRows.0.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->set('bulkRows.0.parent_category_id', $this->incomeParentCategory->id)
            ->set('bulkRows.0.category_id', $this->incomeCategory->id)
            ->set('bulkRows.0.amount', '100.000')
            ->set('bulkRows.0.party_id', $this->pihakUtama->id)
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
    }

    public function test_input_massal_menolak_berkas_bukti_format_tidak_valid(): void
    {
        Storage::fake('public');
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class)
            ->call('switchMode', KeuanganInputTransaksi::MODE_BULK)
            ->set('bulkAccountId', $this->express->id)
            ->set('bulkTransactionDate', '2026-10-21')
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
        $page->bulkTransactionDate = '2026-10-21';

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
